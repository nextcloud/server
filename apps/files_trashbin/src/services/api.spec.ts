/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import * as ncAuth from '@nextcloud/auth'
import * as ncDialogs from '@nextcloud/dialogs'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as logger from '../logger.ts'
import { emptyTrash } from './api.ts'

const axiosMock = vi.hoisted(() => ({
	delete: vi.fn(),
	get: vi.fn(),
	post: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: axiosMock }))
vi.mock('@nextcloud/dialogs')

describe('files_trashbin: API - emptyTrash', () => {
	beforeEach(() => {
		vi.resetAllMocks()
		vi.spyOn(ncAuth, 'getCurrentUser').mockImplementationOnce(() => ({
			uid: 'test',
			displayName: 'Test',
			isAdmin: false,
		}))
	})

	it('shows success', async () => {
		axiosMock.post.mockRejectedValueOnce(rejection('client_mode'))
		const dialogSpy = vi.spyOn(ncDialogs, 'showSuccess')
		expect(await emptyTrash()).toEqual({ type: 'native-empty' })
		expect(axiosMock.delete).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('/trashbin/test/trash'))
		expect(dialogSpy).toBeCalledWith('All files have been permanently deleted')
	})

	it('shows failure', async () => {
		axiosMock.post.mockRejectedValueOnce(rejection('client_mode'))
		axiosMock.delete.mockImplementationOnce(() => {
			throw new Error()
		})
		const dialogSpy = vi.spyOn(ncDialogs, 'showError')
		const loggerSpy = vi.spyOn(logger.logger, 'error').mockImplementationOnce(() => {})

		expect(await emptyTrash()).toEqual({ type: 'unavailable' })
		expect(axiosMock.delete).toBeCalled()
		expect(dialogSpy).toBeCalledWith('Failed to empty deleted files')
		expect(loggerSpy).toBeCalled()
	})

	it('submits a server snapshot without sending any browser entries', async () => {
		const entry = { source: 'trashbin/test/trash/a.d123', fileId: 42 }
		axiosMock.post.mockResolvedValueOnce(snapshot('completed', [{ ...entry, status: 'succeeded' }]))

		expect(await emptyTrash()).toEqual({ type: 'server-items', entries: [entry] })
		expect(axiosMock.post).toHaveBeenCalledExactlyOnceWith(
			expect.stringContaining('/operation-batches/empty-trash'),
			{ requestId: expect.any(String), compact: true },
		)
		expect(axiosMock.delete).not.toHaveBeenCalled()
	})

	it('does not download 28011 items to reconcile an empty-trash job', async () => {
		const data = { id: 'bulk', total: 28011, status: 'completed', entries: [], counts: { succeeded: 28011 } }
		axiosMock.post.mockResolvedValueOnce({ data: { ocs: { data } } })
		expect(await emptyTrash()).toEqual({ type: 'refresh-trash' })
		expect(axiosMock.get).not.toHaveBeenCalled()
	})

	it('never runs native cleanup if submission acceptance is ambiguous', async () => {
		axiosMock.post.mockRejectedValueOnce(new Error('connection lost'))
		vi.spyOn(logger.logger, 'error').mockImplementationOnce(() => {})

		expect(await emptyTrash()).toEqual({ type: 'unavailable' })
		expect(axiosMock.delete).not.toHaveBeenCalled()
		expect(ncDialogs.showError).toHaveBeenCalledWith('Could not confirm the trash cleanup status')
	})

	it('does not expand an unsupported server snapshot into a root deletion', async () => {
		axiosMock.post.mockRejectedValueOnce(rejection('requires_client_session'))

		expect(await emptyTrash()).toEqual({ type: 'unavailable' })
		expect(axiosMock.delete).not.toHaveBeenCalled()
		expect(ncDialogs.showError).toHaveBeenCalledWith('This trash cannot be emptied in server mode')
	})

	it('returns confirmed removals after polling a partially successful cleanup', async () => {
		const entry = { source: 'trashbin/test/trash/a.d123', fileId: 42 }
		const other = { source: 'trashbin/test/trash/b.d123', fileId: 43 }
		axiosMock.post.mockResolvedValueOnce(snapshot('queued', [{ ...entry, status: 'queued' }, { ...other, status: 'queued' }]))
		axiosMock.get.mockResolvedValueOnce(snapshot('completed', [{ ...entry, status: 'succeeded' }, { ...other, status: 'conflict' }]))

		expect(await emptyTrash()).toEqual({ type: 'server-items', entries: [entry] })
		expect(axiosMock.get).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('/operation-batches/batch-a'), { params: { compact: 1 } })
		expect(axiosMock.delete).not.toHaveBeenCalled()
		expect(ncDialogs.showInfo).toHaveBeenCalledWith('Emptying deleted files on the server')
		expect(ncDialogs.showError).toHaveBeenCalledWith('Some files could not be permanently deleted')
	})

	it('reports a persisted uncertain result separately from a confirmed failure', async () => {
		axiosMock.post.mockResolvedValueOnce(snapshot('completed', [
			{ source: 'trashbin/test/trash/a.d123', fileId: 42, status: 'uncertain' },
		]))

		expect(await emptyTrash()).toEqual({ type: 'server-items', entries: [] })
		expect(ncDialogs.showError).toHaveBeenCalledExactlyOnceWith('Could not confirm the trash cleanup status')
		expect(axiosMock.delete).not.toHaveBeenCalled()
	})

	it('never falls back even on a definitive code after the batch is accepted', async () => {
		vi.useFakeTimers()
		try {
			const entry = { source: 'trashbin/test/trash/a.d123', fileId: 42 }
			const other = { source: 'trashbin/test/trash/b.d123', fileId: 43 }
			axiosMock.post.mockResolvedValueOnce(snapshot('running', [{ ...entry, status: 'succeeded' }, { ...other, status: 'queued' }]))
			axiosMock.get.mockRejectedValue(rejection('client_mode'))
			vi.spyOn(logger.logger, 'error').mockImplementationOnce(() => {})

			const result = emptyTrash()
			await vi.advanceTimersByTimeAsync(3000)
			expect(await result).toEqual({ type: 'server-items', entries: [entry] })
			expect(axiosMock.delete).not.toHaveBeenCalled()
			expect(ncDialogs.showError).toHaveBeenCalledWith('Could not confirm the trash cleanup status')
		} finally {
			vi.useRealTimers()
		}
	})
})

function rejection(code: string) {
	return { response: { status: 409, data: { ocs: { data: { code } } } } }
}

function snapshot(status: string, entries: { source: string, fileId: number, status: string }[]) {
	return { data: { ocs: { data: { id: 'batch-a', status, entries } } } }
}
