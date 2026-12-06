/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FileOperationBatch } from './fileOperationBatches.ts'

import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { showError, showWarning } from '@nextcloud/dialogs'
import { getSharingToken } from '@nextcloud/sharing/public'
import { beforeEach, expect, test, vi } from 'vitest'
import { fileOperationEvents, runFileOperationBatch } from './fileOperationBatches.ts'

vi.mock('@nextcloud/initial-state', () => ({ loadState: vi.fn(() => ({})) }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: vi.fn(() => ({ uid: 'test' })) }))
vi.mock('@nextcloud/sharing/public', () => ({ getSharingToken: vi.fn(() => null) }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showWarning: vi.fn() }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path: string) => path,
	generateOcsUrl: (path: string) => '/ocs/v2.php/' + path,
	generateRemoteUrl: (path: string) => 'https://cloud.example/cloud/remote.php/' + path,
}))

const root = 'https://cloud.example/cloud/remote.php/dav/files/test/'
const endpoint = '/ocs/v2.php/apps/files/api/v1/operation-batches'
const modeEndpoint = '/ocs/v2.php/apps/files/api/v1/operation-execution/mode'
const serverBatchId = 'batch-1'
const ocs = (data: object) => ({ data: { ocs: { data } } })

beforeEach(() => {
	vi.resetAllMocks()
	vi.mocked(loadState).mockReturnValue({})
	vi.mocked(getSharingToken).mockReturnValue(null)
	vi.mocked(getCurrentUser).mockReturnValue({ uid: 'test' } as ReturnType<typeof getCurrentUser>)
})

test('submits encoded resources and restores original positions when observing server results', async () => {
	vi.mocked(axios.get).mockResolvedValue(ocs({ mode: 'server' }))
	vi.mocked(axios.post).mockResolvedValue(ocs({
		id: serverBatchId,
		entries: [{ ordinal: 0, status: 'conflict', error: 'destination_changed' }, { ordinal: 1, status: 'succeeded' }],
	}))
	const direct = vi.fn()
	const refresh = vi.fn()
	const batches: FileOperationBatch[] = []
	const capture = (event: Event) => batches.push((event as CustomEvent<FileOperationBatch>).detail)
	fileOperationEvents.addEventListener('file-operation-batch', capture)
	const first = { source: root + 'File%20%2B.txt', destination: root + 'target/File%20%2B.txt', overwrite: true, destinationEtag: '"target-etag"', fileId: 42 }
	const skip = { source: root + 'folder/child.txt', status: 'skipped' as const }
	const last = { source: root + 'last.txt', destination: root + 'target/last.txt', overwrite: false }
	try {
		const results = await runFileOperationBatch('move', [first, skip, last], direct, refresh)
		expect(results.map(({ status }) => status)).toEqual(['conflict', 'skipped', 'succeeded'])
		expect(results.map(({ serverBatchId: id }) => id)).toEqual([serverBatchId, undefined, serverBatchId])
	} finally {
		fileOperationEvents.removeEventListener('file-operation-batch', capture)
	}

	expect(axios.get).toHaveBeenCalledExactlyOnceWith(modeEndpoint)
	expect(axios.post).toHaveBeenCalledExactlyOnceWith(endpoint, {
		requestId: expect.any(String),
		operation: 'move',
		entries: [
			{ ...first, source: 'files/test/File%20%2B.txt', destination: 'files/test/target/File%20%2B.txt' },
			{ ...last, source: 'files/test/last.txt', destination: 'files/test/target/last.txt' },
		],
	})
	expect(direct).not.toHaveBeenCalled()
	expect(refresh).toHaveBeenCalledExactlyOnceWith(last, 2)
	expect(batches.map(({ mode, observedFinished }) => [mode, observedFinished])).toEqual([['server', false], ['server', false], ['server', true]])
	expect(batches[1].entries.map((entry) => entry.serverOrdinal)).toEqual([0, undefined, 1])
})

