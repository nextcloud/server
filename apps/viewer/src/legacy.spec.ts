/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { LegacyViewerApi } from './legacy.ts'

import { beforeEach, describe, expect, it, vi } from 'vitest'

const warn = vi.fn()
// What open() resolves with: the viewer tells its opener through it
let session = new EventTarget()
const viewerOpen = vi.fn()
const viewerClose = vi.fn()
const viewerCompare = vi.fn()
const viewerOpenFolder = vi.fn()
// What the registry answers: a grouped handler for pictures, one on its own for text
const handlers = new Map([
	['images', { id: 'images', group: 'media', enabled: (nodes: Array<{ mime?: string }>) => nodes.every((node) => node.mime?.startsWith('image/')) }],
	['text', { id: 'text', enabled: (nodes: Array<{ mime?: string }>) => nodes.every((node) => node.mime === 'text/markdown') }],
])
const canViewMock = vi.fn<(node?: unknown) => boolean>(() => true)
const stat = vi.fn()

vi.mock('@nextcloud/logger', () => ({
	getLoggerBuilder: () => ({
		setApp: () => ({ detectUser: () => ({ build: () => ({ warn, debug: vi.fn() }) }) }),
	}),
}))

vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: () => ({ uid: 'emma' }),
}))

vi.mock('@nextcloud/viewer', () => ({
	getViewer: () => ({ open: viewerOpen, openFolder: viewerOpenFolder, close: viewerClose, compare: viewerCompare }),
	canView: (node: unknown) => canViewMock(node),
	getHandlers: () => handlers,
}))

vi.mock('@nextcloud/files/dav', async (orig) => {
	// eslint-disable-next-line @typescript-eslint/consistent-type-imports -- vitest importOriginal idiom
	const actual = await orig<typeof import('@nextcloud/files/dav')>()
	return {
		...actual,
		getRootPath: () => '/files/emma',
		getRemoteURL: () => 'https://cloud.example/remote.php/dav',
		getClient: () => ({ stat }),
	}
})

const { installLegacyViewerApi } = await import('./legacy.ts')
const { Permission } = await import('@nextcloud/files')

/** The global the shim installs */
function viewer(): LegacyViewerApi {
	return window.OCA.Viewer as LegacyViewerApi
}

