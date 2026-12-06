/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode } from '@nextcloud/files'

import axios from '@nextcloud/axios'
import { openConflictPicker } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { File, Folder, Permission } from '@nextcloud/files'
import { beforeEach, expect, test, vi } from 'vitest'
import { fetchNode } from '../services/WebdavClient.ts'
import { action, handleCopyMoveNodesTo } from './moveOrCopyAction.ts'
import { canMove, MoveCopyAction } from './moveOrCopyActionUtils.ts'

vi.mock('@nextcloud/auth')
vi.mock('@nextcloud/axios', () => ({ default: { request: vi.fn() } }))
vi.mock('@nextcloud/dialogs', () => ({ openConflictPicker: vi.fn(), showError: vi.fn(), showLoading: vi.fn() }))
vi.mock('@nextcloud/event-bus', () => ({ emit: vi.fn(), subscribe: vi.fn(), unsubscribe: vi.fn() }))
vi.mock('../services/WebdavClient.ts')

const root = 'https://cloud.example/remote.php/dav/files/test'
const destination = new Folder({ source: root + '/target', root: '/files/test', owner: 'test', permissions: Permission.ALL })
function file(path: string) {
	return new File({ source: root + path, root: '/files/test', owner: 'test', permissions: Permission.ALL, mime: 'text/plain' })
}

beforeEach(() => {
	vi.clearAllMocks()
	vi.mocked(axios.request).mockResolvedValue({} as never)
	vi.mocked(fetchNode).mockImplementation(async (path) => file(path))
})

test('waits for the single result before reporting a menu action outcome', async () => {
	const { promise, resolve } = Promise.withResolvers<boolean[]>()
	const result = action.exec.call({ ...action, execBatch: () => promise }, {} as never)
	resolve([true])
	await expect(result).resolves.toBe(true)
})

test('requires the delete bit on every selected item regardless of the numeric mask', () => {
	expect(canMove([
		{ permissions: Permission.READ | Permission.DELETE } as INode,
		{ permissions: Permission.READ | Permission.SHARE } as INode,
	])).toBe(false)
})

test('executes independent moves after a failure and preserves input order and fixed destination', async () => {
	const nodes = [file('/first.txt'), file('/second.txt'), file('/target/already.txt'), file('/last.txt')]
	vi.mocked(axios.request).mockResolvedValueOnce({} as never).mockRejectedValueOnce({ response: { status: 423 } })

	await expect(handleCopyMoveNodesTo(nodes, destination, MoveCopyAction.MOVE, [])).resolves.toEqual([true, false, null, true])

	expect(axios.request).toHaveBeenCalledTimes(3)
	expect(axios.request).toHaveBeenNthCalledWith(3, {
		method: 'MOVE',
		url: nodes[3]!.encodedSource,
		headers: { Destination: root + '/target/last.txt', Overwrite: 'F' },
	})
	expect(emit).toHaveBeenCalledWith('files:node:moved', {
		node: expect.objectContaining({ source: root + '/target/last.txt' }),
		oldSource: nodes[3]!.source,
	})
})

test('only permits explicitly confirmed replacement and leaves skipped entries in their original positions', async () => {
	const replaced = file('/replaced.txt')
	const skipped = file('/skipped.txt')
	const renamed = file('/renamed.txt')
	const clean = file('/clean.txt')
	const nodes = [skipped, replaced, clean, renamed]
	const replacementTarget = file('/target/replaced.txt')
	replacementTarget.attributes.getetag = '"target-etag"'
	vi.mocked(openConflictPicker).mockResolvedValue({ selected: [replaced], skipped: [skipped], renamed: [renamed] })

	await expect(handleCopyMoveNodesTo(nodes, destination, MoveCopyAction.MOVE, [
		file('/target/skipped.txt'),
		replacementTarget,
		file('/target/renamed.txt'),
	])).resolves.toEqual([null, true, true, true])

	expect(openConflictPicker).toHaveBeenCalledTimes(1)
	expect(axios.request).toHaveBeenNthCalledWith(1, expect.objectContaining({
		headers: {
			Destination: root + '/target/replaced.txt',
			Overwrite: 'T',
			If: '<' + root + '/target/replaced.txt> (["target-etag"])',
		},
	}))
	expect(axios.request).toHaveBeenNthCalledWith(2, expect.objectContaining({
		headers: { Destination: root + '/target/clean.txt', Overwrite: 'F' },
	}))
	expect(axios.request).toHaveBeenNthCalledWith(3, expect.objectContaining({
		headers: { Destination: root + '/target/renamed%20(1).txt', Overwrite: 'F' },
	}))
})

test('does not turn a completed copy into failure when the UI refresh cannot read it', async () => {
	const incoming = file('/copied.txt')
	vi.mocked(fetchNode).mockRejectedValueOnce(new Error('View refresh failed'))

	await expect(handleCopyMoveNodesTo([incoming], destination, MoveCopyAction.COPY, [])).resolves.toEqual([true])
	expect(axios.request).toHaveBeenCalledWith(expect.objectContaining({
		method: 'COPY',
		headers: { Destination: root + '/target/copied.txt', Overwrite: 'F' },
	}))
})

test('moves a selected folder once when its descendant is also selected', async () => {
	const selectedFolder = new Folder({ source: root + '/selected', root: '/files/test', owner: 'test', permissions: Permission.ALL })
	const selectedChild = file('/selected/child.txt')
	const similarName = file('/selected-other.txt')
	await expect(handleCopyMoveNodesTo([selectedChild, selectedFolder, similarName], destination, MoveCopyAction.MOVE, [])).resolves.toEqual([null, true, true])
	expect(axios.request).toHaveBeenCalledTimes(2)
	expect(axios.request).toHaveBeenNthCalledWith(1, expect.objectContaining({ url: selectedFolder.encodedSource }))
	expect(axios.request).toHaveBeenNthCalledWith(2, expect.objectContaining({ url: similarName.encodedSource }))
})

test('does not overwrite a folder whose revision changed after the conflict dialog', async () => {
	const folder = (path: string, etag: string) => new Folder({
		source: root + path,
		root: '/files/test',
		owner: 'test',
		permissions: Permission.ALL,
		attributes: { etag },
	})
	const incoming = folder('/folder', 'source')
	const originalTarget = folder('/target/folder', 'original')
	vi.mocked(openConflictPicker).mockResolvedValue({ selected: [incoming], skipped: [], renamed: [] })
	vi.mocked(fetchNode).mockResolvedValueOnce(folder('/target/folder', 'changed'))
	await expect(handleCopyMoveNodesTo([incoming], destination, MoveCopyAction.MOVE, [originalTarget])).resolves.toEqual([false])
	expect(fetchNode).toHaveBeenCalledExactlyOnceWith('/target/folder')
	expect(axios.request).not.toHaveBeenCalled()
})
