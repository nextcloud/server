/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFolder, INode } from '@nextcloud/files'
import type { ChildSummary } from '../services/Files.ts'

import { getCurrentUser } from '@nextcloud/auth'
import { showInfo } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import { listen } from '@nextcloud/notify_push'
import { dirname } from '@nextcloud/paths'
import { isPublicShare } from '@nextcloud/sharing/public'
import { onMounted, onUnmounted, watch } from 'vue'
import { getChildrenSummary } from '../services/Files.ts'
import { fetchNode } from '../services/WebdavClient.ts'
import { getNodesById } from '../services/WebDavSearch.ts'
import { useActiveStore } from '../store/active.ts'
import { useFilesStore } from '../store/files.ts'
import { useSearchStore } from '../store/search.ts'
import { logger } from '../utils/logger.ts'

/**
 * Views listing the plain folder contents of the user files
 */
const LIVE_VIEWS = ['files']

/**
 * Above this many changed children, compare a light listing of the folder instead
 */
export const MAX_CHANGED_NODES = 200

/**
 * Above this many pending ids, while the page is hidden, compare a light listing of the folder instead
 */
export const MAX_PENDING_IDS = 1000

/**
 * Shortest delay between two reconciles of the same folder. It doubles while reconciles that
 * follow each other closely find nothing, so a folder whose etag changes on every listing
 * (e.g. FTP storages) does not refresh in a loop
 */
export const RECONCILE_INTERVAL = 2_000
export const MAX_RECONCILE_INTERVAL = 30_000

/**
 * Wait before retrying after a failed refresh
 */
export const RETRY_DELAY = 10_000

type ListedFolder = IFolder & { _children?: string[] }

const pendingFileIds = new Set<number>()
let pendingReconcile = false
let flushing: Promise<void> | null = null
let retryTimeout: ReturnType<typeof setTimeout> | undefined
let blockedUntil = 0
let mountedLists = 0
let registered = false
/** Last reconcile per folder source: when it ended and how many in a row found nothing */
const reconciles = new Map<string, { at: number, idle: number }>()
/** File id of the parent of folders whose parent was never listed, by folder source */
const parentIds = new Map<string, number>()

/**
 * Keep the current folder of the files list up to date with changes
 * made elsewhere, from the file ids pushed by the notify_push app.
 *
 * Only the changed nodes are fetched, never the whole folder,
 * except when the push does not say which child changed.
 */
export function useLiveFolderRefresh() {
	const activeStore = useActiveStore()
	const searchStore = useSearchStore()
	// Changes pushed while a listing or a search was loading wait for it
	watch(() => [activeStore.activeFolder, searchStore.query], () => schedule())

	onMounted(() => {
		mountedLists++
		register()
	})
	onUnmounted(() => {
		mountedLists--
		if (mountedLists === 0) {
			pendingFileIds.clear()
			pendingReconcile = false
		}
	})
}

/**
 * Start listening to notify_push, once per page.
 * There is no way to stop listening, the handlers check whether a list is mounted.
 */
function register() {
	if (registered || isPublicShare() || !getCurrentUser()) {
		return
	}
	registered = true

	const available = listen('notify_file_id', (_, fileIds: number[]) => {
		fileIds.forEach((fileId) => pendingFileIds.add(fileId))
		if (pendingFileIds.size > MAX_PENDING_IDS) {
			pendingFileIds.clear()
			pendingReconcile = true
		}
		schedule()
	})
	if (!available) {
		logger.debug('notify_push is not available, the files list will not refresh by itself')
		return
	}

	// Pushed without file ids when share or group changes are in the same debounce window,
	// it can be about any folder: mount points of shares can be anywhere
	listen('notify_file', () => {
		pendingReconcile = true
		schedule()
	})

	document.addEventListener('visibilitychange', () => schedule())
}

/**
 * The folder shown by the files list, once its listing for the current route is loaded
 */
function getListedFolder(): ListedFolder | undefined {
	const activeStore = useActiveStore()
	const folder = activeStore.activeFolder as ListedFolder | undefined
	const dir = String(window.OCP.Files.Router.query?.dir ?? '/').replace(/(.)\/+$/, '$1')
	if (!folder?.fileid || folder.path !== dir || !LIVE_VIEWS.includes(activeStore.activeView?.id ?? '')) {
		return undefined
	}
	return folder
}

