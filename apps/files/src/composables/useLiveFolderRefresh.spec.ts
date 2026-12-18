/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode, IView } from '@nextcloud/files'

import { showInfo } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { File, Folder } from '@nextcloud/files'
import { listen } from '@nextcloud/notify_push'
import { cleanup, render } from '@testing-library/vue'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import { getChildrenSummary } from '../services/Files.ts'
import { fetchNode } from '../services/WebdavClient.ts'
import { getNodesById } from '../services/WebDavSearch.ts'
import { useActiveStore } from '../store/active.ts'
import { useFilesStore } from '../store/files.ts'
import { usePathsStore } from '../store/paths.ts'
import { useSearchStore } from '../store/search.ts'
import { MAX_CHANGED_NODES, MAX_PENDING_IDS, MAX_RECONCILE_INTERVAL, RECONCILE_INTERVAL, RETRY_DELAY, useLiveFolderRefresh } from './useLiveFolderRefresh.ts'

const handlers = vi.hoisted(() => ({} as Record<string, (name: string, body: unknown) => void>))

vi.mock('@nextcloud/notify_push', () => ({
	listen: vi.fn((name: string, handler: (name: string, body: unknown) => void) => {
		handlers[name] = handler
		return true
	}),
}))
vi.mock('@nextcloud/auth', async (importOriginal) => ({
	...await importOriginal(),
	getCurrentUser: () => ({ uid: 'alice' }),
}))
vi.mock('@nextcloud/dialogs', () => ({ showInfo: vi.fn() }))
vi.mock('@nextcloud/sharing/public', () => ({ isPublicShare: () => false }))
vi.mock('@nextcloud/event-bus', async (importOriginal) => ({
	...await importOriginal(),
	emit: vi.fn(),
}))
vi.mock('../services/WebDavSearch.ts', () => ({ getNodesById: vi.fn() }))
vi.mock('../services/WebdavClient.ts', () => ({ fetchNode: vi.fn() }))
vi.mock('../services/Files.ts', () => ({ getChildrenSummary: vi.fn() }))

const base = 'https://cloud.example.com/remote.php/dav/files/alice'
const goToRoute = vi.fn()
window.OCP = { Files: { Router: { params: { view: 'files' }, query: { dir: '/folder' }, goToRoute } } } as unknown as typeof window.OCP

/**
 * @param id - The file id
 * @param path - The path within the user files
 * @param attributes - The attributes
 */
function file(id: number, path: string, attributes: Record<string, unknown> = {}) {
	return new File({ id, owner: 'alice', source: `${base}${path}`, root: '/files/alice', mime: 'text/plain', attributes: { etag: `etag-${id}`, ...attributes } })
}

/**
 * @param id - The file id
 * @param path - The path within the user files
 */
function folderAt(id: number, path: string) {
	return new Folder({ id, owner: 'alice', source: `${base}${path}`.replace(/\/$/, ''), root: '/files/alice' })
}

const root = folderAt(1, '/')
const folder = folderAt(10, '/folder')
const report = file(11, '/folder/report.md')
const notes = file(12, '/folder/notes.md')

/**
 * Serve these nodes from SEARCH and PROPFIND, filtered like the server does:
 * a SEARCH only returns the nodes below its scope, never the scope itself,
 * and fails when the scope does not exist
 *
 * @param nodes - The nodes that exist
 */
function serve(nodes: INode[]) {
	vi.mocked(getNodesById).mockImplementation(async (fileIds, options = {}) => {
		const scope = !options.dir || options.dir === '/' ? '' : options.dir
		if (scope && !nodes.some((node) => node.path === scope)) {
			throw Object.assign(new Error('Not found'), { status: 404 })
		}
		return nodes.filter((node) => fileIds.includes(node.fileid!) && node.path.startsWith(`${scope}/`) && node.path !== '/')
	})
	vi.mocked(fetchNode).mockImplementation(async (path) => {
		const node = nodes.find((node) => node.path === path)
		if (!node) {
			throw Object.assign(new Error('Not found'), { status: 404 })
		}
		return node as File
	})
	vi.mocked(getChildrenSummary).mockImplementation(async (path) => {
		if (!nodes.some((node) => node.path === path)) {
			throw Object.assign(new Error('Not found'), { status: 404 })
		}
		return nodes
			.filter((node) => node.path !== '/' && node.dirname === path)
			.map((node) => ({ fileid: node.fileid!, etag: String(node.attributes.etag), basename: node.basename }))
	})
}

