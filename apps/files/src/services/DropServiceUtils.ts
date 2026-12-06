/*!
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFolder, INode } from '@nextcloud/files'
import type { FileStat, ResponseDataDetailed } from 'webdav'

import { showInfo, showWarning } from '@nextcloud/dialogs'
import { openConflictPicker } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { getUniqueName } from '@nextcloud/files'
import { defaultRemoteURL, defaultRootPath, getClient, getDefaultPropfind, resultToNode } from '@nextcloud/files/dav'
import { t } from '@nextcloud/l10n'
import { join } from '@nextcloud/paths'
import { getFilenameValidity } from '../utils/filenameValidity.ts'
import { logger } from '../utils/logger.ts'
import { newNodeName } from '../utils/newNodeDialog.ts'

/**
 * This represents a Directory in the file tree
 * We extend the File class to better handling uploading
 * and stay as close as possible as the Filesystem API.
 * This also allow us to hijack the size or lastModified
 * properties to compute them dynamically.
 */
export class Directory extends File {
	_contents: (Directory | File)[]

	constructor(name, contents: (Directory | File)[] = []) {
		super([], name, { type: 'httpd/unix-directory' })
		this._contents = contents
	}

	set contents(contents: (Directory | File)[]) {
		this._contents = contents
	}

	get contents(): (Directory | File)[] {
		return this._contents
	}

	get size() {
		return this._computeDirectorySize(this)
	}

	get lastModified() {
		if (this._contents.length === 0) {
			return Date.now()
		}
		return this._computeDirectoryMtime(this)
	}

	/**
	 * Get the last modification time of a file tree
	 * This is not perfect, but will get us a pretty good approximation
	 *
	 * @param directory the directory to traverse
	 */
	_computeDirectoryMtime(directory: Directory): number {
		return directory.contents.reduce((acc, file) => {
			return file.lastModified > acc
				// If the file is a directory, the lastModified will
				// also return the results of its _computeDirectoryMtime method
				// Fancy recursion, huh?
				? file.lastModified
				: acc
		}, 0)
	}

	/**
	 * Get the size of a file tree
	 *
	 * @param directory the directory to traverse
	 */
	_computeDirectorySize(directory: Directory): number {
		return directory.contents.reduce((acc: number, entry: Directory | File) => {
			// If the file is a directory, the size will
			// also return the results of its _computeDirectorySize method
			// Fancy recursion, huh?
			return acc + entry.size
		}, 0)
	}
}

export interface UnreadableUploadEntry {
	path: string
	kind: 'file' | 'directory'
	error: string
}

export type RootDirectory = Directory & {
	name: 'root'
	unreadableEntries?: UnreadableUploadEntry[]
}

/**
 * @param entries Browser read errors relative to the original upload target
 * @param source Old directory path
 * @param target New directory path, or null when the directory was skipped
 */
export function moveUnreadableEntries(entries: UnreadableUploadEntry[], source: string, target: string | null) {
	return entries.flatMap((entry) => {
		if (entry.path !== source && !entry.path.startsWith(source + '/')) {
			return [entry]
		}
		return target === null ? [] : [{ ...entry, path: target + entry.path.slice(source.length) }]
	})
}

/**
 * Ask the user to rename every invalid file or folder of a dropped file tree.
 * Entries are replaced instead of renamed, as `File.name` is read only.
 *
 * @param directory Directory to validate
 * @param path Path of the directory relative to the upload destination
 * @param onRename Receives the previous and new paths of renamed directories
 * @return false if the user aborted the rename
 */
export async function renameInvalidDroppedEntries(directory: Directory, path = '', onRename?: (source: string, target: string) => void): Promise<boolean> {
	for (const [index, entry] of directory.contents.entries()) {
		const isFolder = entry instanceof Directory
		let node = entry

		if (getFilenameValidity(node.name, false, isFolder) !== '') {
			const otherNames = directory.contents.filter((other) => other !== node).map((other) => other.name)
			const name = await newNodeName(node.name, otherNames, {
				name: t('files', 'Invalid name for "{path}"', { path: join(path, node.name) }, { escape: false }),
				label: isFolder ? t('files', 'Folder name') : t('files', 'Filename'),
				submitLabel: t('files', 'Rename'),
				isFolder,
			})

			if (name === null) {
				logger.debug('Upload cancelled while renaming an invalid entry', { path, name: node.name })
				return false
			}

			// Keep the name unique within the dropped folder
			const uniqueName = getUniqueName(name.trim(), otherNames)
			node = isFolder
				? new Directory(uniqueName, (node as Directory).contents)
				: new File([node], uniqueName, { type: node.type, lastModified: node.lastModified })
			if (isFolder) {
				onRename?.(join(path, entry.name), join(path, uniqueName))
			}
			directory.contents.splice(index, 1, node)
		}

		if (node instanceof Directory && !await renameInvalidDroppedEntries(node, join(path, node.name), onRename)) {
			return false
		}
	}

	return true
}

/**
 * Traverse a file tree using the Filesystem API
 *
 * @param entry the entry to traverse
 * @param onUnreadable receives failures while reading descendants of the entry
 * @param parent relative path of the parent directory
 * @param signal Stops reading entries when the upload is cancelled
 */