/**
 * Whether this folder is still the one shown: the user may have navigated, or the
 * files list fetched the folder again, while a request was running
 *
 * @param folder - The folder the refresh started with
 */
function isStillListed(folder: ListedFolder): boolean {
	return getListedFolder() === folder
}

/**
 * Wait before calling `schedule()` again
 *
 * @param wait - The delay in milliseconds
 */
function scheduleIn(wait: number) {
	clearTimeout(retryTimeout)
	retryTimeout = setTimeout(() => schedule(), wait)
}

/**
 * Apply the pending changes, one batch at a time and only while the page is visible
 */
function schedule() {
	if (document.visibilityState === 'hidden' || flushing || mountedLists === 0) {
		return
	}

	if (pendingFileIds.size === 0 && !pendingReconcile) {
		return
	}

	// A local search lists matches from the whole subtree, not the children
	const folder = getListedFolder()
	if (!folder || useSearchStore().query.length >= 3) {
		return
	}

	const wait = Math.max(blockedUntil - Date.now(), pendingReconcile || pendingFileIds.has(folder.fileid!) ? getReconcileDelay(folder) : 0)
	if (wait > 0) {
		scheduleIn(wait)
		return
	}

	const fileIds = new Set(pendingFileIds)
	const reconcile = pendingReconcile
	pendingFileIds.clear()
	pendingReconcile = false

	flushing = flush(folder, fileIds, reconcile)
		.catch((error) => {
			logger.error('Could not refresh the files list', { error })
			// Keep the changes for the next try
			fileIds.forEach((fileId) => pendingFileIds.add(fileId))
			pendingReconcile ||= reconcile
			blockedUntil = Date.now() + RETRY_DELAY
		})
		.finally(() => {
			flushing = null
			schedule()
		})
}

/**
 * Apply the pending changes to the current folder
 *
 * @param folder - The current folder
 * @param fileIds - The pushed file ids
 * @param pushedWithoutIds - Whether a change was pushed without file ids
 */
async function flush(folder: ListedFolder, fileIds: Set<number>, pushedWithoutIds: boolean) {
	// Encrypted folders are decrypted by the end-to-end encryption app on PROPFIND only
	if (folder.attributes['is-encrypted']) {
		return
	}

	const children = useFilesStore().getNodes(folder._children ?? [])
	// A change of the folder itself can be a new, moved or trashed child, notify_push does not
	// say which (no id for trashed files before nextcloud/notify_push#776), and pushes get merged
	const reconcile = pushedWithoutIds || fileIds.has(folder.fileid!)

	// The parent of a changed node is always pushed along with it: when the parent
	// of the current folder changed, the current folder itself may be gone
	let folderNode: INode | undefined
	const parentId = await getParentId(folder)
	if (!isStillListed(folder)) {
		return
	}
	if (parentId === null || (parentId !== undefined && fileIds.has(parentId))) {
		const atPath = await checkFolderStillExists(folder)
		if (!atPath) {
			return
		}
		folderNode = atPath
	}

	if (reconcile) {
		await reconcileFolder(folder, children, fileIds, folderNode)
		return
	}

	// Ancestors of a changed node are pushed along with it, only children of the current folder matter
	const childIds = new Set(children.map((child) => child.fileid))
	const changedIds = [...fileIds].filter((fileId) => childIds.has(fileId))
	if (changedIds.length > MAX_CHANGED_NODES) {
		await reconcileFolder(folder, children, new Set(), folderNode)
	} else if (changedIds.length > 0) {
		await refreshNodes(folder, children, changedIds, folderNode)
	}
}

/**
 * The file id of the parent of a folder, fetched once when the parent was never listed
 *
 * @param folder - The current folder
 * @return The id, undefined for the root folder, null when the parent is gone
 */
async function getParentId(folder: ListedFolder): Promise<number | undefined | null> {
	if (folder.path === '/') {
		return undefined
	}
	const parentPath = dirname(folder.path)
	const listed = useFilesStore().getDirectoryByPath('files', parentPath)?.fileid
	if (listed !== undefined) {
		return listed
	}
	if (!parentIds.has(folder.source)) {
		const parent = await fetchNode(parentPath).catch((error) => {
			if (isNotFound(error)) {
				return undefined
			}
			throw error
		})
		if (parent?.fileid === undefined) {
			return null
		}
		parentIds.set(folder.source, parent.fileid)
	}
	return parentIds.get(folder.source)
}

