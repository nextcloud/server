/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFilePickerButton } from '@nextcloud/dialogs'
import type { IFolder, INode, IView } from '@nextcloud/files'
import type * as filesDav from '@nextcloud/files/dav'

import { File, Folder, Permission } from '@nextcloud/files'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { getContents } from '../services/Files.ts'
import { fetchNode } from '../services/WebdavClient.ts'
import { action } from './moveOrCopyAction.ts'

type ButtonFactory = (nodes: INode[], path: string) => IFilePickerButton[]

const picker = vi.hoisted(() => {
	class FilePickerClosed extends Error {}

	return {
		FilePickerClosed,
		startAt: vi.fn(),
		buttonFactory: undefined as undefined | ButtonFactory,
		destination: undefined as unknown as IFolder,
		action: 'Move' as 'Move' | 'Copy',
		pickError: undefined as Error | undefined,
	}
})

const davRootPath = vi.hoisted(() => ({ current: '/files/test' }))
const davClient = vi.hoisted(() => ({
	moveFile: vi.fn(async () => {}),
	copyFile: vi.fn(async () => {}),
}))

vi.mock('@nextcloud/dialogs', () => ({
	FilePickerClosed: picker.FilePickerClosed,
	getFilePickerBuilder: vi.fn(() => {
		const builder = {
			allowDirectories: vi.fn(() => builder),
			setFilter: vi.fn(() => builder),
			setCanPick: vi.fn(() => builder),
			setMimeTypeFilter: vi.fn(() => builder),
			setMultiSelect: vi.fn(() => builder),
			setButtonFactory: vi.fn((factory: ButtonFactory) => {
				picker.buttonFactory = factory
				return builder
			}),
			startAt: vi.fn((path: string) => {
				picker.startAt(path)
				return builder
			}),
			build: vi.fn(() => ({
				pick: vi.fn(async () => {
					if (picker.pickError) {
						throw picker.pickError
					}
					const buttons: IFilePickerButton[] = picker.buttonFactory!([picker.destination], picker.destination.path)
					const button = buttons.find(({ label }) => label.startsWith(picker.action))
					await button!.callback([picker.destination])
					return [picker.destination.path]
				}),
			})),
		}
		return builder
	}),
	openConflictPicker: vi.fn(),
	showError: vi.fn(),
	showLoading: vi.fn(() => ({ hideToast: vi.fn() })),
}))

vi.mock('@nextcloud/event-bus')

vi.mock('@nextcloud/files/dav', async (importOriginal) => ({
	...await importOriginal<typeof filesDav>(),
	defaultRootPath: '/files/test',
	getClient: vi.fn(() => davClient),
	getRootPath: vi.fn(() => davRootPath.current),
}))

vi.mock('../services/Files.ts', () => ({
	getContents: vi.fn(async () => ({ folder: undefined, contents: [] })),
}))

vi.mock('../services/WebdavClient.ts', () => ({
	fetchNode: vi.fn(),
}))

const view = {
	id: 'files',
	name: 'Files',
} as IView

let nextId = 1

/**
 * Build a folder node for `/{path}` owned by the test user.
 *
 * @param path - The folder path relative to the user root
 */
function folder(path: string): Folder {
	return new Folder({
		id: nextId++,
		owner: 'test',
		root: '/files/test',
		permissions: Permission.ALL,
		source: `https://cloud.domain.com/remote.php/dav/files/test${path}`,
	})
}

/**
 * Build a file node inside a folder.
 *
 * @param dirname - The parent folder path
 * @param name - The file name
 */
function file(dirname: string, name = 'file.txt'): File {
	return new File({
		id: nextId++,
		owner: 'test',
		mime: 'text/plain',
		root: '/files/test',
		permissions: Permission.ALL,
		source: `https://cloud.domain.com/remote.php/dav/files/test${dirname}/${name}`,
	})
}

