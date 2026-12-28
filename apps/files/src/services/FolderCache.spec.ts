/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { emit } from '@nextcloud/event-bus'
import { File, FileType, Folder } from '@nextcloud/files'
import { IDBFactory, IDBKeyRange } from 'fake-indexeddb'
import { beforeEach, describe, expect, test, vi } from 'vitest'

const auth = vi.hoisted(() => ({ uid: 'test' as string | null }))
vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: () => (auth.uid ? { uid: auth.uid, displayName: auth.uid, isAdmin: false } : null),
}))

const router = vi.hoisted(() => ({ root: '' }))
vi.mock('@nextcloud/router', async (original) => ({
	...(await original()),
	getRootUrl: () => router.root,
}))

const search = vi.hoisted(() => ({ query: '' }))
vi.mock('../store/search.ts', () => ({
	useSearchStore: () => search,
}))

const source = 'http://example.com/remote.php/dav/files/test'
const folder = new Folder({ owner: 'test', source: `${source}/folder`, id: 1, root: '/files/test' })
const subfolder = new Folder({ owner: 'test', source: `${source}/folder/sub`, id: 2, root: '/files/test' })
const file = new File({ owner: 'test', source: `${source}/folder/a.txt`, id: 3, mime: 'text/plain', size: 12, root: '/files/test' })

/**
 * Import a fresh module so each test opens its own database connection
 */
async function loadCache() {
	vi.resetModules()
	return await import('./FolderCache.ts')
}

