/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFolder, INode } from '@nextcloud/files'

import { getCurrentUser } from '@nextcloud/auth'
import { subscribe } from '@nextcloud/event-bus'
import { File, FileType, Folder } from '@nextcloud/files'
import { getRootUrl } from '@nextcloud/router'
import { pinia } from '../store/index.ts'
import { useSearchStore } from '../store/search.ts'
import { logger } from '../utils/logger.ts'

const DB_VERSION = 1
const STORE_LISTINGS = 'listings'
const INDEX_CACHED_AT = 'cachedAt'

export const MAX_CACHED_LISTINGS = 200
export const MAX_CACHED_NODES = 2000
// Nodes kept across all listings, the oldest listings go first above it
export const MAX_TOTAL_CACHED_NODES = 20000

// Views that list the contents of a folder. Recent, favorites and the
// sharing views list nodes another way.
const CACHED_VIEWS = new Set(['files', 'personal'])

interface CachedListing {
	folder: string
	contents: string[]
	cachedAt: number
}

export interface FolderListing {
	folder: IFolder
	contents: INode[]
}

let dbPromise: Promise<IDBDatabase> | undefined

/**
 * Open the cache database of the current user on first use.
 * One database per user and instance, so a session expiring without a logout
 * never exposes a listing to the next user of the browser, and two instances
 * on the same origin (e.g. `/nc1` and `/nc2`) stay apart.
 */
function openDb(): Promise<IDBDatabase> {
	dbPromise ??= new Promise((resolve, reject) => {
		const uid = getCurrentUser()?.uid
		if (!uid || typeof indexedDB === 'undefined') {
			reject(new Error('Folder cache is not available'))
			return
		}

		const request = indexedDB.open(`nextcloud_files_folders_${uid}_${getRootUrl()}`, DB_VERSION)
		request.onupgradeneeded = () => {
			const store = request.result.createObjectStore(STORE_LISTINGS)
			store.createIndex(INDEX_CACHED_AT, 'cachedAt')
		}
		request.onsuccess = () => resolve(request.result)
		request.onerror = () => reject(request.error)
	})
	return dbPromise
}

/**
 * @param request - The request to wait for
 */
function promisify<T>(request: IDBRequest<T>): Promise<T> {
	return new Promise((resolve, reject) => {
		request.onsuccess = () => resolve(request.result)
		request.onerror = () => reject(request.error)
	})
}

/**
 * @param service - The files view id
 * @param path - The folder path within the view
 */
function listingKey(service: string, path: string): string {
	return `${service}:${path}`
}

/**
 * Whether listings of this view can be read from or written to the cache.
 * With a search query of 3+ characters, the files views return the search
 * results of the folder instead of its contents.
 *
 * @param service - The files view id
 */
function isCacheable(service: string): boolean {
	return CACHED_VIEWS.has(service) && useSearchStore(pinia).query.length < 3
}

/**
 * @param json - A node serialized with `toJSON()`
 */
function deserializeNode(json: string): INode {
	const args = JSON.parse(json) as ConstructorParameters<typeof File>
	return args[0].mime === 'httpd/unix-directory'
		? new Folder(...args)
		: new File(...args)
}

/**
 * Get the last known listing of a folder.
 *
 * @param service - The files view id
 * @param path - The folder path within the view
 * @return The cached listing, or undefined if none or unreadable
 */
export async function getCachedListing(service: string, path: string): Promise<FolderListing | undefined> {
	if (!isCacheable(service)) {
		return undefined
	}

	try {
		const db = await openDb()
		const store = db.transaction(STORE_LISTINGS, 'readonly').objectStore(STORE_LISTINGS)
		const listing = await promisify<CachedListing | undefined>(store.get(listingKey(service, path)))
		if (!listing) {
			return undefined
		}
		return {
			folder: deserializeNode(listing.folder) as IFolder,
			contents: listing.contents.map(deserializeNode),
		}
	} catch (error) {
		logger.debug('Could not read folder listing from cache', { error, service, path })
		return undefined
	}
}

/**
 * Store the listing of a folder, evicting the oldest listings above the limit.
 * Folders with more than `MAX_CACHED_NODES` entries are not cached.
 *
 * @param service - The files view id
 * @param path - The folder path within the view
 * @param folder - The folder
 * @param contents - The folder contents
 */