/**
 * How long to wait before this folder can be reconciled again
 *
 * @param folder - The current folder
 */
function getReconcileDelay(folder: IFolder): number {
	const last = reconciles.get(folder.source)
	if (!last) {
		return 0
	}
	const interval = Math.min(RECONCILE_INTERVAL * 2 ** last.idle, MAX_RECONCILE_INTERVAL)
	return Math.max(0, last.at + interval - Date.now())
}

/**
 * Fetch the current folder and the given nodes, and apply them to the files list
 *
 * @param folder - The current folder
 * @param children - The current children
 * @param fileIds - The ids of the changed nodes
 * @param fetchedFolder - The current folder when it was just fetched
 * @return Whether anything changed
 */
async function refreshNodes(folder: ListedFolder, children: INode[], fileIds: number[], fetchedFolder?: INode): Promise<boolean> {
	// SEARCH only returns the nodes below its scope, the folder itself comes from a PROPFIND
	const [folderNode, nodes] = await Promise.all([
		fetchedFolder ?? fetchNode(folder.path).catch((error) => {
			// Gone from its path, checked below
			if (isNotFound(error)) {
				return undefined
			}
			throw error
		}),
		getNodesById(fileIds, { dir: folder.path }).catch((error) => {
			if (isNotFound(error)) {
				return []
			}
			throw error
		}),
	])
	if (!isStillListed(folder)) {
		return false
	}
	if (folderNode?.fileid !== folder.fileid) {
		await checkFolderStillExists(folder)
		return true
	}

	logger.debug('Refreshing changed nodes in the current folder', { folder, fileIds, nodes })
	replaceCurrentFolder(folderNode as IFolder, folder._children ?? [])

	const childrenBySource = new Map(children.map((child) => [child.source, child]))
	const childrenById = new Map<number | undefined, INode[]>()
	for (const child of children) {
		childrenById.set(child.fileid, [...(childrenById.get(child.fileid) ?? []), child])
	}
	const sources = new Set(nodes.map((node) => node.source))
	const requested = new Set(fileIds)
	const found = new Set<string>()
	const deleted: INode[] = []
	const events: (() => void)[] = []
	let changed = false
	for (const node of nodes) {
		found.add(node.source)
		const known = childrenBySource.get(node.source)
		const moved = childrenById.get(node.fileid)?.find((child) => !sources.has(child.source))
		if (known) {
			changed ||= known.attributes.etag !== node.attributes.etag
			events.push(() => emit('files:node:updated', node))
		} else if (moved) {
			// Renamed, or moved into a subfolder
			changed = true
			found.add(moved.source)
			events.push(() => emit('files:node:moved', { node, oldSource: moved.source }))
		} else if (dirname(node.source) === folder.source) {
			changed = true
			events.push(() => emit('files:node:created', node))
		}
	}
	// Requested children that were not found are not within this folder anymore
	deleted.push(...children.filter((child) => requested.has(child.fileid!) && !found.has(child.source)))

	// Deletions first: an update refetches every stored node with the same file id, including the deleted ones
	deleted.forEach((node) => emit('files:node:deleted', node))
	events.forEach((send) => send())
	return changed || deleted.length > 0
}

/**
 * Replace the current folder with its fresh node, like the files list does after a listing.
 * Without event: the files list refetches the whole folder when the current folder is updated.
 *
 * @param folder - The fresh node of the current folder
 * @param children - The sources of its children
 */
function replaceCurrentFolder(folder: ListedFolder, children: string[]) {
	const filesStore = useFilesStore()
	folder._children = children
	if (folder.path === '/') {
		filesStore.setRoot({ service: 'files', root: folder })
	} else {
		filesStore.updateNodes([folder])
	}
	useActiveStore().activeFolder = folder
}

/**
 * Check that the current folder is still at its path.
 * If it moved, follow it. If it was deleted, go to its closest remaining ancestor.
 *
 * @param folder - The current folder
 * @return The current folder when it is still at its path
 */
