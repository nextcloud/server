/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ContentsWithRoot, File, Folder } from '@nextcloud/files'
import type { FileStat, ResponseDataDetailed } from 'webdav'

import { getDavNameSpaces, getDefaultPropfind, getRootPath, resultToNode } from '@nextcloud/files/dav'
import { join } from 'path'
import { useFilesStore } from '../store/files.ts'
import { pinia } from '../store/index.ts'
import { useSearchStore } from '../store/search.ts'
import { logger } from '../utils/logger.ts'
import { client } from './WebdavClient.ts'
import { searchNodes } from './WebDavSearch.ts'

/**
 * Get contents implementation for the files view.
 * This also allows to fetch local search results when the user is currently filtering.
 *
 * @param path - The path to query
 * @param options - Options
 * @param options.signal - Abort signal to cancel the request
 */
export async function getContents(path = '/', options?: { signal: AbortSignal }): Promise<ContentsWithRoot> {
	const searchStore = useSearchStore(pinia)

	if (searchStore.query.length < 3) {
		return await defaultGetContents(path, options)
	}

	return await getLocalSearch(path, searchStore.query, options?.signal)
}

/**
 * Generic `getContents` implementation for the users files.
 *
 * @param path - The path to get the contents
 * @param options - Options
 * @param options.signal - Abort signal to cancel the request
 */
export async function defaultGetContents(path: string, options?: { signal: AbortSignal }): Promise<ContentsWithRoot> {
	path = join(getRootPath(), path)
	const propfindPayload = getDefaultPropfind()

	const contentsResponse = await client.getDirectoryContents(path, {
		details: true,
		data: propfindPayload,
		includeSelf: true,
		signal: options?.signal,
	}) as ResponseDataDetailed<FileStat[]>

	const root = contentsResponse.data[0]!
	const contents = contentsResponse.data.slice(1)
	if (root?.filename !== path && `${root?.filename}/` !== path) {
		logger.debug(`Exepected "${path}" but got filename "${root.filename}" instead.`)
		throw new Error('Root node does not match requested path')
	}

	return {
		folder: resultToNode(root) as Folder,
		contents: contents.map((result) => {
			try {
				return resultToNode(result)
			} catch (error) {
				logger.error(`Invalid node detected '${result.basename}'`, { error })
				return null
			}
		}).filter(Boolean) as File[],
	}
}

/**
 * Get the local search results for the current folder.
 *
 * @param path - The path
 * @param query - The current search query
 * @param signal - The aboort signal
 */
async function getLocalSearch(path: string, query: string, signal?: AbortSignal): Promise<ContentsWithRoot> {
	const filesStore = useFilesStore(pinia)
	let folder = filesStore.getDirectoryByPath('files', path)
	if (!folder) {
		const rootPath = join(getRootPath(), path)
		const stat = await client.stat(rootPath, { details: true }) as ResponseDataDetailed<FileStat>
		folder = resultToNode(stat.data) as Folder
	}
	const contents = await searchNodes(query, { dir: path, signal })
	return {
		folder,
		contents,
	}
}

export interface ChildSummary {
	fileid: number
	etag: string
	basename: string
}

/**
 * List the file ids, etags and names of the direct children of a folder,
 * a much lighter request than a full listing for large folders.
 *
 * @param path - The folder path
 * @param options - Options
 * @param options.signal - Abort signal to cancel the request
 */
export async function getChildrenSummary(path: string, options?: { signal: AbortSignal }): Promise<ChildSummary[]> {
	const contentsResponse = await client.getDirectoryContents(join(getRootPath(), path), {
		details: true,
		data: `<?xml version="1.0"?><d:propfind ${getDavNameSpaces()}><d:prop><oc:fileid /><d:getetag /></d:prop></d:propfind>`,
		signal: options?.signal,
	}) as ResponseDataDetailed<FileStat[]>

	return contentsResponse.data
		.filter((result) => result.props?.fileid !== undefined)
		.map((result) => ({ fileid: Number(result.props!.fileid), etag: String(result.etag ?? ''), basename: result.basename }))
}
