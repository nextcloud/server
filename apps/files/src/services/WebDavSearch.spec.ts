/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getNodesById, MAX_SEARCH_IDS, SEARCH_PAGE_SIZE } from './WebDavSearch.ts'

const search = vi.hoisted(() => vi.fn())
vi.mock('./WebdavClient.ts', () => ({ client: { search } }))
vi.mock('@nextcloud/files/dav', async (importOriginal) => ({
	...await importOriginal(),
	resultToNode: (result: unknown) => result,
}))
vi.mock('@nextcloud/auth', async (importOriginal) => ({
	...await importOriginal(),
	getCurrentUser: () => ({ uid: 'alice' }),
}))

/**
 * The SEARCH body of a call
 *
 * @param call - The call index
 */
function body(call = 0): string {
	return search.mock.calls[call]![1].data
}

describe('getNodesById', () => {
	beforeEach(() => {
		search.mockReset()
		search.mockResolvedValue({ data: { results: [] } })
	})

	it('does not search without ids', async () => {
		expect(await getNodesById([])).toEqual([])
		expect(search).not.toHaveBeenCalled()
	})

	it('searches the ids below the given folder', async () => {
		await getNodesById([11, 12], { dir: '/folder' })

		expect(search).toHaveBeenCalledOnce()
		expect(body()).toContain('<d:href>/files/alice/folder</d:href>')
		expect(body()).toContain('<d:or><d:eq><d:prop><oc:fileid/></d:prop><d:literal>11</d:literal></d:eq><d:eq><d:prop><oc:fileid/></d:prop><d:literal>12</d:literal></d:eq></d:or>')
	})

	it('searches a single id without an or', async () => {
		await getNodesById([11], { dir: 'folder' })

		expect(body()).toContain('<d:href>/files/alice/folder</d:href>')
		expect(body()).toContain('<d:where><d:eq><d:prop><oc:fileid/></d:prop><d:literal>11</d:literal></d:eq></d:where>')
	})

	it('searches the whole user folder for the root folder or without folder', async () => {
		await getNodesById([11], { dir: '/' })
		await getNodesById([11])

		expect(body(0)).toContain('<d:href>/files/alice</d:href>')
		expect(body(1)).toContain('<d:href>/files/alice</d:href>')
	})

	it('splits the ids into batches', async () => {
		const fileIds = Array.from({ length: MAX_SEARCH_IDS + 1 }, (_, i) => i + 1)
		await getNodesById(fileIds)

		expect(search).toHaveBeenCalledTimes(2)
		expect(body(0).match(/<d:eq>/g)).toHaveLength(MAX_SEARCH_IDS)
		expect(body(1)).toContain(`<d:where><d:eq><d:prop><oc:fileid/></d:prop><d:literal>${MAX_SEARCH_IDS + 1}</d:literal></d:eq></d:where>`)
	})

	it('pages the results, a file can be returned once per path', async () => {
		const page = (size: number) => ({ data: { results: Array.from({ length: size }, (_, index) => ({ filename: `/${index}` })) } })
		search.mockResolvedValueOnce(page(SEARCH_PAGE_SIZE)).mockResolvedValueOnce(page(1))

		const nodes = await getNodesById([11])

		expect(nodes).toHaveLength(SEARCH_PAGE_SIZE + 1)
		expect(search).toHaveBeenCalledTimes(2)
		expect(body(0)).toContain(`<d:nresults>${SEARCH_PAGE_SIZE}</d:nresults>`)
		expect(body(0)).toContain('<ns:firstresult>0</ns:firstresult>')
		expect(body(1)).toContain(`<ns:firstresult>${SEARCH_PAGE_SIZE}</ns:firstresult>`)
	})

	it('escapes the folder', async () => {
		await getNodesById([11], { dir: '/a <b>' })

		expect(body()).toContain('<d:href>/files/alice/a &lt;b&gt;</d:href>')
	})
})