export async function traverseTree(
	entry: FileSystemEntry,
	onUnreadable?: (failure: UnreadableUploadEntry) => void,
	parent = '',
	signal?: AbortSignal,
): Promise<Directory | File> {
	// Handle file
	if (entry.isFile) {
		return readBrowserEntry<File>(signal, (resolve, reject) => {
			(entry as FileSystemFileEntry).file(resolve, reject)
		})
	}

	// Handle directory
	logger.debug('Handling recursive file tree', { entry: entry.name })
	const directory = entry as FileSystemDirectoryEntry
	const path = join(parent, directory.name)
	const entries = await readDirectory(directory, signal, onUnreadable && ((error) => {
		onUnreadable({ path, kind: 'directory', error: String(error) })
	}))
	const contents = await Promise.all(entries.map((child) => traverseTree(child, onUnreadable, path, signal).catch((error) => {
		if (signal?.aborted || !onUnreadable) {
			throw error
		}
		onUnreadable({
			path: join(path, child.name),
			kind: child.isFile ? 'file' : 'directory',
			error: String(error),
		})
		return null
	})))
	return new Directory(directory.name, contents.filter((item) => item !== null))
}

/**
 * Read a directory using Filesystem API
 *
 * @param directory the directory to read
 * @param signal Cancels the read
 * @param onUnreadable receives errors after retaining the entries already read
 */
async function readDirectory(directory: FileSystemDirectoryEntry, signal?: AbortSignal, onUnreadable?: (error: unknown) => void): Promise<FileSystemEntry[]> {
	const dirReader = directory.createReader()
	const entries: FileSystemEntry[] = []
	while (true) {
		try {
			const page = await readBrowserEntry<FileSystemEntry[]>(signal, (resolve, reject) => dirReader.readEntries(resolve, reject))
			if (page.length === 0) {
				return entries
			}
			entries.push(...page)
		} catch (error) {
			if (!onUnreadable || signal?.aborted) {
				throw error
			}
			onUnreadable(error)
			return entries
		}
	}
}

/**
 * The browser file-system reader uses callbacks and has no native abort option.
 *
 * @param signal Cancels waiting for the browser
 * @param read Starts the browser read
 */
async function readBrowserEntry<T>(signal: AbortSignal | undefined, read: (resolve: (value: T) => void, reject: (error: unknown) => void) => void): Promise<T> {
	signal?.throwIfAborted()
	const { promise, resolve, reject } = Promise.withResolvers<T>()
	const cancel = () => reject(signal?.reason)
	signal?.addEventListener('abort', cancel, { once: true })
	try {
		read(resolve, reject)
		return await promise
	} finally {
		signal?.removeEventListener('abort', cancel)
	}
}

/**
 * @param path - The path relative to the destination root
 * @param destination - The destination folder. When provided, directories are created relative
 *   to its source URL instead of the default user root. This is needed for uploads into
 *   non-default locations like team folders.
 * @param signal Cancels the directory requests
 */
export async function createDirectoryIfNotExists(path: string, destination?: IFolder, signal?: AbortSignal) {
	const davUrl = destination?.source ?? join(defaultRemoteURL, defaultRootPath)
	const davRoot = destination?.root ?? defaultRootPath
	const davClient = getClient(davUrl)
	const statOptions = { signal, details: true, data: getDefaultPropfind() }
	const requireDirectory = async () => {
		const stat = await davClient.stat(path, statOptions) as ResponseDataDetailed<FileStat>
		if (stat.data.type !== 'directory') {
			throw new Error('The destination is a file')
		}
	}
	if (await davClient.exists(path, { signal })) {
		await requireDirectory()
		return
	}

	logger.debug('Directory does not exist, creating it', { path, davUrl })
	try {
		await davClient.createDirectory(path, { signal })
	} catch (error) {
		if (!(error && typeof error === 'object' && 'status' in error && error.status === 405)) {
			throw error
		}
		await requireDirectory()
		return
	}
	try {
		const stat = await davClient.stat(path, statOptions) as ResponseDataDetailed<FileStat>
		emit('files:node:created', resultToNode(stat.data, davRoot, davUrl))
	} catch (error) {
		logger.debug('Could not refresh the newly created directory', { error, path })
	}
}

/**
 * Resolve conflicts between existing files and incoming files
 *
 * @param files - incoming files
 * @param destination - destination folder
 * @param contents - existing contents of the destination folder
 */
export async function resolveConflict<T extends ((Directory | File) | INode)>(files: Array<T>, destination: IFolder, contents: INode[]): Promise<T[]> {
	try {
		// List all conflicting files
		const conflicts = files.filter((file: File | INode) => {
			return contents.find((node: INode) => node.basename === (file instanceof File ? file.name : file.basename))
		}).filter(Boolean) as (File | INode)[]

		// List of incoming files that are NOT in conflict
		const uploads = files.filter((file: File | INode) => {
			return !conflicts.includes(file)
		})

		// Let the user choose what to do with the conflicting files
		const conflictResults = await openConflictPicker(destination.path, conflicts, contents)
		logger.debug('Conflict resolution', { uploads, conflictResults })

		// If the user selected nothing, we cancel the upload
		if (conflictResults === null || (conflictResults.selected.length === 0 && conflictResults.renamed.length === 0 && uploads.length === 0)) {
			// User skipped
			showInfo(t('files', 'Conflicts resolution skipped'))
			logger.info('User skipped the conflict resolution')
			return []
		}

		// Update the list of files to upload
		return [...uploads, ...conflictResults.selected, ...conflictResults.renamed] as (typeof files)
	} catch (error) {
		// User cancelled
		logger.warn('User cancelled the upload', { error })
		showWarning(t('files', 'Upload cancelled'))
	}

	return []
}