describe('OCA.Viewer compatibility layer', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		session = new EventTarget()
		viewerOpen.mockResolvedValue(session)
		viewerOpenFolder.mockResolvedValue(session)
		canViewMock.mockReturnValue(true)
		installLegacyViewerApi()
	})

	it('warns on every use, not just the first', () => {
		viewer().close()
		viewer().close()
		expect(warn).toHaveBeenCalledTimes(2)
		expect(warn.mock.calls[0][0]).toContain('removed in Nextcloud 39')
	})

	it('warns when a property is merely read', () => {
		expect(viewer().file).toBe('')
		expect(warn).toHaveBeenCalledOnce()
	})

	it('opens a file given by path, looking it up first', async () => {
		stat.mockResolvedValue({ data: { filename: '/files/emma/notes.md', basename: 'notes.md', mime: 'text/markdown', type: 'file', props: { fileid: 7 } } })

		await viewer().open({ path: '/notes.md' })

		expect(stat).toHaveBeenCalledWith('/files/emma/notes.md', expect.objectContaining({ details: true }))
		const [nodes, target] = viewerOpen.mock.calls[0]
		// A note is shown on its own, its folder not listed for it, as before
		expect(nodes).toHaveLength(1)
		expect(target.basename).toBe('notes.md')
		expect(viewerOpenFolder).not.toHaveBeenCalled()
	})

	// As the viewer app did for a picture, a video or a sound given no list
	it('pages through the folder of a picture opened alone', async () => {
		stat.mockResolvedValue({ data: { filename: '/files/emma/Holidays/x.jpg', basename: 'x.jpg', mime: 'image/jpeg', type: 'file', props: { fileid: 7 } } })

		await viewer().open({ path: '/Holidays/x.jpg', canLoop: false })

		expect(viewerOpen).not.toHaveBeenCalled()
		const [folder, target, options] = viewerOpenFolder.mock.calls[0]
		expect(folder.source).toMatch(/\/remote.php\/dav\/files\/emma\/Holidays$/)
		expect(folder.path).toBe('/Holidays')
		expect(target.basename).toBe('x.jpg')
		expect(options.canLoop).toBe(false)
	})

	it('reports moves in a folder it did not list as next', async () => {
		stat.mockResolvedValue({ data: { filename: '/files/emma/Holidays/x.jpg', basename: 'x.jpg', mime: 'image/jpeg', type: 'file', props: { fileid: 7 } } })
		const onPrev = vi.fn()
		const onNext = vi.fn()

		await viewer().open({ path: '/Holidays/x.jpg', onPrev, onNext })
		const other = { basename: 'y.jpg' }
		session.dispatchEvent(new CustomEvent('update:file', { detail: [other] }))

		expect(onNext).toHaveBeenCalledExactlyOnceWith(other)
		expect(onPrev).not.toHaveBeenCalled()
	})

	it('keeps to the list it is given, without listing the folder', async () => {
		const info = { fileid: 1, filename: '/a.jpg', basename: 'a.jpg', mime: 'image/jpeg' }

		await viewer().open({ fileInfo: info, list: [info] })

		expect(viewerOpen).toHaveBeenCalledOnce()
		expect(viewerOpenFolder).not.toHaveBeenCalled()
	})

	it('opens the node from the list rather than a second copy of it', async () => {
		const info = { fileid: 1, filename: '/a.jpg', basename: 'a.jpg', mime: 'image/jpeg' }
		const other = { fileid: 2, filename: '/b.jpg', basename: 'b.jpg', mime: 'image/jpeg' }

		await viewer().open({ fileInfo: info, list: [info, other] })

		const [nodes, target] = viewerOpen.mock.calls[0]
		expect(nodes).toHaveLength(2)
		expect(nodes).toContain(target)
		expect(target.fileid).toBe(1)
	})

	it('keeps a file that the list does not hold', async () => {
		const info = { fileid: 1, filename: '/a.jpg', basename: 'a.jpg', mime: 'image/jpeg' }
		const other = { fileid: 2, filename: '/b.jpg', basename: 'b.jpg', mime: 'image/jpeg' }

		await viewer().open({ fileInfo: info, list: [other] })

		const [nodes, target] = viewerOpen.mock.calls[0]
		expect(nodes).toHaveLength(2)
		expect(nodes).toContain(target)
	})

	it('addresses a file served from outside dav by its own source', async () => {
		await viewer().open({
			fileInfo: { source: 'https://cloud.example/apps/pizza/topping/pineapple.jpg', basename: 'pineapple.jpg', mime: 'image/jpeg' },
		})

		// Not on dav, so there is no folder to list for it
		expect(viewerOpenFolder).not.toHaveBeenCalled()
		const [, target] = viewerOpen.mock.calls[0]
		expect(target.source).toBe('https://cloud.example/apps/pizza/topping/pineapple.jpg')
		expect(target.basename).toBe('pineapple.jpg')
	})

	it('addresses a file with a dav source relative to its dav home', async () => {
		await viewer().open({
			fileInfo: { source: 'https://cloud.example/remote.php/dav/files/emma/Photos/2019/x.jpg', filename: '/Photos/2019/x.jpg', mime: 'image/jpeg' },
		})

		// A picture given no list pages through its folder
		const [, target] = viewerOpenFolder.mock.calls[0]
		expect(target.source).toBe('https://cloud.example/remote.php/dav/files/emma/Photos/2019/x.jpg')
		expect(target.root).toBe('/files/emma')
		expect(target.path).toBe('/Photos/2019/x.jpg')
	})

	it('addresses a file of another dav service relative to its home there', async () => {
		await viewer().open({
			fileInfo: { source: 'https://cloud.example/remote.php/dav/photos/emma/albums/Trip/x.jpg', mime: 'image/jpeg' },
		})

		const [, target] = viewerOpen.mock.calls[0]
		expect(target.root).toBe('/photos/emma')
		expect(target.basename).toBe('x.jpg')
	})

	it('reads the permissions dav answers as a string', async () => {
		// Shaped like what the photos app hands over
		await viewer().open({
			fileInfo: {
				fileid: 42,
				basename: 'x.jpg',
				filename: '/Photos/x.jpg',
				source: 'https://cloud.example/remote.php/dav/files/emma/Photos/x.jpg',
				mime: 'image/jpeg',
				mtime: Date.parse('2019-10-24T08:13:01Z'),
				etag: 'abc',
				hasPreview: true,
				permissions: 'CKWNVGDR',
			},
		})

		// A picture given no list pages through its folder
		const [, target] = viewerOpenFolder.mock.calls[0]
		expect(target.permissions).toBe(Permission.ALL)
	})

	it('passes the handler on to openWith', async () => {
		await viewer().openWith('richdocuments', { fileInfo: { fileid: 1, filename: '/a.pdf', mime: 'application/pdf' } })
		expect(viewerOpen.mock.calls[0][3]).toBe('richdocuments')
	})

	it('answers the getters with what the last open was given', async () => {
		const loadMore = () => []
		await viewer().open({
			fileInfo: { fileid: 1, filename: '/a.jpg', mime: 'image/jpeg' },
			list: [{ fileid: 1, filename: '/a.jpg', mime: 'image/jpeg' }],
			enableSidebar: false,
			canLoop: false,
			loadMore,
		})

		expect(viewer().file).toBe('/a.jpg')
		expect(viewer().enableSidebar).toBe(false)
		expect(viewer().canLoop).toBe(false)
		expect(viewer().loadMore).toBe(loadMore)
		// list was never a real getter on the viewer app, so it always read as
		// undefined; it answers with the files now rather than with nothing
		expect(viewer().list).toHaveLength(1)
	})

	it('forgets the file once closed', async () => {
		await viewer().open({ fileInfo: { fileid: 1, filename: '/a.jpg', mime: 'image/jpeg' } })
		expect(viewer().file).toBe('/a.jpg')

		viewer().close()

		expect(viewerClose).toHaveBeenCalledOnce()
		expect(viewer().file).toBe('')
	})

	it('forgets the file when the viewer closes itself', async () => {
		const onClose = vi.fn()
		const info = { fileid: 1, filename: '/a.jpg', mime: 'image/jpeg' }
		await viewer().open({ fileInfo: info, list: [info], onClose })

		// the viewer tells rather than being told
		session.dispatchEvent(new CustomEvent('close', { detail: [] }))

		expect(onClose).toHaveBeenCalledOnce()
		expect(viewer().file).toBe('')
	})

	it('tells which way the viewer moved, wrapping around the end', async () => {
		const onPrev = vi.fn()
		const onNext = vi.fn()
		const list = [1, 2, 3].map((fileid) => ({ fileid, filename: `/${fileid}.jpg`, mime: 'image/jpeg' }))
		await viewer().open({ fileInfo: list[0], list, onPrev, onNext })
		const [nodes] = viewerOpen.mock.calls[0]
		const moveTo = (index: number) => session.dispatchEvent(new CustomEvent('update:file', { detail: [nodes[index]] }))

		moveTo(1)
		moveTo(2)
		expect(onNext.mock.calls.map(([file]) => file)).toEqual([nodes[1], nodes[2]])
		// past the last one, back to the first
		moveTo(0)
		expect(onNext).toHaveBeenLastCalledWith(nodes[0])
		moveTo(2)
		expect(onPrev).toHaveBeenCalledExactlyOnceWith(nodes[2])
	})

	it('counts the files loaded on the way when telling which way', async () => {
		const onNext = vi.fn()
		const loadMore = vi.fn(() => [{ fileid: 2, filename: '/2.jpg', mime: 'image/jpeg' }])
		const fileInfo = { fileid: 1, filename: '/1.jpg', mime: 'image/jpeg' }
		await viewer().open({ fileInfo, list: [fileInfo], loadMore, onNext })
		const [more] = await viewerOpen.mock.calls[0][2].loadMore()

		session.dispatchEvent(new CustomEvent('update:file', { detail: [more] }))

		expect(onNext).toHaveBeenCalledExactlyOnceWith(more)
	})

	it('compares the file with the one given to compare it with, as the base', async () => {
		viewerCompare.mockResolvedValue(session)
		await viewer().compare({ fileid: 2, filename: '/new.md', mime: 'text/markdown' }, { fileid: 1, filename: '/old.md', mime: 'text/markdown' })

		const [file, base] = viewerCompare.mock.calls[0]
		expect(file.fileid).toBe(2)
		expect(base.fileid).toBe(1)
	})

	it('answers mimetypes by asking the handlers', () => {
		canViewMock.mockReturnValue(true)
		expect(viewer().mimetypes.includes('image/jpeg')).toBe(true)
		expect(viewer().mimetypes.indexOf('image/jpeg')).not.toBe(-1)

		canViewMock.mockReturnValue(false)
		expect(viewer().mimetypes.includes('application/x-nothing')).toBe(false)
		expect(viewer().mimetypes.indexOf('application/x-nothing')).toBe(-1)
	})

	it('still refuses what the viewer app refused', async () => {
		await expect(viewer().open({})).rejects.toThrow('needs either an URL or path')
		await expect(viewer().open({ path: 'relative.jpg' })).rejects.toThrow('absolute path')
	})
})