export async function setCachedListing(service: string, path: string, folder: IFolder, contents: INode[]): Promise<void> {
	if (!isCacheable(service)) {
		return
	}
	if (contents.length > MAX_CACHED_NODES) {
		return deleteListing(service, path)
	}

	try {
		const db = await openDb()
		const transaction = db.transaction(STORE_LISTINGS, 'readwrite')
		const store = transaction.objectStore(STORE_LISTINGS)
		const listing: CachedListing = {
			folder: folder.toJSON(),
			contents: contents.map((node) => node.toJSON()),
			cachedAt: Date.now(),
		}
		store.put(listing, listingKey(service, path))

		// Keep the newest listings within both limits, this one included
		let listings = 0
		let nodes = 0
		const cursors = store.index(INDEX_CACHED_AT).openCursor(null, 'prev')
		cursors.onsuccess = () => {
			const cursor = cursors.result
			if (!cursor) {
				return
			}
			listings++
			nodes += (cursor.value as CachedListing).contents.length
			if (listings > MAX_CACHED_LISTINGS || nodes > MAX_TOTAL_CACHED_NODES) {
				cursor.delete()
			}
			cursor.continue()
		}

		await new Promise<void>((resolve, reject) => {
			transaction.oncomplete = () => resolve()
			transaction.onerror = () => reject(transaction.error)
			transaction.onabort = () => reject(transaction.error)
		})
	} catch (error) {
		logger.debug('Could not write folder listing to cache', { error, service, path })
	}
}

/**
 * Forget the listing of a folder only
 *
 * @param service - The files view id
 * @param path - The folder path within the view
 */
async function deleteListing(service: string, path: string): Promise<void> {
	try {
		const db = await openDb()
		const store = db.transaction(STORE_LISTINGS, 'readwrite').objectStore(STORE_LISTINGS)
		await promisify(store.delete(listingKey(service, path)))
	} catch (error) {
		logger.debug('Could not delete folder listing from cache', { error, service, path })
	}
}

/**
 * Forget the listing of a folder that is gone, and of all the folders below it.
 *
 * @param service - The files view id
 * @param path - The folder path within the view
 */
export async function deleteCachedListing(service: string, path: string): Promise<void> {
	try {
		const db = await openDb()
		const store = db.transaction(STORE_LISTINGS, 'readwrite').objectStore(STORE_LISTINGS)
		const below = listingKey(service, path === '/' ? '/' : `${path}/`)
		await Promise.all([
			promisify(store.delete(listingKey(service, path))),
			promisify(store.delete(IDBKeyRange.bound(below, `${below}\uffff`))),
		])
	} catch (error) {
		logger.debug('Could not delete folder listing from cache', { error, service, path })
	}
}

/**
 * Whether a cached listing can be shown while the server answers.
 * With a `fileid` in the route (e.g. a link to a new upload with `openfile`),
 * the open and scroll queries only run once, so they need the file in the listing.
 *
 * @param listing - The cached listing
 * @param fileId - The file id of the route
 */
export function canShowCachedListing(listing: FolderListing, fileId: number | null): boolean {
	return fileId === null
		|| listing.folder.fileid === fileId
		|| listing.contents.some((node) => node.fileid === fileId)
}

/**
 * The nodes of a cached listing that are not in the fresh one anymore
 *
 * @param cachedSources - The sources of the cached listing
 * @param contents - The fresh contents of the folder
 */
export function getCachedOnlySources(cachedSources: string[], contents: INode[]): string[] {
	const fresh = new Set(contents.map((node) => node.source))
	return cachedSources.filter((source) => !fresh.has(source))
}

/**
 * Forget the cached listings of a folder that was deleted or moved away
 *
 * @param path - The path of the folder
 */
function forgetFolder(path: string): void {
	for (const service of CACHED_VIEWS) {
		deleteCachedListing(service, path)
	}
}

subscribe('files:node:deleted', (node) => {
	if (node.type === FileType.Folder) {
		forgetFolder(node.path)
	}
})

subscribe('files:node:moved', ({ node, oldSource }) => {
	if (node.type === FileType.Folder) {
		// Same root as the node, so the path is relative to the same folder
		forgetFolder(new Folder({ source: oldSource, root: node.root, owner: node.owner }).path)
	}
})