async function checkFolderStillExists(folder: ListedFolder): Promise<INode | undefined> {
	const atPath = await fetchNode(folder.path).catch((error) => {
		if (isNotFound(error)) {
			return undefined
		}
		throw error
	})
	if (atPath?.fileid === folder.fileid) {
		return atPath
	}

	// Only searched when the folder left its path: the search covers the whole home folder
	const nodes = await getNodesById([folder.fileid!])
	if (!isStillListed(folder)) {
		return undefined
	}

	if (nodes[0]) {
		logger.debug('The current folder was moved', { folder, movedTo: nodes[0] })
		emit('files:node:moved', { node: nodes[0], oldSource: folder.source })
		goToFolder(nodes[0])
		return undefined
	}

	logger.debug('The current folder was deleted', { folder })
	emit('files:node:deleted', folder)
	showInfo(t('files', '"{name}" was deleted', { name: folder.displayname }))
	// A new folder with the same name is opened instead
	const remaining = atPath ?? await findClosestAncestor(folder.path)
	if (isStillListed(folder)) {
		goToFolder(remaining)
	}
	return undefined
}

/**
 * Find the closest ancestor of a path that still exists, the root folder if none
 *
 * @param path - The path
 */
async function findClosestAncestor(path: string): Promise<INode | undefined> {
	for (let parent = dirname(path); parent !== '/'; parent = dirname(parent)) {
		try {
			return await fetchNode(parent)
		} catch (error) {
			if (!isNotFound(error)) {
				throw error
			}
		}
	}
	return undefined
}

/**
 * @param error - A request error
 */
function isNotFound(error: unknown): boolean {
	return (error as { status?: number })?.status === 404
}

/**
 * Open a folder in the files list, the root folder if none
 *
 * @param folder - The folder to open
 */
function goToFolder(folder?: INode) {
	const params = { ...window.OCP.Files.Router.params }
	delete params.fileid
	window.OCP.Files.Router.goToRoute(
		null,
		folder?.fileid ? { ...params, fileid: String(folder.fileid) } : params,
		{ ...window.OCP.Files.Router.query, dir: folder?.path ?? '/' },
	)
}

/**
 * Compare the current children with a light listing of the folder,
 * then fetch the new, changed and renamed nodes only
 *
 * @param folder - The current folder
 * @param children - The current children
 * @param pushedIds - The pushed ids
 * @param fetchedFolder - The current folder when it was just fetched
 */
async function reconcileFolder(folder: ListedFolder, children: INode[], pushedIds: Set<number>, fetchedFolder?: INode) {
	const startedAt = Date.now()
	const last = reconciles.get(folder.source)
	reconciles.set(folder.source, { at: startedAt, idle: last?.idle ?? 0 })

	let listing: ChildSummary[]
	try {
		listing = await getChildrenSummary(folder.path)
	} catch (error) {
		if (isNotFound(error)) {
			await checkFolderStillExists(folder)
			return
		}
		throw error
	}
	if (!isStillListed(folder)) {
		return
	}

	const knownEtags = new Map(children.map((child) => [child.fileid, child.attributes.etag]))
	const knownNames = new Set(children.map((child) => `${child.fileid}/${child.basename}`))
	const listedIds = new Set(listing.map(({ fileid }) => fileid))
	// A renamed child keeps its etag, it is found by its name
	const changedIds = [...new Set(listing
		.filter(({ fileid, etag, basename }) => knownEtags.get(fileid) !== etag || !knownNames.has(`${fileid}/${basename}`) || pushedIds.has(fileid))
		.map(({ fileid }) => fileid))]
	const deleted = children.filter((node) => !listedIds.has(node.fileid!))

	logger.debug('Reconciled the current folder', { folder, changedIds, deleted })
	deleted.forEach((node) => emit('files:node:deleted', node))
	const changed = await refreshNodes(folder, children.filter((node) => listedIds.has(node.fileid!)), changedIds, fetchedFolder)

	// Only reconciles following the previous one closely count as a loop
	const closeToLast = last !== undefined && startedAt - last.at < MAX_RECONCILE_INTERVAL + RECONCILE_INTERVAL
	const idle = changed || deleted.length > 0 || !closeToLast ? 0 : (last?.idle ?? 0) + 1
	reconciles.set(folder.source, { at: Date.now(), idle })
}
