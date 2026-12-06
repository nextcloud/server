/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFolder, INode } from '@nextcloud/files'
import type { UploadBatchEntry } from '../store/uploadBatches.ts'
import type { RootDirectory, UnreadableUploadEntry } from './DropServiceUtils.ts'
import type { IUpload } from '@nextcloud/files/upload'

import { showError, showInfo, showSuccess, showWarning } from '@nextcloud/dialogs'
import { getUploader } from '@nextcloud/files/upload'
import { t } from '@nextcloud/l10n'
import { join } from '@nextcloud/paths'
import { handleCopyMoveNodesTo } from '../actions/moveOrCopyAction.ts'
import { MoveCopyAction } from '../actions/moveOrCopyActionUtils.ts'
import { getConflicts } from '../utils/conflicts.ts'
import { createUploadBatch } from '../store/uploadBatches.ts'
import { startUploadPreparation, uploadMembership, uploadState } from '../store/uploadOperations.ts'
import { UploadStatus } from '@nextcloud/files/upload'
import { logger } from '../utils/logger.ts'
import { createDirectoryIfNotExists, Directory, moveUnreadableEntries, renameInvalidDroppedEntries, resolveConflict, traverseTree } from './DropServiceUtils.ts'

/**
 * This function converts a list of DataTransferItems to a file tree.
 * It uses the Filesystem API if available, otherwise it falls back to the File API.
 * Capture the DataTransferItems before yielding to the browser.
 *
 * @param items the list of DataTransferItems
 * @param signal Cancels the enumeration before any upload starts
 */
export async function dataTransferToFileTree(items: DataTransferItem[], signal?: AbortSignal): Promise<RootDirectory> {
	// Check if the browser supports the Filesystem API
	// We need to cache the entries to prevent Blink engine bug that clears
	// the list (`data.items`) after first access props of one of the entries
	const entries = items
		.filter((item) => {
			if (item.kind !== 'file') {
				logger.debug('Skipping dropped item', { kind: item.kind, type: item.type })
				return false
			}
			return true
		}).map((item) => {
			// MDN recommends to try both, as it might be renamed in the future
			return (item as unknown as { getAsEntry?: () => FileSystemEntry | undefined })?.getAsEntry?.()
				?? item?.webkitGetAsEntry?.()
				?? { fallbackFile: item.getAsFile(), mimeType: item.type }
		})

	let warned = false
	const fileTree = new Directory('root') as RootDirectory
	const recordUnreadable = (entry: UnreadableUploadEntry) => {
		(fileTree.unreadableEntries ??= []).push(entry)
		logger.error('Error while reading dropped entry', { ...entry })
	}

	// Traverse the file tree
	for (const entry of entries) {
		signal?.throwIfAborted()
		// Handle browser issues if Filesystem API is not available. Fallback to File API
		if ('fallbackFile' in entry) {
			logger.warn('Could not get FilesystemEntry of item, falling back to file')

			const file = entry.fallbackFile
			if (file === null) {
				logger.warn('Could not process DataTransferItem', { type: entry.mimeType })
				showError(t('files', 'One of the dropped files could not be processed'))
				continue
			}

			// Warn the user that the browser does not support the Filesystem API
			// we therefore cannot upload directories recursively.
			// Note: files with an unknown type are kept on purpose, the server
			// detects their mime type on upload (content sniffing + extension map).
			if (file.type === 'httpd/unix-directory' || entry.mimeType === 'httpd/unix-directory') {
				if (!warned) {
					logger.warn('Browser does not support Filesystem API. Directories will not be uploaded')
					showWarning(t('files', 'Your browser does not support the Filesystem API. Directories will not be uploaded'))
					warned = true
				}
				continue
			}

			fileTree.contents.push(file)
			continue
		}

		// Use Filesystem API
		try {
			fileTree.contents.push(await traverseTree(entry, recordUnreadable, '', signal))
		} catch (error) {
			signal?.throwIfAborted()
			recordUnreadable({
				path: entry.name,
				kind: entry.isFile ? 'file' : 'directory',
				error: String(error),
			})
		}
	}

	return fileTree
}

