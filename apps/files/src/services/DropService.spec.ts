/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFolder } from '@nextcloud/files'
import { observeUploadOperations } from '../store/uploadOperations.ts'
import type * as UploadModule from '@nextcloud/files/upload'
import type { RootDirectory } from './DropServiceUtils.ts'

import { showError, showInfo, showSuccess } from '@nextcloud/dialogs'
import { Folder, Permission } from '@nextcloud/files'
import { getUploader, UploadStatus } from '@nextcloud/files/upload'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getConflicts } from '../utils/conflicts.ts'
import { newNodeName } from '../utils/newNodeDialog.ts'
import { onDropExternalFiles } from './DropService.ts'
import { createDirectoryIfNotExists, Directory } from './DropServiceUtils.ts'


vi.mock('@nextcloud/dialogs')
vi.mock('@nextcloud/files/upload', async (importOriginal) => ({
	...await importOriginal<typeof UploadModule>(),
	getUploader: vi.fn(),
}))
vi.mock('../utils/conflicts.ts', () => ({ getConflicts: vi.fn() }))
vi.mock('../utils/newNodeDialog.ts')
vi.mock('./DropServiceUtils.ts', async (importOriginal) => ({
	...await importOriginal(),
	createDirectoryIfNotExists: vi.fn(),
}))
vi.mock('@nextcloud/capabilities', () => ({
	getCapabilities: () => ({
		files: {
			forbidden_filename_characters: ['/', '\\'],
			forbidden_filenames: ['.htaccess'],
			forbidden_filename_basenames: [],
			forbidden_filename_extensions: ['.part'],
		},
	}),
}))

/**
 * Build a folder node for `/{name}` owned by the test user.
 *
 * @param name - The folder name
 */
function folder(name: string) {
	return new Folder({
		id: 1,
		owner: 'test',
		permissions: Permission.ALL,
		root: '/files/test',
		source: `https://cloud.example.com/remote.php/dav/files/test/${name}`,
	})
}

describe('onDropExternalFiles', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		vi.mocked(getUploader).mockReturnValue(Object.assign(new EventTarget(), { queue: [] }) as never)
		vi.mocked(getConflicts).mockReturnValue([])
	})

	it('asks to rename an invalid entry before starting the upload', async () => {
		const root = new Directory('root', [new Directory('test\\')]) as RootDirectory
		vi.mocked(newNodeName).mockResolvedValue('test')

		await onDropExternalFiles(root, {} as IFolder, [])

		expect(newNodeName).toHaveBeenCalledWith('test\\', [], expect.objectContaining({ isFolder: true }))
		expect(root.contents[0].name).toBe('test')
	})

	it('aborts the upload if the rename is cancelled', async () => {
		const root = new Directory('root', [new Directory('test\\')]) as RootDirectory
		vi.mocked(newNodeName).mockResolvedValue(null)

		const uploads = await onDropExternalFiles(root, {} as IFolder, [])

		expect(uploads).toEqual([])
		expect(showInfo).toHaveBeenCalledWith('Upload cancelled, drop the files again to retry')
		expect(getUploader).not.toHaveBeenCalled()
		expect(getConflicts).not.toHaveBeenCalled()
	})

	it('does not report success after a directory creation failure', async () => {
		const root = new Directory('root', [new Directory('folder')]) as RootDirectory
		vi.mocked(createDirectoryIfNotExists).mockRejectedValue(new Error('Failed to create directory'))

		const uploads = await onDropExternalFiles(root, {} as IFolder, [])

		expect(uploads).toEqual([])
		expect(showError).toHaveBeenCalledWith('Unable to create the directory folder')
		expect(showSuccess).not.toHaveBeenCalled()
	})

	it('records every file and continues after an independent failure', async () => {
		const rejected = new File(['a'], 'failed.txt')
		const good = new File(['b'], 'ok.txt')
		const blocked = new File(['c'], 'blocked.txt')
		const folder = new Directory('folder', [rejected, good])
		const locked = new Directory('locked', [blocked])
		const root = new Directory('root', [folder, locked]) as RootDirectory
		const eta = new EventTarget()
		const entries: { path: string, status: string }[] = []
		const completed = vi.fn()
		eta.addEventListener('upload-batch-entry', (event) => {
			entries.push((event as CustomEvent).detail)
		})
		eta.addEventListener('upload-batch-complete', completed)
		const success = { status: UploadStatus.FINISHED }
		const upload = vi.fn().mockRejectedValueOnce(new Error('write failed')).mockResolvedValueOnce(success)
		vi.mocked(getUploader).mockReturnValue(Object.assign(eta, { upload, queue: [] }) as never)
		vi.mocked(createDirectoryIfNotExists)
			.mockResolvedValueOnce(undefined)
			.mockRejectedValueOnce(new Error('directory is read-only'))

		const uploaded = await onDropExternalFiles(root, { source: 'http://localhost/dav/files/user' } as IFolder, [])

		expect(uploaded).toEqual([success])
		expect(entries.filter(({ status }) => status === 'queued').map(({ path }) => path))
			.toEqual(['folder', 'folder/failed.txt', 'folder/ok.txt', 'locked', 'locked/blocked.txt'])
		expect(entries).toEqual(expect.arrayContaining([
			expect.objectContaining({ path: 'folder/failed.txt', status: 'failed' }),
			expect.objectContaining({ path: 'folder/ok.txt', status: 'finished' }),
			expect.objectContaining({ path: 'locked/blocked.txt', status: 'blocked' }),
		]))
		expect(upload).toHaveBeenCalledTimes(2)
		expect(completed).toHaveBeenCalledTimes(1)
		expect(showSuccess).not.toHaveBeenCalled()
	})

	it('does not start queued files after cancellation during directory creation', async () => {
		const root = new Directory('root', [
			new Directory('folder', [new File(['a'], 'first.txt')]),
			new File(['b'], 'second.txt'),
		]) as RootDirectory
		const eta = new EventTarget()
		const entries: { path: string, status: string }[] = []
		eta.addEventListener('upload-batch-entry', (event) => entries.push((event as CustomEvent).detail))
		const queue: ReturnType<typeof getUploader>['queue'] = []
		const upload = vi.fn()
		const directoryStarted = Promise.withResolvers<void>()
		const directorySettled = Promise.withResolvers<void>()
		vi.mocked(getUploader).mockReturnValue(Object.assign(eta, { upload, queue }) as never)
		vi.mocked(createDirectoryIfNotExists).mockImplementation(() => {
			directoryStarted.resolve()
			return directorySettled.promise
		})

		const batch = onDropExternalFiles(root, { source: 'http://localhost/dav/files/user' } as IFolder, [])
		try {
			await directoryStarted.promise
			observeUploadOperations(getUploader()).cancelPreparation()
		} finally {
			directorySettled.resolve()
			await batch
		}

		expect(upload).not.toHaveBeenCalled()
		expect(entries).toEqual(expect.arrayContaining([
			expect.objectContaining({ path: 'folder/first.txt', status: 'cancelled' }),
			expect.objectContaining({ path: 'second.txt', status: 'cancelled' }),
		]))
		expect(queue).toHaveLength(0)
	})
})
