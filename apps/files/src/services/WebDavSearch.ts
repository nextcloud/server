/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode } from '@nextcloud/files'
import type { ResponseDataDetailed, SearchResult } from 'webdav'

import { getCurrentUser } from '@nextcloud/auth'
import { getDavNameSpaces, getDavProperties, resultToNode } from '@nextcloud/files/dav'
import escapeHTML from 'escape-html'
import { logger } from '../utils/logger.ts'
import { client } from './WebdavClient.ts'

export interface SearchNodesOptions {
	dir?: string
	signal?: AbortSignal
}

function escapeLike(value: string): string {
	return value.replaceAll('\\', '\\\\').replaceAll('%', '\\%').replaceAll('_', '\\_')
}

/**
 * Search for nodes matching the given query.
 *
 * @param query - Search query
 * @param options - Options
 * @param options.dir - The base directory to scope the search to
 * @param options.signal - Abort signal for the request
 */
export async function searchNodes(query: string, { dir, signal }: SearchNodesOptions): Promise<INode[]> {
	const user = getCurrentUser()
	if (!user) {
		// the search plugin only works for user roots
		return []
	}

	query = query.trim()
	if (query.length < 3) {
		// the search plugin only works with queries of at least 3 characters
		return []
	}

	if (dir && !dir.startsWith('/')) {
		dir = `/${dir}`
	}

	logger.debug('Searching for nodes', { query, dir })
	const { data } = await client.search('/', {
		details: true,
		signal,
		data: `
<d:searchrequest ${getDavNameSpaces()}>
	 <d:basicsearch>
		 <d:select>
			 <d:prop>
			 ${getDavProperties()}
			 </d:prop>
		 </d:select>
		 <d:from>
			 <d:scope>
				 <d:href>/files/${user.uid}${dir ? escapeHTML(dir) : ''}</d:href>
				 <d:depth>infinity</d:depth>
			 </d:scope>
		 </d:from>
		 <d:where>
			 <d:like>
				 <d:prop>
					 <d:displayname/>
				 </d:prop>
				 <d:literal>%${escapeHTML(escapeLike(query))}%</d:literal>
			 </d:like>
		 </d:where>
		 <d:orderby/>
	</d:basicsearch>
</d:searchrequest>`,
	}) as ResponseDataDetailed<SearchResult>

	// check if the request was aborted
	if (signal?.aborted) {
		return []
	}

	// otherwise return the result mapped to Nextcloud nodes
	return data.results.map((result) => resultToNode(result))
}

/**
 * Maximum number of file ids per SEARCH request, the server allows 100 comparisons
 */
export const MAX_SEARCH_IDS = 100

/**
 * Results per SEARCH page: a file reachable through several shares is returned once per path
 */
export const SEARCH_PAGE_SIZE = 500

/**
 * Get the nodes with these file ids, with the same properties as a listing.
 * A file reachable at several paths is returned once per path,
 * unknown or inaccessible ids are left out.
 *
 * @param fileIds - The file ids, any number: requests are split by `MAX_SEARCH_IDS`
 * @param options - Options
 * @param options.dir - Only return the nodes below this folder, the folder itself is not returned
 * @param options.signal - Abort signal for the requests
 */
export async function getNodesById(fileIds: number[], { dir, signal }: SearchNodesOptions = {}): Promise<INode[]> {
	const user = getCurrentUser()
	if (!user || fileIds.length === 0) {
		return []
	}

	// The scope of the root folder is the user folder itself
	if (dir && !dir.startsWith('/')) {
		dir = `/${dir}`
	}
	const scope = dir && dir !== '/' ? escapeHTML(dir) : ''

	const nodes: INode[] = []
	for (let i = 0; i < fileIds.length; i += MAX_SEARCH_IDS) {
		const batch = fileIds.slice(i, i + MAX_SEARCH_IDS)
		const conditions = batch.map((fileId) => `<d:eq><d:prop><oc:fileid/></d:prop><d:literal>${Number(fileId)}</d:literal></d:eq>`)
		const where = conditions.length === 1 ? conditions[0] : `<d:or>${conditions.join('')}</d:or>`

		logger.debug('Searching for nodes by id', { fileIds: batch, dir })
		for (let offset = 0; ; offset += SEARCH_PAGE_SIZE) {
			const { data } = await client.search('/', {
				details: true,
				signal,
				data: `
<d:searchrequest ${getDavNameSpaces()} xmlns:ns="https://github.com/icewind1991/SearchDAV/ns">
	<d:basicsearch>
		<d:select>
			<d:prop>
			${getDavProperties()}
			</d:prop>
		</d:select>
		<d:from>
			<d:scope>
				<d:href>/files/${user.uid}${scope}</d:href>
				<d:depth>infinity</d:depth>
			</d:scope>
		</d:from>
		<d:where>${where}</d:where>
		<d:orderby/>
		<d:limit>
			<d:nresults>${SEARCH_PAGE_SIZE}</d:nresults>
			<ns:firstresult>${offset}</ns:firstresult>
		</d:limit>
	</d:basicsearch>
</d:searchrequest>`,
			}) as ResponseDataDetailed<SearchResult>

			nodes.push(...data.results.map((result) => resultToNode(result)))
			if (data.results.length < SEARCH_PAGE_SIZE) {
				break
			}
		}
	}
	return nodes
}