describe('Move or copy action', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		window.sessionStorage.clear()
		picker.destination = folder('/FolderB')
		picker.action = 'Move'
		picker.pickError = undefined
		davRootPath.current = '/files/test'
		vi.mocked(fetchNode).mockImplementation(async (path) => folder(path))
		vi.mocked(getContents).mockResolvedValue({
			folder: folder('/FolderB'),
			contents: [],
		})
	})

	test('remembers the destination of a move for the next move', async () => {
		const current = folder('/FolderA')

		const first = await action.execBatch!({
			nodes: [file('/FolderA', 'first.txt')],
			view,
			folder: current,
			contents: [],
		})

		expect(first).toStrictEqual([true])
		expect(picker.startAt).toHaveBeenLastCalledWith('/FolderA')
		expect(davClient.moveFile).toHaveBeenCalledTimes(1)
		expect(fetchNode).not.toHaveBeenCalled()

		const second = await action.execBatch!({
			nodes: [file('/FolderA', 'second.txt')],
			view,
			folder: current,
			contents: [],
		})

		expect(second).toStrictEqual([true])
		expect(fetchNode).toHaveBeenCalledWith('/FolderB')
		expect(picker.startAt).toHaveBeenLastCalledWith('/FolderB')
	})

	test('remembers the destination of a copy for the next copy', async () => {
		const current = folder('/FolderA')
		picker.action = 'Copy'

		const first = await action.execBatch!({
			nodes: [file('/FolderA', 'first.txt')],
			view,
			folder: current,
			contents: [],
		})

		expect(first).toStrictEqual([true])
		expect(picker.startAt).toHaveBeenLastCalledWith('/FolderA')
		expect(davClient.copyFile).toHaveBeenCalledTimes(1)

		const second = await action.execBatch!({
			nodes: [file('/FolderA', 'second.txt')],
			view,
			folder: current,
			contents: [],
		})

		expect(second).toStrictEqual([true])
		expect(fetchNode).toHaveBeenCalledWith('/FolderB')
		expect(picker.startAt).toHaveBeenLastCalledWith('/FolderB')
	})

	test('falls back to the current folder if the remembered destination no longer exists', async () => {
		const current = folder('/FolderA')

		await action.execBatch!({
			nodes: [file('/FolderA', 'first.txt')],
			view,
			folder: current,
			contents: [],
		})

		vi.mocked(fetchNode).mockRejectedValue(Object.assign(new Error('Not found'), { status: 404 }))
		picker.destination = folder('/FolderC')

		const result = await action.execBatch!({
			nodes: [file('/FolderA', 'second.txt')],
			view,
			folder: current,
			contents: [],
		})

		expect(result).toStrictEqual([true])
		expect(fetchNode).toHaveBeenCalledWith('/FolderB')
		expect(picker.startAt).toHaveBeenLastCalledWith('/FolderA')
	})

	test('remembers the root folder without checking it', async () => {
		const current = folder('/FolderA')

		await action.execBatch!({
			nodes: [file('/FolderA', 'first.txt')],
			view,
			folder: current,
			contents: [],
		})

		picker.destination = folder('/')

		await action.execBatch!({
			nodes: [file('/FolderA', 'second.txt')],
			view,
			folder: current,
			contents: [],
		})
		await action.execBatch!({
			nodes: [file('/FolderA', 'third.txt')],
			view,
			folder: current,
			contents: [],
		})

		expect(picker.startAt).toHaveBeenLastCalledWith('/')
		expect(fetchNode).toHaveBeenCalledTimes(1)
	})

	test('does not check the remembered destination if it is the current folder', async () => {
		const current = folder('/FolderA')

		await action.execBatch!({
			nodes: [file('/FolderA', 'first.txt')],
			view,
			folder: current,
			contents: [],
		})

		picker.destination = folder('/FolderC')
		const inRememberedFolder = folder('/FolderB')
		await action.execBatch!({
			nodes: [file('/FolderB', 'second.txt')],
			view,
			folder: inRememberedFolder,
			contents: [],
		})

		expect(picker.startAt).toHaveBeenLastCalledWith('/FolderB')
		expect(fetchNode).not.toHaveBeenCalled()
	})

	test('falls back to the current folder if the remembered destination is not a folder', async () => {
		const current = folder('/FolderA')

		await action.execBatch!({
			nodes: [file('/FolderA', 'first.txt')],
			view,
			folder: current,
			contents: [],
		})

		vi.mocked(fetchNode).mockResolvedValue(file('/FolderB', 'replaced.txt'))

		await action.execBatch!({
			nodes: [file('/FolderA', 'second.txt')],
			view,
			folder: current,
			contents: [],
		})

		expect(picker.startAt).toHaveBeenLastCalledWith('/FolderA')
	})

	test('keeps the remembered destination when the picker is cancelled', async () => {
		const current = folder('/FolderA')

		await action.execBatch!({
			nodes: [file('/FolderA', 'first.txt')],
			view,
			folder: current,
			contents: [],
		})

		picker.pickError = new picker.FilePickerClosed('FilePicker: No nodes selected')
		const cancelled = await action.execBatch!({
			nodes: [file('/FolderA', 'second.txt')],
			view,
			folder: current,
			contents: [],
		})
		expect(cancelled).toStrictEqual([null])

		picker.pickError = undefined
		await action.execBatch!({
			nodes: [file('/FolderA', 'third.txt')],
			view,
			folder: current,
			contents: [],
		})

		expect(picker.startAt).toHaveBeenLastCalledWith('/FolderB')
	})

	test('falls back to the current folder if the remembered destination is not writable anymore', async () => {
		const current = folder('/FolderA')

		await action.execBatch!({
			nodes: [file('/FolderA', 'first.txt')],
			view,
			folder: current,
			contents: [],
		})

		vi.mocked(fetchNode).mockResolvedValue(Object.assign(folder('/FolderB'), { permissions: Permission.READ }))

		await action.execBatch!({
			nodes: [file('/FolderA', 'second.txt')],
			view,
			folder: current,
			contents: [],
		})

		expect(picker.startAt).toHaveBeenLastCalledWith('/FolderA')
	})

	test('does not share the remembered destination between the user files and a public share', async () => {
		const current = folder('/FolderA')

		await action.execBatch!({
			nodes: [file('/FolderA', 'first.txt')],
			view,
			folder: current,
			contents: [],
		})
		await action.execBatch!({
			nodes: [file('/FolderA', 'second.txt')],
			view,
			folder: current,
			contents: [],
		})
		expect(picker.startAt).toHaveBeenLastCalledWith('/FolderB')

		// The same browser tab now shows a public folder share with upload permission
		davRootPath.current = '/files/share-token'
		vi.mocked(fetchNode).mockClear()
		await action.execBatch!({
			nodes: [file('/FolderA', 'shared.txt')],
			view: { ...view, id: 'public-file-drop' } as IView,
			folder: current,
			contents: [],
		})

		expect(fetchNode).not.toHaveBeenCalled()
		expect(picker.startAt).toHaveBeenLastCalledWith('/FolderA')
	})

	test.each(['Move', 'Copy'] as const)('still moves or copies when the destination cannot be stored (%s)', async (method) => {
		const current = folder('/FolderA')
		picker.action = method
		// Browser storage is full: like a real full sessionStorage every write throws
		const quotaError = vi.spyOn(Storage.prototype, 'setItem')
			.mockImplementation(() => { throw new DOMException('The quota has been exceeded.', 'QuotaExceededError') })

		const result = await action.execBatch!({
			nodes: [file('/FolderA', 'first.txt')],
			view,
			folder: current,
			contents: [],
		})

		expect(quotaError).toHaveBeenCalledTimes(1)
		expect(result).toStrictEqual([true])
		if (method === 'Copy') {
			expect(davClient.copyFile).toHaveBeenCalledTimes(1)
			expect(davClient.moveFile).not.toHaveBeenCalled()
		} else {
			expect(davClient.moveFile).toHaveBeenCalledTimes(1)
			expect(davClient.copyFile).not.toHaveBeenCalled()
		}
	})
})