test('reads the server mode and preserves client DAV behavior when it says client', async () => {
	vi.mocked(axios.get).mockResolvedValue(ocs({ mode: 'client' }))
	const direct = vi.fn().mockResolvedValue(undefined)
	const refresh = vi.fn().mockResolvedValue(undefined)
	const entry = { source: root + 'file.txt' }
	const results = await runFileOperationBatch('delete', [entry], direct, refresh)
	expect(results[0]!.status).toBe('succeeded')
	expect(axios.get).toHaveBeenCalledExactlyOnceWith(modeEndpoint)
	expect(axios.post).not.toHaveBeenCalled()
	expect(direct).toHaveBeenCalledExactlyOnceWith(entry, 0)
	expect(refresh).toHaveBeenCalledExactlyOnceWith(entry, 0)
})

test('does not replay a server submission with an unknown result', async () => {
	vi.mocked(axios.get).mockResolvedValue(ocs({ mode: 'server' }))
	vi.mocked(axios.post).mockRejectedValue(new Error('Response was lost'))
	const direct = vi.fn()
	const refresh = vi.fn()
	const results = await runFileOperationBatch('delete', [{ source: root + 'file.txt' }], direct, refresh)
	expect(results[0]!.status).toBe('uncertain')
	expect(axios.post).toHaveBeenCalledTimes(1)
	expect(direct).not.toHaveBeenCalled()
	expect(refresh).not.toHaveBeenCalled()
})

test.each(['client_mode', 'requires_client_session'])('uses browser DAV when the server rejects the submission before acceptance (%s)', async (code) => {
	vi.mocked(axios.get).mockResolvedValue(ocs({ mode: 'server' }))
	vi.mocked(axios.post).mockRejectedValue({ response: { status: 409, ...ocs({ code, ordinal: 0 }) } })
	const entry = { source: root + 'file.txt' }
	const skipped = { source: root + 'folder/child.txt', status: 'skipped' as const }
	const direct = vi.fn().mockResolvedValue(undefined)
	const refresh = vi.fn().mockResolvedValue(undefined)
	const results = await runFileOperationBatch('delete', [skipped, entry], direct, refresh)
	expect(results.map(({ status, mode }) => [status, mode])).toEqual([['skipped', null], ['succeeded', 'client']])
	expect(axios.post).toHaveBeenCalledTimes(1)
	expect(direct).toHaveBeenCalledExactlyOnceWith(entry, 1)
	expect(refresh).toHaveBeenCalledExactlyOnceWith(entry, 1)
})

test('keeps compatible entries on the server when a selection includes session-only storage', async () => {
	vi.mocked(axios.get).mockResolvedValue(ocs({ mode: 'server' }))
	vi.mocked(axios.post)
		.mockRejectedValueOnce({ response: { status: 409, ...ocs({ code: 'requires_client_session', ordinal: 1, ordinals: [1, 3] }) } })
		.mockResolvedValueOnce(ocs({
			id: serverBatchId,
			entries: [{ ordinal: 0, status: 'succeeded' }, { ordinal: 1, status: 'conflict' }],
		}))
	const file = { source: root + 'server.txt' }
	const skip = { source: root + 'skip.txt', status: 'skipped' as const }
	const session = { source: root + 'session/file.txt' }
	const conflict = { source: root + 'conflict.txt' }
	const anotherSession = { source: root + 'session/another.txt' }
	const direct = vi.fn().mockResolvedValue(undefined)
	const refresh = vi.fn()
	const results = await runFileOperationBatch('delete', [file, skip, session, conflict, anotherSession], direct, refresh)

	expect(results.map(({ status, mode }) => [status, mode])).toEqual([
		['succeeded', 'server'],
		['skipped', null],
		['succeeded', 'client'],
		['conflict', 'server'],
		['succeeded', 'client'],
	])
	expect(direct.mock.calls).toEqual([[session, 2], [anotherSession, 4]])
	expect(axios.post).toHaveBeenCalledTimes(2)
	expect(vi.mocked(axios.post).mock.calls[1]?.[1]).toMatchObject({
		entries: [{ source: 'files/test/server.txt' }, { source: 'files/test/conflict.txt' }],
	})
	expect(vi.mocked(axios.post).mock.calls[1]?.[1]).not.toMatchObject({
		requestId: (vi.mocked(axios.post).mock.calls[0]?.[1] as { requestId: string }).requestId,
	})
})

