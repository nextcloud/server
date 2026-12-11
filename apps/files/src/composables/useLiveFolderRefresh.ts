/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFolder, INode } from '@nextcloud/files'

import { getCurrentUser } from '@nextcloud/auth'
import { showInfo } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import { listen } from '@nextcloud/notify_push'
import { dirname } from '@nextcloud/paths'
import { isPublicShare } from '@nextcloud/sharing/public'
import { onMounted, onUnmounted, watch } from 'vue'
import { getChildrenEtags } from '../services/Files.ts'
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
 * Shortest delay between two reconciles of the same folder, doubled each time one finds nothing,
 * so a folder whose etag changes on every listing (e.g. FTP storages) does not refresh in a loop
 */
export const RECONCILE_INTERVAL = 2_000
export const MAX_RECONCILE_INTERVAL = 5 * 60_000

const pendingFileIds = new Set<number>()
let pendingReconcile = false
let flushing: Promise<void> | null = null
let retryTimeout: ReturnType<typeof setTimeout> | undefined
let mountedLists = 0
let registered = false
/** Last reconcile per folder source, and how many in a row found nothing */
const reconciles = new Map<string, { at: number, idle: number }>()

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
function getListedFolder(): (IFolder & { _children?: string[] }) | undefined {
	const activeStore = useActiveStore()
	const folder = activeStore.activeFolder as (IFolder & { _children?: string[] }) | undefined
	const dir = String(window.OCP.Files.Router.query?.dir ?? '/').replace(/(.)\/+$/, '$1')
	if (!folder?.fileid || folder.path !== dir || !LIVE_VIEWS.includes(activeStore.activeView?.id ?? '')) {
		return undefined
	}
	return folder
}

/**
 * Whether this folder is still the one shown, the user may have navigated while a request was running
 *
 * @param folder - The folder the refresh started with
 */
function isStillListed(folder: IFolder): boolean {
	return getListedFolder()?.fileid === folder.fileid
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

	if (pendingReconcile || pendingFileIds.has(folder.fileid!)) {
		const wait = getReconcileDelay(folder)
		if (wait > 0) {
			clearTimeout(retryTimeout)
			retryTimeout = setTimeout(() => schedule(), wait)
			return
		}
	}

	flushing = flush()
		.catch((error) => logger.error('Could not refresh the files list', { error }))
		.finally(() => {
			flushing = null
			schedule()
		})
}

/**
 * Apply the pending changes to the current folder
 */
