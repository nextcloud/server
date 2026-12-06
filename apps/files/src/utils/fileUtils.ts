/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Node } from '@nextcloud/files'

import { FileType } from '@nextcloud/files'
import { n } from '@nextcloud/l10n'

/**
 * Extract dir and name from file path
 *
 * @param path - The full path
 * @return [dirPath, fileName]
 */
export function extractFilePaths(path: string): [string, string] {
	const pathSections = path.split('/')
	const fileName = pathSections[pathSections.length - 1]
	const dirPath = pathSections.slice(0, pathSections.length - 1).join('/')
	return [dirPath, fileName]
}

/**
 * Generate a translated summary of an array of nodes
 *
 * @param nodes - The nodes to summarize
 * @param hidden - The number of hidden nodes
 */
export function getSummaryFor(nodes: Node[], hidden = 0): string {
	const fileCount = nodes.filter((node) => node.type === FileType.File).length
	const folderCount = nodes.filter((node) => node.type === FileType.Folder).length

	const summary: string[] = []
	if (fileCount > 0 || folderCount === 0) {
		const fileSummary = n('files', '%n file', '%n files', fileCount)
		summary.push(fileSummary)
	}
	if (folderCount > 0) {
		const folderSummary = n('files', '%n folder', '%n folders', folderCount)
		summary.push(folderSummary)
	}
	if (hidden > 0) {
		// TRANSLATORS: This is the number of hidden files or folders
		const hiddenSummary = n('files', '%n hidden', '%n hidden', hidden)
		summary.push(hiddenSummary)
	}

	return summary.join(' · ')
}

/**
 * Find the immediate child to select when returning to an ancestor directory.
 *
 * @param directory The destination directory
 * @param previousDirectory The directory being left
 */
export function getFolderOnReturn(directory: string, previousDirectory: string): string | null {
	const prefix = directory === '/' ? '/' : directory + '/'
	if (!previousDirectory.startsWith(prefix)) {
		return null
	}
	return previousDirectory.slice(prefix.length).split('/', 1)[0] || null
}

const openedFileStateKey = 'nextcloudFilesOpenedSource'
export const filesPreviewStateKey = 'nextcloudFilesPreview'

/**
 * Remember the opened item on the history entry for its Files page.
 *
 * @param source The WebDAV source of the opened file
 */
export function rememberOpenedFile(source: string): void {
	window.history.replaceState({ ...window.history.state, [openedFileStateKey]: source }, '')
}

/**
 * Read and clear the opened file saved on this history entry.
 */
export function takeOpenedFile(): string | null {
	const state = window.history.state
	if (typeof state?.[openedFileStateKey] !== 'string') {
		return null
	}

	const { [openedFileStateKey]: source, ...remainingState } = state
	window.history.replaceState(remainingState, '')
	return source
}
