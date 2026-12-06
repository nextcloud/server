/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type * as AuthModule from '@nextcloud/auth'
import type { IUpload } from '@nextcloud/files/upload'

import axios from '@nextcloud/axios'
import { Folder, Permission } from '@nextcloud/files'
import { Uploader, UploadStatus } from '@nextcloud/files/upload'
import { afterEach, expect, test, vi } from 'vitest'
import { observeUploadBatches } from '../store/uploadBatches.ts'
import { observeUploadOperations } from '../store/uploadOperations.ts'

vi.mock('@nextcloud/auth', async (importOriginal) => ({
	...await importOriginal<typeof AuthModule>(),
	getCurrentUser: () => ({ uid: 'test', isAdmin: false }),
}))

function pickerFile(path: string) {
	const file = new File(['abc'], path.split('/').pop()!)
	Object.defineProperty(file, 'webkitRelativePath', { value: path })
	return file
}

function picker() {
	const folder = new Folder({
		id: 1,
		owner: 'test',
		permissions: Permission.ALL,
		root: '/files/test',
		source: 'https://cloud.example.test/remote.php/dav/files/test',
	})
	const uploader = new Uploader(false, folder)
	const { batches } = observeUploadBatches(uploader)
	observeUploadOperations(uploader)
	return { uploader, batches }
}

afterEach(() => vi.restoreAllMocks())

const existingCollection = {
	status: 207,
	data: '<d:multistatus xmlns:d="DAV:"><d:response><d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response></d:multistatus>',
}

test('preserves reserved characters in nested upload destinations', async () => {
	const { uploader } = picker()
	const parent = 'Отчёты #? 100%'
	const child = '?#% каталог'
	const file = '#?%.txt'
	const base = 'https://cloud.example.test/remote.php/dav/files/test'
	const folderUrl = [base, encodeURIComponent(parent), encodeURIComponent(child)].join('/')
	const head = vi.spyOn(axios, 'head').mockRejectedValue({ isAxiosError: true, response: { status: 404 } })
	const request = vi.spyOn(axios, 'request').mockResolvedValue({} as never)
	await uploader.batchUpload(parent, [pickerFile(child + '/' + file)])
	expect(head.mock.calls.map(([url]) => url)).toContain(folderUrl)
	expect(request.mock.calls.map(([options]) => [options.method, options.url])).toEqual(expect.arrayContaining([
		['MKCOL', folderUrl],
		['PUT', folderUrl + '/' + encodeURIComponent(file)],
	]))
})

test('picker keeps the sibling transfer running and reports the folder result only after it finishes', async () => {
	const { uploader, batches } = picker()
	const slow = Promise.withResolvers<void>()
	vi.spyOn(axios, 'head').mockResolvedValue({} as never)
	const requests = vi.spyOn(axios, 'request').mockImplementation(async (options) => {
		if (options.method === 'PROPFIND') {
			return existingCollection as never
		}
		if (options.url?.endsWith('/failed.txt')) {
			throw new Error('Rejected by storage')
		}
		await slow.promise
		return {} as never
	})
	const finished = vi.fn()
	uploader.addEventListener('finished', finished)
	const transfer = uploader.batchUpload('', [pickerFile('album/failed.txt'), pickerFile('album/slow.txt')])
	const result = expect(transfer).rejects.toThrow()
	try {
		await vi.waitFor(() => expect(requests.mock.calls.filter(([options]) => options.method === 'PUT')).toHaveLength(2))
		expect(batches.value[0].completed.value).toBe(false)
		expect(finished).not.toHaveBeenCalled()
	} finally {
		slow.resolve()
	}
	await result
	await vi.waitFor(() => expect(finished).toHaveBeenCalledTimes(1))
	expect(batches.value[0].completed.value).toBe(true)
	expect(batches.value[0].entries.value).toEqual(expect.arrayContaining([
		expect.objectContaining({ path: 'album/failed.txt', status: 'failed' }),
		expect.objectContaining({ path: 'album/slow.txt', status: 'finished' }),
	]))
})

test('inaccessible directory blocks its children while independent top-level files finish', async () => {
	const { uploader, batches } = picker()
	vi.spyOn(axios, 'head').mockImplementation(async (url) => {
		if (String(url).endsWith('/denied')) {
			throw new Error('Access denied')
		}
		return {} as never
	})
	const requests = vi.spyOn(axios, 'request').mockImplementation(async (options) => (options.method === 'PROPFIND' ? existingCollection : {}) as never)
	await expect(uploader.batchUpload('', [pickerFile('denied/nested/a'), pickerFile('ok')])).rejects.toThrow()
	expect(requests.mock.calls.filter(([request]) => request.method === 'PUT').map(([request]) => request.url)).toEqual([expect.stringMatching(/\/ok$/)])
	expect(batches.value[0].entries.value).toEqual(expect.arrayContaining([
		expect.objectContaining({ path: 'denied', kind: 'directory', status: 'failed' }),
		expect.objectContaining({ path: 'denied/nested/a', status: 'blocked' }),
		expect.objectContaining({ path: 'ok', status: 'finished' }),
	]))
})

test('single upload resolves only after its DAV response and emits one terminal result', async () => {
	const { uploader } = picker()
	const put = Promise.withResolvers<void>()
	const requests = vi.spyOn(axios, 'request').mockImplementation(async () => {
		await put.promise
		return {} as never
	})
	const outcomes: IUpload['status'][] = []
	uploader.addEventListener('uploadFinished', ({ detail }) => {
		outcomes.push(detail.status)
	})
	const promise = uploader.upload('one', pickerFile('one'))
	try {
		await vi.waitFor(() => expect(requests).toHaveBeenCalledTimes(1))
		expect(outcomes).toEqual([])
	} finally {
		put.resolve()
	}
	expect((await promise).status).toBe(UploadStatus.FINISHED)
	expect(outcomes).toEqual([UploadStatus.FINISHED])
})

test('chunked upload waits for every PUT and the final assembly response', async () => {
	const { uploader } = picker()
	const chunk = Promise.withResolvers<void>()
	const assembly = Promise.withResolvers<void>()
	const notices: IUpload['status'][] = []
	uploader.addEventListener('uploadFinished', ({ detail }) => {
		notices.push(detail.status)
	})
	const requests = vi.spyOn(axios, 'request').mockImplementation(async (options) => {
		if (options.method === 'PUT' && options.url?.endsWith('/1')) {
			await chunk.promise
		}
		if (options.method === 'MOVE') {
			await assembly.promise
		}
		return {} as never
	})
	const methods = () => requests.mock.calls.map(([options]) => options.method)
	const file = new File([new Uint8Array(11 * 1024 * 1024)], 'archive.zip')
	const transfer = uploader.upload(file.name, file)
	try {
		await vi.waitFor(() => expect(methods().filter((method) => method === 'PUT')).toHaveLength(2))
		expect(methods()).not.toContain('MOVE')
		chunk.resolve()
		await vi.waitFor(() => expect(methods()).toContain('MOVE'))
		expect(notices).toEqual([])
		expect(uploader.queue[0].status).toBe(UploadStatus.ASSEMBLING)
	} finally {
		chunk.resolve()
		assembly.resolve()
	}
	expect((await transfer).status).toBe(UploadStatus.FINISHED)
	expect(notices).toEqual([UploadStatus.FINISHED])
})