async function flush() {
	const folder = getListedFolder()!
	const filesStore = useFilesStore()
	const children = filesStore.getNodes(folder._children ?? [])
	const folderChanged = pendingFileIds.has(folder.fileid!)

	// Encrypted folders are decrypted by the end-to-end encryption app on PROPFIND only
	if (folder.attributes['is-encrypted']) {
		pendingFileIds.clear()
		pendingReconcile = false
		return
	}

	const fileIds = new Set(pendingFileIds)
	const reconcile = folderChanged || pendingReconcile
	pendingFileIds.clear()
	pendingReconcile = false

	// The parent of a changed node is always pushed along with it: when the parent
	// of the current folder changed, the current folder itself may be gone
	const parentId = folder.path === '/' ? undefined : filesStore.getDirectoryByPath('files', dirname(folder.path))?.fileid
	if (parentId !== undefined && fileIds.has(parentId) && !await checkFolderStillExists(folder)) {
		return
	}

	// A change of the folder itself can be a new, moved or trashed child, notify_push does not
	// say which (no id for trashed files before nextcloud/notify_push#776), and pushes get merged
	if (reconcile) {
		await reconcileFolder(folder, children, fileIds)
		return
	}

	// Ancestors of a changed node are pushed along with it, only children of the current folder matter
	const childIds = new Set(children.map((child) => child.fileid))
	const changedIds = [...fileIds].filter((fileId) => childIds.has(fileId))
	if (changedIds.length > MAX_CHANGED_NODES) {
		await reconcileFolder(folder, children, new Set())
	} else if (changedIds.length > 0) {
		await refreshNodes(folder, children, changedIds)
	}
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
 * @return Whether anything changed
 */
async function refreshNodes(folder: IFolder & { _children?: string[] }, children: INode[], fileIds: number[]): Promise<boolean> {
	// SEARCH only returns the nodes below its scope, the folder itself comes from a PROPFIND
	const [folderNode, nodes] = await Promise.all([
		fetchNode(folder.path).catch((error) => {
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
	for (const node of nodes) {
		found.add(node.source)
		const moved = childrenById.get(node.fileid)?.find((child) => !sources.has(child.source))
		if (childrenBySource.has(node.source)) {
			events.push(() => emit('files:node:updated', node))
		} else if (moved) {
			// Renamed, or moved into a subfolder
			found.add(moved.source)
			events.push(() => emit('files:node:moved', { node, oldSource: moved.source }))
		} else if (dirname(node.source) === folder.source) {
			events.push(() => emit('files:node:created', node))
		}
	}
	// Requested children that were not found are not within this folder anymore
	deleted.push(...children.filter((child) => requested.has(child.fileid!) && !found.has(child.source)))

	// Deletions first: an update refetches every stored node with the same file id, including the deleted ones
	deleted.forEach((node) => emit('files:node:deleted', node))
	events.forEach((send) => send())
	return deleted.length > 0 || events.length > 0
}

/**
 * Replace the current folder with its fresh node, like the files list does after a listing.
 * Without event: the files list refetches the whole folder when the current folder is updated.
 *
 * @param folder - The fresh node of the current folder
 * @param children - The sources of its children
 */
function replaceCurrentFolder(folder: IFolder & { _children?: string[] }, children: string[]) {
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
 * @return Whether the folder is still at its path
 */
async function checkFolderStillExists(folder: IFolder): Promise<boolean> {
	const atPath = await fetchNode(folder.path).catch((error) => {
		if (isNotFound(error)) {
			return undefined
		}
		throw error
	})
	if (atPath?.fileid === folder.fileid) {
		return true
	}

	// Only searched when the folder left its path: the search covers the whole home folder
	const nodes = await getNodesById([folder.fileid!])
	if (!isStillListed(folder)) {
		return false
	}

	if (nodes[0]) {
		logger.debug('The current folder was moved', { folder, movedTo: nodes[0] })
		emit('files:node:moved', { node: nodes[0], oldSource: folder.source })
		goToFolder(nodes[0])
		return false
	}

	logger.debug('The current folder was deleted', { folder })
	emit('files:node:deleted', folder)
	showInfo(t('files', '"{name}" was deleted', { name: folder.displayname }))
	// A new folder with the same name is opened instead
	const remaining = atPath ?? await findClosestAncestor(folder.path)
	if (isStillListed(folder)) {
		goToFolder(remaining)
	}
	return false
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
 * then fetch the new and changed nodes only
 *
 * @param folder - The current folder
 * @param children - The current children
 * @param pushedIds - The pushed ids, a renamed child keeps its etag
 */
async function reconcileFolder(folder: IFolder, children: INode[], pushedIds: Set<number>) {
	const last = reconciles.get(folder.source)
	reconciles.set(folder.source, { at: Date.now(), idle: last?.idle ?? 0 })

	let etags: Map<number, string>
	try {
		etags = await getChildrenEtags(folder.path)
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
	const changedIds = [...etags]
		.filter(([fileId, etag]) => knownEtags.get(fileId) !== etag || pushedIds.has(fileId))
		.map(([fileId]) => fileId)
	const deleted = children.filter((node) => !etags.has(node.fileid!))

	logger.debug('Reconciled the current folder', { folder, changedIds, deleted })
	deleted.forEach((node) => emit('files:node:deleted', node))
	const changed = await refreshNodes(folder, children.filter((node) => etags.has(node.fileid!)), changedIds)
	reconciles.set(folder.source, { at: Date.now(), idle: changed || deleted.length > 0 ? 0 : (last?.idle ?? 0) + 1 })
}