test('a public WebDAV URL keeps its original transport', async () => {
	const direct = vi.fn().mockResolvedValue(undefined)
	const entry = { source: 'https://cloud.example/cloud/public.php/dav/files/token/file.txt' }
	const results = await runFileOperationBatch('delete', [entry], direct, vi.fn())
	expect(results[0]!.status).toBe('succeeded')
	expect(axios.get).not.toHaveBeenCalled()
	expect(axios.post).not.toHaveBeenCalled()
	expect(direct).toHaveBeenCalledExactlyOnceWith(entry, 0)
})

test('queues public web operations with share-relative paths', async () => {
	vi.mocked(getSharingToken).mockReturnValue('token')
	vi.mocked(axios.post).mockResolvedValue({ data: { id: serverBatchId, entries: [{ ordinal: 0, status: 'succeeded' }] } })
	const direct = vi.fn()
	const result = await runFileOperationBatch('delete', [
		{ source: 'https://cloud.example/cloud/public.php/dav/files/token/sub/hello%20there.txt', fileId: 512 },
	], direct, vi.fn())

	expect(axios.get).not.toHaveBeenCalled()
	expect(axios.post).toHaveBeenCalledExactlyOnceWith('/apps/files/public-operation-batches/token', {
		requestId: expect.any(String),
		operation: 'delete',
		entries: [{ source: 'sub/hello%20there.txt', fileId: 512 }],
	})
	expect(result[0]!.status).toBe('succeeded')
	expect(direct).not.toHaveBeenCalled()
})

test('keeps the native public operation when the public endpoint explicitly declines the batch', async () => {
	vi.mocked(getSharingToken).mockReturnValue('token')
	vi.mocked(axios.post).mockRejectedValue({ response: { status: 409, data: { code: 'client_mode' } } })
	const direct = vi.fn().mockResolvedValue(undefined)
	const entry = { source: 'https://cloud.example/cloud/public.php/dav/files/token/item.txt' }
	const result = await runFileOperationBatch('delete', [entry], direct, vi.fn())

	expect(axios.post).toHaveBeenCalledOnce()
	expect(direct).toHaveBeenCalledExactlyOnceWith(entry, 0)
	expect(result[0]!.mode).toBe('client')
})

test('does not issue a mutation if the configured mode cannot be read', async () => {
	vi.mocked(axios.get).mockRejectedValue(new Error('Failed mode read'))
	const direct = vi.fn()
	const results = await runFileOperationBatch('delete', [{ source: root + 'file.txt' }], direct, vi.fn())
	expect(results[0]!.status).toBe('failed')
	expect(axios.post).not.toHaveBeenCalled()
	expect(direct).not.toHaveBeenCalled()
})