/**
 * Expose drop preparation to the same cancellation control as file transfers.
 *
 * @param items Dropped items
 */
export async function readDroppedFiles(items: DataTransferItem[]): Promise<RootDirectory | null> {
	if (!items.some((item) => item.kind === 'file')) {
		return dataTransferToFileTree(items)
	}
	const marker = startUploadPreparation()
	try {
		return await dataTransferToFileTree(items, marker.signal)
	} catch (error) {
		if (marker.signal.aborted) {
			return null
		}
		throw error
	} finally {
		marker.finish()
	}
}


/**
 * Handle dropping external files
 *
 * @param root - The root directory which should be uploaded
 * @param destination - The destination folder
 * @param contents - The contents of the destination folder
 */
export async function onDropExternalFiles(root: RootDirectory, destination: IFolder, contents: INode[]): Promise<IUpload[]> {
	// Ask the user to fix any invalid name before uploading anything
	if (!await renameInvalidDroppedEntries(root, '', (source, target) => {
		if (root.unreadableEntries) {
			root.unreadableEntries = moveUnreadableEntries(root.unreadableEntries, source, target)
		}
	})) {
		showInfo(t('files', 'Upload cancelled, drop the files again to retry'))
		return []
	}

	const uploader = getUploader()

	// Check for conflicts on root elements
	if (getConflicts(root.contents, contents).length !== 0) {
		const originalNames = root.unreadableEntries?.length
			? new Map(root.contents.filter((entry) => entry instanceof Directory).map((entry) => [entry, entry.name]))
			: undefined
		root.contents = await resolveConflict(root.contents, destination, contents)
		if (originalNames) {
			const kept = new Set(root.contents)
			root.unreadableEntries = root.unreadableEntries!.flatMap((entry) => {
				const folder = [...originalNames].find(([, name]) => entry.path === name || entry.path.startsWith(name + '/'))
				return folder
					? moveUnreadableEntries([entry], folder[1], kept.has(folder[0]) ? folder[0].name : null)
					: [entry]
			})
		}
		if (root.contents.length === 0 && !root.unreadableEntries?.length) {
			// user cancelled the upload
			return []
		}
	} else if (root.contents.length === 0 && !root.unreadableEntries?.length) {
		logger.info('No files to upload', { root })
		showInfo(t('files', 'No files to upload'))
		return []
	}

	const batch = createUploadBatch(uploader, destination.source)
	const marker = startUploadPreparation()

	const queue: Promise<IUpload | null>[] = []
	const pending = new Map<string, Omit<UploadBatchEntry, 'batchId' | 'destination'>>()
	const unreadable = new Set(root.unreadableEntries?.map(({ path }) => path))
	let hasDirectoryErrors = false

	const record = (entry: Omit<UploadBatchEntry, 'batchId' | 'destination'>) => {
		if (entry.status === 'queued') {
			pending.set(entry.path, entry)
		} else {
			pending.delete(entry.path)
		}
		batch.entry(entry)
	}

	const recordTree = (directory: Directory, parent: string, status: 'queued' | 'blocked') => {
		for (const file of directory.contents) {
			const path = join(parent, file.name)
			const kind = file instanceof Directory ? 'directory' : 'file'
			if (!unreadable.has(path)) {
				record({ path, kind, status, size: kind === 'directory' ? 0 : file.size })
			}
			if (file instanceof Directory) {
				recordTree(file, path, status)
			}
		}
	}

	const uploadFile = async (file: File, path: string) => {
		const entry = { path, kind: 'file' as const, size: file.size }
		// The modern uploader emits uploadStarted synchronously when it admits this file.
		const bind = ({ detail }: CustomEvent<IUpload>) => {
			uploadMembership.set(detail, { batchId: batch.batchId, path })
			const report = () => record({ ...entry, status: uploadState[detail.status], uploaded: detail.uploadedBytes })
			detail.addEventListener('progress', report)
			detail.addEventListener('finished', report, { once: true })
			report()
		}
		try {
			uploader.addEventListener('uploadStarted', bind)
			let transfer: Promise<IUpload>
			try {
				transfer = uploader.upload(path, file, { root: destination.source, signal: marker.signal })
			} finally {
				uploader.removeEventListener('uploadStarted', bind)
			}
			const upload = await transfer
			record({ ...entry, status: uploadState[upload.status], uploaded: upload.uploadedBytes })
			return upload.status === UploadStatus.FINISHED ? upload : null
		} catch (error) {
			record({ ...entry, status: marker.signal.aborted ? 'cancelled' : 'failed', error: String(error) })
			if (!marker.signal.aborted) {
				logger.error('Error while uploading file', { error, path })
			}
			return null
		}
	}

	const uploadDirectoryContents = async (directory: Directory, parent: string) => {
		for (const file of directory.contents) {
			if (marker.signal.aborted) {
				return
			}
			const path = join(parent, file.name)
			if (!(file instanceof Directory)) {
				queue.push(uploadFile(file, path))
				continue
			}

			const entry = { path, kind: 'directory' as const, size: 0 }
			if (!unreadable.has(path)) {
				record({ ...entry, status: 'uploading' })
			}
			try {
				await createDirectoryIfNotExists('/' + path, destination, marker.signal)
			} catch (error) {
				if (marker.signal.aborted) {
					record({ ...entry, status: 'cancelled' })
					return
				}
				hasDirectoryErrors = true
				record({ ...entry, status: 'failed', error: String(error) })
				recordTree(file, path, 'blocked')
				showError(t('files', 'Unable to create the directory {directory}', { directory: file.name }))
				logger.error('Unable to create the directory', { error, path })
				continue
			}
			if (!unreadable.has(path)) {
				record({ ...entry, status: 'finished' })
			}
			await uploadDirectoryContents(file, path)
		}
	}

	recordTree(root, '', 'queued')
	for (const entry of root.unreadableEntries ?? []) {
		record({ ...entry, status: 'failed', size: 0 })
	}
	try {
		await uploadDirectoryContents(root, '')
		marker.finish()
		const uploads = await Promise.all(queue)
		const hasFileErrors = uploads.includes(null) || !!root.unreadableEntries?.length
		if (hasFileErrors && !marker.signal.aborted) {
			showError(t('files', 'Some files could not be uploaded'))
		}
		if (!hasDirectoryErrors && !hasFileErrors && !marker.signal.aborted) {
			showSuccess(t('files', 'Files uploaded successfully'))
		}
		return marker.signal.aborted ? [] : uploads.filter((upload) => upload !== null)
	} finally {
		marker.finish()
		for (const entry of pending.values()) {
			record({ ...entry, status: marker.signal.aborted ? 'cancelled' : 'blocked' })
		}
		batch.complete()
	}
}

/**
 * Handle dropping internal files
 *
 * @param nodes - The nodes being dropped
 * @param destination - The destination folder
 * @param contents - Fresh, unfiltered contents of the destination folder, if already read
 * @param isCopy - Whether the operation is a copy
 */
export async function onDropInternalFiles(nodes: INode[], destination: IFolder, contents?: INode[], isCopy = false) {
	if (nodes.length === 0) {
		logger.info('No files to process', { nodes })
		showInfo(t('files', 'No files to process'))
		return []
	}

	try {
		const results = await handleCopyMoveNodesTo(nodes, destination, isCopy ? MoveCopyAction.COPY : MoveCopyAction.MOVE, contents)
		if (results.includes(false)) {
			showError(isCopy ? t('files', 'Some files could not be copied') : t('files', 'Some files could not be moved'))
		} else if (results.includes(true)) {
			showSuccess(isCopy ? t('files', 'Files copied successfully') : t('files', 'Files moved successfully'))
		}
		return results
	} catch (error) {
		logger.error('Error while processing dropped files', { error })
		showError(isCopy ? t('files', 'Some files could not be copied') : t('files', 'Some files could not be moved'))
		return nodes.map(() => false)
	}
}