/**
 * Mount a component using the composable, with the given folder open
 *
 * @param current - The open folder
 * @param children - Its children
 * @param view - The current view id
 */
function mountList(current: Folder, children: INode[], view = 'files') {
	const filesStore = useFilesStore()
	filesStore.updateNodes([root, current, ...children])
	filesStore.setRoot({ service: 'files', root })
	usePathsStore().addPath({ service: 'files', path: current.path, source: current.source })
	;(current as Folder & { _children?: string[] })._children = children.map((node) => node.source)
	const activeStore = useActiveStore()
	activeStore.activeFolder = current
	activeStore.activeView = { id: view } as IView
	window.OCP.Files.Router.query = { dir: current.path }

	render(defineComponent({
		template: '<div />',
		setup: () => useLiveFolderRefresh(),
	}))
}

/**
 * @param fileIds - The pushed file ids
 */
function push(fileIds: number[]) {
	handlers.notify_file_id!('notify_file_id', fileIds)
}

/**
 * Let the queued refresh run
 */
async function settle() {
	await new Promise((resolve) => setTimeout(resolve, 0))
}

let clock = Date.now()

describe('composable: useLiveFolderRefresh', () => {
	beforeEach(() => {
		vi.mocked(emit).mockClear()
		vi.mocked(showInfo).mockClear()
		goToRoute.mockClear()
		vi.mocked(getNodesById).mockReset()
		vi.mocked(fetchNode).mockReset()
		vi.mocked(getChildrenSummary).mockReset()
		setActivePinia(createPinia())
		serve([root, folder, report, notes])
		// Each test starts after the reconcile delays of the previous ones
		// Module state keeps the last reconcile of each folder, tests with fake timers move the time forward
		clock += 60 * 60_000
		vi.useFakeTimers({ toFake: ['Date'] })
		vi.setSystemTime(clock)
	})

	afterEach(() => {
		cleanup()
		vi.useRealTimers()
	})

	it('listens to file changes with their ids once', () => {
		mountList(folder, [report])
		mountList(folder, [report])

		expect(listen).toHaveBeenCalledTimes(2)
		expect(listen).toHaveBeenCalledWith('notify_file_id', expect.any(Function))
		expect(listen).toHaveBeenCalledWith('notify_file', expect.any(Function))
	})

	it('ignores changes outside of the current folder', async () => {
		mountList(folder, [report])

		// A change in a sibling folder of the root: the root is pushed, an unknown id too
		push([99, 1])
		await settle()

		// Only checks that the current folder is still at its path, without searching the whole home folder
		expect(fetchNode).toHaveBeenCalledWith('/folder')
		expect(getNodesById).not.toHaveBeenCalled()
		expect(emit).not.toHaveBeenCalled()
	})

	it('only fetches the changed and new children when the folder changed', async () => {
		mountList(folder, [report, notes])
		const updated = file(11, '/folder/report.md', { etag: 'new-etag' })
		const created = file(20, '/folder/new.md')
		serve([root, folder, updated, created, notes])

		push([11, 20, 10])
		await settle()

		expect(getChildrenSummary).toHaveBeenCalledWith('/folder')
		expect(getNodesById).toHaveBeenCalledOnce()
		expect(getNodesById).toHaveBeenCalledWith([11, 20], { dir: '/folder' })
		expect(emit).toHaveBeenCalledWith('files:node:updated', updated)
		expect(emit).toHaveBeenCalledWith('files:node:created', created)
		expect(emit).toHaveBeenCalledTimes(2)
	})

	it('updates the current folder without event', async () => {
		mountList(folder, [report])
		const changed = folderAt(10, '/folder')
		changed.attributes.etag = 'new-etag'
		serve([root, changed, report])

		push([11, 10])
		await settle()

		expect(useFilesStore().getNode(folder.source)?.attributes.etag).toBe('new-etag')
		expect(emit).not.toHaveBeenCalledWith('files:node:updated', changed)
	})

	it('does not fetch unknown ids when the current folder did not change', async () => {
		mountList(folder, [report])

		// A new file in a subfolder: its parent is pushed, not the current folder
		push([30, 31])
		await settle()

		expect(getNodesById).not.toHaveBeenCalled()
	})

	it('matches a file listed twice by path', async () => {
		const first = file(11, '/folder/report.md')
		const second = file(11, '/folder/report (2).md')
		mountList(folder, [first, second])
		// The second share of the file was removed
		serve([root, folder, first])

		push([11, 10])
		await settle()

		// Deleted first: the update refetches every stored node with that id
		expect(vi.mocked(emit).mock.calls).toEqual([['files:node:deleted', second], ['files:node:updated', first]])
	})

	it('moves renamed children', async () => {
		mountList(folder, [report])
		const renamed = file(11, '/folder/final report.md')
		serve([root, folder, renamed])

		push([11, 10])
		await settle()

		expect(emit).toHaveBeenCalledWith('files:node:moved', { node: renamed, oldSource: report.source })
		expect(emit).not.toHaveBeenCalledWith('files:node:deleted', report)
	})

	it('ignores new nodes deeper in the folder', async () => {
		mountList(folder, [report])
		serve([root, folder, report, file(30, '/folder/sub/deep.md')])

		push([30, 10])
		await settle()

		expect(emit).not.toHaveBeenCalled()
	})

	it('deletes children that are not in the folder anymore', async () => {
		mountList(folder, [report, notes])
		serve([root, folder, report, file(12, '/elsewhere/notes.md')])

		push([12, 10, 1])
		await settle()

		expect(emit).toHaveBeenCalledWith('files:node:deleted', notes)
		expect(emit).toHaveBeenCalledTimes(1)
	})

	it('reconciles the folder when only the folder itself changed', async () => {
		mountList(folder, [report, notes])
		// notes.md went to the trash bin, older notify_push versions only push its parent
		serve([root, folder, report])

		push([10])
		await settle()

		expect(getChildrenSummary).toHaveBeenCalledWith('/folder')
		expect(emit).toHaveBeenCalledWith('files:node:deleted', notes)
		expect(getNodesById).toHaveBeenCalledWith([], { dir: '/folder' })
	})

	it('reconciles the folder when too many children changed', async () => {
		const children = Array.from({ length: MAX_CHANGED_NODES + 1 }, (_, index) => file(100 + index, `/folder/${index}.md`))
		mountList(folder, children)
		serve([root, folder, ...children])

		push(children.map((child) => child.fileid!))
		await settle()

		expect(getChildrenSummary).toHaveBeenCalledWith('/folder')
		expect(getNodesById).toHaveBeenCalledWith([], { dir: '/folder' })
	})

	it('follows the current folder when it was moved', async () => {
		mountList(folder, [report])
		const moved = folderAt(10, '/archive/folder')
		serve([root, moved])

		push([1])
		await settle()

		expect(emit).toHaveBeenCalledWith('files:node:moved', { node: moved, oldSource: folder.source })
		expect(goToRoute).toHaveBeenCalledWith(null, { view: 'files', fileid: '10' }, { dir: '/archive/folder' })
	})

	it('replaces the current folder and keeps its children', async () => {
		mountList(folder, [report, notes])
		const changed = folderAt(10, '/folder')
		serve([root, changed, report, notes])

		push([11, 10])
		await settle()

		const activeFolder = useActiveStore().activeFolder as Folder & { _children?: string[] }
		expect(activeFolder).toStrictEqual(changed)
		expect(activeFolder._children).toEqual([report.source, notes.source])
		expect(useFilesStore().getNode(folder.source)).toStrictEqual(changed)
	})

	it('follows the current folder when it was renamed, its parent never listed', async () => {
		const nested = folderAt(30, '/parent/nested')
		mountList(nested, [])
		const renamed = folderAt(30, '/parent/renamed')
		serve([root, renamed])

		push([30, 31])
		await settle()

		expect(emit).toHaveBeenCalledWith('files:node:moved', { node: renamed, oldSource: nested.source })
		expect(goToRoute).toHaveBeenCalledWith(null, { view: 'files', fileid: '30' }, { dir: '/parent/renamed' })
	})

	it('detects the deletion of the current folder when its parent was never listed', async () => {
		const deep = folderAt(40, '/a/b/deep')
		const a = folderAt(41, '/a')
		const b = folderAt(42, '/a/b')
		mountList(deep, [])
		serve([root, a, b])

		// Trashed without its own id, before nextcloud/notify_push#776
		push([42, 41, 1])
		await settle()

		expect(emit).toHaveBeenCalledWith('files:node:deleted', deep)
		expect(goToRoute).toHaveBeenCalledWith(null, { view: 'files', fileid: '42' }, { dir: '/a/b' })
	})

	it('goes to the closest remaining ancestor when the current folder was deleted with its parent', async () => {
		const deep = folderAt(50, '/c/d/deep')
		const c = folderAt(51, '/c')
		mountList(deep, [])
		serve([root, c])

		push([52, 51, 1])
		await settle()

		expect(emit).toHaveBeenCalledWith('files:node:deleted', deep)
		expect(goToRoute).toHaveBeenCalledWith(null, { view: 'files', fileid: '51' }, { dir: '/c' })
	})

	it('goes to the root folder when the current folder was deleted', async () => {
		mountList(folder, [report])
		serve([root])

		push([1])
		await settle()

		expect(emit).toHaveBeenCalledWith('files:node:deleted', folder)
		expect(showInfo).toHaveBeenCalledOnce()
		expect(goToRoute).toHaveBeenCalledWith(null, { view: 'files' }, { dir: '/' })
	})

	it('waits for the page to be visible', async () => {
		const visibility = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden')
		mountList(folder, [report, notes])

		push([11, 10])
		await settle()
		expect(getNodesById).not.toHaveBeenCalled()

		visibility.mockReturnValue('visible')
		document.dispatchEvent(new Event('visibilitychange'))
		await settle()
		expect(getNodesById).toHaveBeenCalledWith([11], { dir: '/folder' })
		visibility.mockRestore()
	})

	it('only refreshes the files view', async () => {
		mountList(folder, [report], 'recent')

		push([11, 10])
		await settle()

		expect(getNodesById).not.toHaveBeenCalled()
	})

	it('reconciles the root folder when shares changed', async () => {
		mountList(root, [folder])

		handlers.notify_file!('notify_file', null)
		await settle()

		expect(getChildrenSummary).toHaveBeenCalledWith('/')
	})

	it('reconciles any folder when shares changed, file changes can be merged in the same push', async () => {
		mountList(folder, [report])
		const created = file(20, '/folder/new.md')
		serve([root, folder, report, created])

		handlers.notify_file!('notify_file', null)
		await settle()

		expect(getChildrenSummary).toHaveBeenCalledWith('/folder')
		expect(emit).toHaveBeenCalledWith('files:node:created', created)
	})

	it('adds files moved into the folder that were listed before in a subfolder', async () => {
		const sub = folderAt(51, '/folder/sub')
		const listedBefore = file(50, '/folder/sub/a.md')
		mountList(folder, [report, sub])
		useFilesStore().updateNodes([listedBefore])
		const moved = file(50, '/folder/a.md')
		serve([root, folder, report, sub, moved])

		push([50, 51, 10])
		await settle()

		expect(emit).toHaveBeenCalledWith('files:node:created', moved)
	})

	it('removes trashed children when another child changed in the same push', async () => {
		mountList(folder, [report, notes])
		const updated = file(11, '/folder/report.md', { etag: 'new-etag' })
		// notes.md went to the trash bin, its id is not pushed before nextcloud/notify_push#776
		serve([root, folder, updated])

		push([11, 10])
		await settle()

		expect(emit).toHaveBeenCalledWith('files:node:deleted', notes)
		expect(emit).toHaveBeenCalledWith('files:node:updated', updated)
	})

	it('waits for the local search to end', async () => {
		mountList(folder, [report])
		const searchStore = useSearchStore()
		searchStore.query = 'report'

		push([11, 10])
		await settle()
		expect(getChildrenSummary).not.toHaveBeenCalled()

		searchStore.query = ''
		await settle()
		expect(getChildrenSummary).toHaveBeenCalledWith('/folder')
	})

	it('does not refresh encrypted folders', async () => {
		const encrypted = folderAt(10, '/folder')
		encrypted.attributes['is-encrypted'] = 1
		mountList(encrypted, [report])

		push([11, 10])
		await settle()

		expect(getChildrenSummary).not.toHaveBeenCalled()
		expect(getNodesById).not.toHaveBeenCalled()
	})

	it('waits for the listing of the current route', async () => {
		mountList(folder, [report])
		// The user opened another folder, its listing is loading
		window.OCP.Files.Router.query = { dir: '/other' }

		// Pushed while /other is loading
		push([61, 60])
		await settle()
		expect(getChildrenSummary).not.toHaveBeenCalled()

		const other = folderAt(60, '/other')
		;(other as Folder & { _children?: string[] })._children = []
		serve([root, other])
		useActiveStore().activeFolder = other
		await settle()
		expect(getChildrenSummary).toHaveBeenCalledWith('/other')
	})

	it('drops the refresh when the user navigated while it ran', async () => {
		mountList(folder, [report])
		const other = folderAt(60, '/other')
		vi.mocked(getChildrenSummary).mockImplementation(async () => {
			window.OCP.Files.Router.query = { dir: '/other' }
			useActiveStore().activeFolder = other
			return [{ fileid: 11, etag: 'new-etag', basename: 'report.md' }]
		})

		push([11, 10])
		await settle()

		expect(getNodesById).not.toHaveBeenCalled()
		expect(emit).not.toHaveBeenCalled()
		expect(useActiveStore().activeFolder?.fileid).toBe(60)
	})

	it('opens the new folder when the current one was replaced by another with the same name', async () => {
		mountList(folder, [report])
		const recreated = folderAt(99, '/folder')
		serve([root, recreated])

		push([99, 10, 1])
		await settle()

		expect(emit).toHaveBeenCalledWith('files:node:deleted', folder)
		expect(goToRoute).toHaveBeenCalledWith(null, { view: 'files', fileid: '99' }, { dir: '/folder' })
	})

	it('waits longer between reconciles of a folder that follow each other while they find nothing', async () => {
		vi.useFakeTimers({ now: clock })
		mountList(folder, [report, notes])
		serve([root, folder, report, notes])

		push([10])
		await vi.advanceTimersByTimeAsync(0)
		push([10])
		await vi.advanceTimersByTimeAsync(0)
		expect(getChildrenSummary).toHaveBeenCalledTimes(1)
		await vi.advanceTimersByTimeAsync(RECONCILE_INTERVAL)
		expect(getChildrenSummary).toHaveBeenCalledTimes(2)

		// The second one followed the first and found nothing: twice the interval
		push([10])
		await vi.advanceTimersByTimeAsync(RECONCILE_INTERVAL)
		expect(getChildrenSummary).toHaveBeenCalledTimes(2)
		await vi.advanceTimersByTimeAsync(RECONCILE_INTERVAL)
		expect(getChildrenSummary).toHaveBeenCalledTimes(3)
	})

	it('does not count pushed children with the same etag as a change', async () => {
		vi.useFakeTimers({ now: clock })
		mountList(folder, [report])
		serve([root, folder, report])

		push([11, 10])
		await vi.advanceTimersByTimeAsync(0)
		push([11, 10])
		await vi.advanceTimersByTimeAsync(RECONCILE_INTERVAL)
		expect(getChildrenSummary).toHaveBeenCalledTimes(2)

		push([11, 10])
		await vi.advanceTimersByTimeAsync(RECONCILE_INTERVAL)
		expect(getChildrenSummary).toHaveBeenCalledTimes(2)
	})

	it('does not wait longer when the previous reconcile was a while ago', async () => {
		vi.useFakeTimers({ now: clock })
		mountList(folder, [report])
		serve([root, folder, report])

		for (let index = 0; index < 4; index++) {
			push([10])
			await vi.advanceTimersByTimeAsync(2 * MAX_RECONCILE_INTERVAL)
		}
		expect(getChildrenSummary).toHaveBeenCalledTimes(4)

		// Pushed right after the last one
		push([10])
		await vi.advanceTimersByTimeAsync(0)
		push([10])
		await vi.advanceTimersByTimeAsync(RECONCILE_INTERVAL)
		expect(getChildrenSummary).toHaveBeenCalledTimes(6)
	})

	it('renames children with the same etag when the push has no file ids', async () => {
		mountList(folder, [report])
		const renamed = file(11, '/folder/renamed.md')
		serve([root, folder, renamed])

		handlers.notify_file!('notify_file', undefined)
		await settle()

		expect(getNodesById).toHaveBeenCalledWith([11], { dir: '/folder' })
		expect(emit).toHaveBeenCalledWith('files:node:moved', { node: renamed, oldSource: report.source })
	})

	it('drops the refresh when the files list fetched the folder again while it ran', async () => {
		mountList(folder, [report])
		const notesAdded = folderAt(10, '/folder') as Folder & { _children?: string[] }
		vi.mocked(getChildrenSummary).mockImplementation(async () => {
			notesAdded._children = [report.source, notes.source]
			useActiveStore().activeFolder = notesAdded
			return [{ fileid: 11, etag: 'new-etag', basename: 'report.md' }]
		})

		push([11, 10])
		await settle()

		expect(getNodesById).not.toHaveBeenCalled()
		expect(useActiveStore().activeFolder).toStrictEqual(notesAdded)
		expect((useActiveStore().activeFolder as Folder & { _children?: string[] })._children).toEqual([report.source, notes.source])
	})

	it('keeps the changes and retries after a failed refresh', async () => {
		vi.useFakeTimers({ now: clock })
		mountList(folder, [report])
		const updated = file(11, '/folder/report.md', { etag: 'new-etag' })
		serve([root, folder, updated])
		vi.mocked(getChildrenSummary).mockRejectedValueOnce(Object.assign(new Error('Server error'), { status: 500 }))

		push([11, 10])
		await vi.advanceTimersByTimeAsync(0)
		expect(emit).not.toHaveBeenCalled()

		await vi.advanceTimersByTimeAsync(RETRY_DELAY)
		expect(emit).toHaveBeenCalledWith('files:node:updated', updated)
	})

	it('reconciles instead of keeping too many ids while the page is hidden', async () => {
		const visibility = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden')
		mountList(folder, [report])
		serve([root, folder, report])

		push(Array.from({ length: MAX_PENDING_IDS + 1 }, (_, index) => 1000 + index))
		visibility.mockReturnValue('visible')
		document.dispatchEvent(new Event('visibilitychange'))
		await settle()

		expect(getChildrenSummary).toHaveBeenCalledWith('/folder')
		expect(getNodesById).not.toHaveBeenCalledWith(expect.arrayContaining([1000]), expect.anything())
	})

	it('fetches the current folder once when its parent changed', async () => {
		mountList(folder, [report])
		const updated = file(11, '/folder/report.md', { etag: 'new-etag' })
		serve([root, folder, updated])

		push([11, 10, 1])
		await settle()

		expect(vi.mocked(fetchNode).mock.calls.filter(([path]) => path === '/folder')).toHaveLength(1)
		expect(emit).toHaveBeenCalledWith('files:node:updated', updated)
	})

	it('drops pending changes when no list is mounted', async () => {
		const visibility = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden')
		mountList(folder, [report])
		push([11, 10])
		cleanup()

		visibility.mockReturnValue('visible')
		mountList(folder, [report])
		document.dispatchEvent(new Event('visibilitychange'))
		await settle()

		expect(getNodesById).not.toHaveBeenCalled()
		visibility.mockRestore()
	})
})