test('reports admission before the first progress request without replaying a busy item', async () => {
	vi.mocked(axios.get).mockResolvedValueOnce(ocs({ mode: 'server' }))
	vi.mocked(axios.post).mockResolvedValue(ocs({
		id: serverBatchId,
		entries: [{ ordinal: 0, status: 'queued' }, { ordinal: 1, status: 'skipped', error: 'file_busy' }],
	}))
	const onServerAccepted = vi.fn()
	vi.mocked(axios.get).mockImplementationOnce(async () => {
		expect(onServerAccepted).toHaveBeenCalledExactlyOnceWith()
		return ocs({ id: serverBatchId, entries: [
			{ ordinal: 0, status: 'succeeded' },
			{ ordinal: 1, status: 'skipped', error: 'file_busy' },
		] })
	})
	const direct = vi.fn()
	const results = await runFileOperationBatch('delete', [
		{ source: root + 'free.txt' },
		{ source: root + 'busy.txt' },
	], direct, vi.fn(), { onServerAccepted })

	expect(results.map(({ status }) => status)).toEqual(['succeeded', 'skipped'])
	expect(direct).not.toHaveBeenCalled()
	expect(showWarning).toHaveBeenCalledOnce()
	expect(showError).not.toHaveBeenCalled()
})

test('reports a rejected entry whose source changed before admission', async () => {
	vi.mocked(axios.get).mockResolvedValue(ocs({ mode: 'server' }))
	vi.mocked(axios.post).mockResolvedValue(ocs({
		id: serverBatchId,
		entries: [{ ordinal: 0, status: 'skipped', error: 'source_changed' }],
	}))
	const direct = vi.fn()
	const result = await runFileOperationBatch('delete', [{ source: root + 'changed.txt' }], direct, vi.fn())

	expect(result[0]).toMatchObject({ status: 'skipped', error: 'source_changed' })
	expect(direct).not.toHaveBeenCalled()
	expect(showError).toHaveBeenCalledOnce()
})

test('retains the action lock while a browser-only part of a batch is executing', async () => {
	vi.mocked(axios.get).mockResolvedValue(ocs({ mode: 'server' }))
	vi.mocked(axios.post)
		.mockRejectedValueOnce({ response: { status: 409, ...ocs({ code: 'requires_client_session', ordinals: [1] }) } })
		.mockResolvedValueOnce(ocs({ id: serverBatchId, entries: [{ ordinal: 0, status: 'succeeded' }] }))
	const onServerAccepted = vi.fn()
	const direct = vi.fn(async () => {
		await Promise.resolve()
		expect(onServerAccepted).not.toHaveBeenCalled()
	})

	await runFileOperationBatch('delete', [
		{ source: root + 'server.txt' },
		{ source: root + 'browser.txt' },
	], direct, vi.fn(), { onServerAccepted })

	expect(onServerAccepted).toHaveBeenCalledExactlyOnceWith()
})

test('keeps a signed inverse only for a confirmed synchronous operation', async () => {
	vi.mocked(loadState).mockReturnValue({ operation_auto_open: false })
	vi.mocked(axios.get).mockResolvedValue(ocs({ mode: 'client' }))
	vi.mocked(axios.post).mockResolvedValue(ocs({ status: 'succeeded', receipt: 'opaque-receipt' }))
	const direct = vi.fn()
	const [result] = await runFileOperationBatch('delete', [{ source: root + 'test', fileId: 7, requireTrash: true }], direct, vi.fn())
	expect(axios.post).toHaveBeenCalledWith(endpoint + '/session/execute', { operation: 'delete', entry: expect.objectContaining({ source: 'files/test/test', requireTrash: true, fileId: 7 }) })
	expect(result).toMatchObject({ status: 'succeeded', mode: 'client', receipt: 'opaque-receipt' })
	expect(direct).not.toHaveBeenCalled()
})

test('never retries a synchronous mutation when the browser loses its reply', async () => {
	vi.mocked(loadState).mockReturnValue({ operation_auto_open: false })
	vi.mocked(axios.get).mockResolvedValue(ocs({ mode: 'client' }))
	vi.mocked(axios.post).mockRejectedValue(new Error('Connection interrupted'))
	const direct = vi.fn()
	const [result] = await runFileOperationBatch('delete', [{ source: root + 'test', fileId: 7 }], direct, vi.fn())
	expect(result).toMatchObject({ status: 'uncertain', error: 'operation_result_uncertain' })
	expect(direct).not.toHaveBeenCalled()
})