describe('Folder cache', () => {
	beforeEach(() => {
		auth.uid = 'test'
		router.root = ''
		search.query = ''
		vi.stubGlobal('indexedDB', new IDBFactory())
		vi.stubGlobal('IDBKeyRange', IDBKeyRange)
	})

	test('returns nothing for an unknown folder', async () => {
		const cache = await loadCache()
		expect(await cache.getCachedListing('files', '/folder')).toBeUndefined()
	})

	test('restores the folder and its contents as nodes', async () => {
		const cache = await loadCache()
		await cache.setCachedListing('files', '/folder', folder, [subfolder, file])

		const listing = await cache.getCachedListing('files', '/folder')
		expect(listing!.folder.type).toBe(FileType.Folder)
		expect(listing!.folder.source).toBe(folder.source)
		expect(listing!.folder.isDavResource).toBe(true)
		expect(listing!.contents).toHaveLength(2)
		expect(listing!.contents[0]!.type).toBe(FileType.Folder)
		expect(listing!.contents[1]!.type).toBe(FileType.File)
		expect(listing!.contents[1]!.path).toBe('/folder/a.txt')
		expect(listing!.contents[1]!.size).toBe(12)
	})

	test('replaces a previous listing of the same folder', async () => {
		const cache = await loadCache()
		await cache.setCachedListing('files', '/folder', folder, [subfolder, file])
		await cache.setCachedListing('files', '/folder', folder, [file])

		const listing = await cache.getCachedListing('files', '/folder')
		expect(listing!.contents.map((node) => node.source)).toEqual([file.source])
	})

	test('keeps listings of different views apart', async () => {
		const cache = await loadCache()
		await cache.setCachedListing('files', '/folder', folder, [file])

		expect(await cache.getCachedListing('personal', '/folder')).toBeUndefined()
	})

	test('does not cache views that are not plain folders', async () => {
		const cache = await loadCache()
		await cache.setCachedListing('search', '/', folder, [file])
		await cache.setCachedListing('favorites', '/', folder, [file])

		expect(await cache.getCachedListing('search', '/')).toBeUndefined()
		expect(await cache.getCachedListing('favorites', '/')).toBeUndefined()
	})

	test('does not cache folders above the size limit and forgets their listing', async () => {
		const cache = await loadCache()
		const contents = Array.from({ length: cache.MAX_CACHED_NODES + 1 }, (_, i) => new File({
			owner: 'test',
			source: `${source}/folder/${i}.txt`,
			id: 10 + i,
			mime: 'text/plain',
			root: '/files/test',
		}))
		await cache.setCachedListing('files', '/folder', folder, [file])
		await cache.setCachedListing('files', '/folder', folder, contents)

		expect(await cache.getCachedListing('files', '/folder')).toBeUndefined()
	})

	test('keeps the listings of subfolders when a folder grows above the size limit', async () => {
		const cache = await loadCache()
		const contents = Array.from({ length: cache.MAX_CACHED_NODES + 1 }, (_, i) => new File({
			owner: 'test',
			source: `${source}/folder/${i}.txt`,
			id: 10 + i,
			mime: 'text/plain',
			root: '/files/test',
		}))
		await cache.setCachedListing('files', '/folder/sub', subfolder, [])
		await cache.setCachedListing('files', '/folder', folder, contents)

		expect(await cache.getCachedListing('files', '/folder/sub')).toBeDefined()
	})

	test('evicts the oldest listings above the total number of nodes', async () => {
		const cache = await loadCache()
		let now = 0
		vi.spyOn(Date, 'now').mockImplementation(() => ++now)

		const contents = Array.from({ length: cache.MAX_CACHED_NODES }, (_, i) => new File({
			owner: 'test',
			source: `${source}/folder/${i}.txt`,
			id: 10 + i,
			mime: 'text/plain',
			root: '/files/test',
		}))
		const fitting = cache.MAX_TOTAL_CACHED_NODES / cache.MAX_CACHED_NODES
		for (let i = 0; i <= fitting; i++) {
			await cache.setCachedListing('files', `/folder-${i}`, folder, contents)
		}

		expect(await cache.getCachedListing('files', '/folder-0')).toBeUndefined()
		expect(await cache.getCachedListing('files', '/folder-1')).toBeDefined()
		expect(await cache.getCachedListing('files', `/folder-${fitting}`)).toBeDefined()
	})

	test('forgets a deleted listing', async () => {
		const cache = await loadCache()
		await cache.setCachedListing('files', '/folder', folder, [file])
		await cache.deleteCachedListing('files', '/folder')

		expect(await cache.getCachedListing('files', '/folder')).toBeUndefined()
	})

	test('evicts the oldest listings above the limit', async () => {
		const cache = await loadCache()
		let now = 0
		vi.spyOn(Date, 'now').mockImplementation(() => ++now)

		for (let i = 0; i <= cache.MAX_CACHED_LISTINGS; i++) {
			await cache.setCachedListing('files', `/folder-${i}`, folder, [])
		}

		expect(await cache.getCachedListing('files', '/folder-0')).toBeUndefined()
		expect(await cache.getCachedListing('files', '/folder-1')).toBeDefined()
		expect(await cache.getCachedListing('files', `/folder-${cache.MAX_CACHED_LISTINGS}`)).toBeDefined()
	})

	test('does not share listings between users', async () => {
		const cacheOfTest = await loadCache()
		await cacheOfTest.setCachedListing('files', '/folder', folder, [file])

		auth.uid = 'other'
		const cacheOfOther = await loadCache()
		expect(await cacheOfOther.getCachedListing('files', '/folder')).toBeUndefined()
	})

	test('stays disabled without a logged in user', async () => {
		auth.uid = null
		const cache = await loadCache()
		await cache.setCachedListing('files', '/folder', folder, [file])

		expect(await cache.getCachedListing('files', '/folder')).toBeUndefined()
	})

	test('does not share listings between instances on the same origin', async () => {
		router.root = '/nc1'
		const cacheOfNc1 = await loadCache()
		await cacheOfNc1.setCachedListing('files', '/folder', folder, [file])

		router.root = '/nc2'
		const cacheOfNc2 = await loadCache()
		expect(await cacheOfNc2.getCachedListing('files', '/folder')).toBeUndefined()
	})

	test('does not read or write listings while a search query is active', async () => {
		const cache = await loadCache()
		await cache.setCachedListing('files', '/folder', folder, [file])

		search.query = 'abc'
		expect(await cache.getCachedListing('files', '/folder')).toBeUndefined()
		await cache.setCachedListing('files', '/folder', folder, [subfolder])

		search.query = ''
		const listing = await cache.getCachedListing('files', '/folder')
		expect(listing!.contents.map((node) => node.source)).toEqual([file.source])
	})

	test('forgets the listings below a deleted listing, not its siblings', async () => {
		const cache = await loadCache()
		await cache.setCachedListing('files', '/folder', folder, [subfolder])
		await cache.setCachedListing('files', '/folder/sub', subfolder, [])
		await cache.setCachedListing('files', '/folder-2', folder, [])
		await cache.deleteCachedListing('files', '/folder')

		expect(await cache.getCachedListing('files', '/folder')).toBeUndefined()
		expect(await cache.getCachedListing('files', '/folder/sub')).toBeUndefined()
		expect(await cache.getCachedListing('files', '/folder-2')).toBeDefined()
	})

	test.each([
		['deleted', () => emit('files:node:deleted', folder)],
		['moved', () => emit('files:node:moved', {
			node: new Folder({ owner: 'test', source: `${source}/renamed`, id: 1, root: '/files/test' }),
			oldSource: folder.source,
		})],
	])('forgets the listings of a %s folder', async (_, event) => {
		const cache = await loadCache()
		await cache.setCachedListing('files', '/folder', folder, [subfolder])
		await cache.setCachedListing('files', '/folder/sub', subfolder, [])
		await cache.setCachedListing('personal', '/folder', folder, [])

		event()

		await expect.poll(() => cache.getCachedListing('files', '/folder')).toBeUndefined()
		await expect.poll(() => cache.getCachedListing('files', '/folder/sub')).toBeUndefined()
		await expect.poll(() => cache.getCachedListing('personal', '/folder')).toBeUndefined()
	})
})

describe('Folder cache helpers', () => {
	test('a cached listing can be shown without a file id, or with one it contains', async () => {
		const { canShowCachedListing } = await loadCache()
		const listing = { folder, contents: [subfolder, file] }

		expect(canShowCachedListing(listing, null)).toBe(true)
		expect(canShowCachedListing(listing, 1)).toBe(true)
		expect(canShowCachedListing(listing, 3)).toBe(true)
		expect(canShowCachedListing(listing, 42)).toBe(false)
	})

	test('finds the nodes that are only in the cached listing', async () => {
		const { getCachedOnlySources } = await loadCache()
		const renamed = new File({ owner: 'test', source: `${source}/folder/b.txt`, id: 3, mime: 'text/plain', root: '/files/test' })

		expect(getCachedOnlySources([subfolder.source, file.source], [subfolder, renamed])).toEqual([file.source])
		expect(getCachedOnlySources([file.source], [])).toEqual([file.source])
	})
})
