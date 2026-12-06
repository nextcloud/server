/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FileOperationResult } from '../services/fileOperationBatches.ts'

import axios from '@nextcloud/axios'
import { emit } from '@nextcloud/event-bus'
import { File, NodeStatus } from '@nextcloud/files'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, expect, test, vi } from 'vitest'
import { runFileOperationBatch } from '../services/fileOperationBatches.ts'
import { fetchNode } from '../services/WebdavClient.ts'
import { useRenamingStore } from './renaming.ts'
import { useSelectionStore } from './selection.ts'
import { useUserConfigStore } from './userconfig.ts'

vi.mock('@nextcloud/axios', () => ({ default: vi.fn() }))
vi.mock('../services/fileOperationBatches.ts', () => ({ runFileOperationBatch: vi.fn() }))
vi.mock('../services/WebdavClient.ts', () => ({ fetchNode: vi.fn() }))
vi.mock('./files.ts', () => ({ useFilesStore: () => ({ getNode: () => undefined }) }))

const root = 'http://example.com/remote.php/dav/files/test/Mount'
function completed(source: string, status: FileOperationResult['status'] = 'succeeded'): FileOperationResult[] {
	return [{ source, status, ordinal: 0, mode: null, updatedAt: 0 }]
}

function file(name: string, id = 42) {
	return new File({ id, owner: 'test', source: root + '/' + name, root: '/files/test', mime: 'text/plain' })
}

beforeEach(() => {
	vi.resetAllMocks()
	setActivePinia(createPinia())
})

test('keeps the editor on a refreshed row with the same path and file ID', () => {
	const store = useRenamingStore()
	const original = file('before.txt')
	emit('files:node:rename', original)
	expect(store.isRenamingNode(file('before.txt'))).toBe(true)
	expect(store.isRenamingNode(file('before.txt', 43))).toBe(false)
	expect(store.isRenamingNode(file('elsewhere.txt'))).toBe(false)
	store.$reset()
	expect(store.isRenamingNode(original)).toBe(false)
})

test('releases the editor and old selection on admission while another file can be renamed', async () => {
	const store = useRenamingStore()
	const selection = useSelectionStore()
	const node = file('old name.txt')
	const other = file('other.txt', 43)
	const oldSource = node.source
	const { promise, resolve } = Promise.withResolvers<void>()
	selection.set([oldSource])
	selection.setAnchor(oldSource)
	emit('files:node:rename', node)
	store.newNodeName = 'новое #%.txt'
	vi.mocked(runFileOperationBatch).mockImplementationOnce(async (_, entries, __, success, options) => {
		options?.onServerAccepted?.()
		await promise
		await success(entries[0]!, 0)
		return completed(entries[0]!.source)
	})

	const pending = store.rename()
	const [operation, entries] = vi.mocked(runFileOperationBatch).mock.calls[0]!
	expect(operation).toBe('move')
	expect(entries).toEqual([{
		source: node.encodedSource,
		destination: root + '/%D0%BD%D0%BE%D0%B2%D0%BE%D0%B5%20%23%25.txt',
		fileId: 42,
		overwrite: false,
	}])
	expect(node.source).toBe(oldSource)
	expect(node.status).toBe(NodeStatus.LOADING)
	expect(store.renamingNode).toBeUndefined()
	expect(selection.selected).toEqual([])
	expect(selection.anchor).toBeNull()

	selection.set([other.source])
	emit('files:node:rename', other)
	store.newNodeName = 'other changed.txt'
	vi.mocked(runFileOperationBatch).mockImplementationOnce(async (_, entries, __, success) => {
		await success(entries[0]!, 0)
		return completed(entries[0]!.source)
	})
	await expect(store.rename()).resolves.toBe(true)
	expect(other.basename).toBe('other changed.txt')
	selection.set([other.source])

	resolve()
	await expect(pending).resolves.toBe(true)
	expect(node.basename).toBe('новое #%.txt')
	expect(node.status).toBeUndefined()
	expect(selection.selected).toEqual([other.source])
	expect(axios).not.toHaveBeenCalled()
})

test('supports a direct rename for a session mount and clears only the renamed selection', async () => {
	const store = useRenamingStore()
	const selection = useSelectionStore()
	const node = file('old.txt')
	const other = file('other.txt', 43)
	selection.set([node.source, other.source])
	emit('files:node:rename', node)
	store.newNodeName = 'new.txt'
	vi.mocked(runFileOperationBatch).mockImplementationOnce(async (_, entries, execute, success) => {
		await execute(entries[0]!, 0)
		await success(entries[0]!, 0)
		return completed(entries[0]!.source)
	})

	await expect(store.rename()).resolves.toBe(true)
	expect(axios).toHaveBeenCalledWith({
		method: 'MOVE',
		url: root + '/old.txt',
		headers: { Destination: root + '/new.txt', Overwrite: 'F' },
	})
	expect(node.basename).toBe('new.txt')
	expect(selection.selected).toEqual([other.source])
})

test('keeps the original name and clears the busy state if the server refuses the rename', async () => {
	const store = useRenamingStore()
	const node = file('old.txt')
	emit('files:node:rename', node)
	store.newNodeName = 'taken.txt'
	vi.mocked(runFileOperationBatch).mockImplementationOnce(async (_, entries, __, ___, options) => {
		options?.onServerAccepted?.()
		return completed(entries[0]!.source, 'conflict')
	})

	await expect(store.rename()).rejects.toThrow('Could not rename')
	expect(node.basename).toBe('old.txt')
	expect(node.status).toBeUndefined()
})

test('keeps a completed rename if the new extension metadata cannot be fetched', async () => {
	const store = useRenamingStore()
	const node = file('old.txt')
	useUserConfigStore().userConfig.show_dialog_file_extension = false
	emit('files:node:rename', node)
	store.newNodeName = 'new.md'
	vi.mocked(fetchNode).mockRejectedValueOnce(new Error('metadata unavailable'))
	vi.mocked(runFileOperationBatch).mockImplementationOnce(async (_, entries, __, success) => {
		await success(entries[0]!, 0)
		return completed(entries[0]!.source)
	})

	await expect(store.rename()).resolves.toBe(true)
	expect(node.basename).toBe('new.md')
	expect(store.renamingNode).toBeUndefined()
	expect(node.status).toBeUndefined()
})
