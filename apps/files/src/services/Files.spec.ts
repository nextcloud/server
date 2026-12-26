/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getChildrenSummary } from './Files.ts'

const getDirectoryContents = vi.hoisted(() => vi.fn())
vi.mock('./WebdavClient.ts', () => ({ client: { getDirectoryContents } }))
vi.mock('@nextcloud/auth', async (importOriginal) => ({
	...await importOriginal(),
	getCurrentUser: () => ({ uid: 'alice' }),
}))

describe('getChildrenSummary', () => {
	beforeEach(() => {
		getDirectoryContents.mockReset()
	})

	it('only requests the file ids and etags of the children', async () => {
		getDirectoryContents.mockResolvedValue({ data: [] })

		await getChildrenSummary('/folder')

		const [path, options] = getDirectoryContents.mock.calls[0]!
		expect(path).toBe('/files/alice/folder')
		expect(options.data).toContain('<d:prop><oc:fileid /><d:getetag /></d:prop>')
		expect(options.includeSelf).toBeUndefined()
	})

	it('lists the file id, etag and name of each child', async () => {
		getDirectoryContents.mockResolvedValue({
			data: [
				{ filename: '/files/alice/folder/a.md', basename: 'a.md', etag: 'etag-a', props: { fileid: 11 } },
				{ filename: '/files/alice/folder/b.md', basename: 'b.md', etag: 'etag-b', props: { fileid: '12' } },
				{ filename: '/files/alice/folder/broken', basename: 'broken', etag: null, props: {} },
			],
		})

		expect(await getChildrenSummary('/folder')).toEqual([
			{ fileid: 11, etag: 'etag-a', basename: 'a.md' },
			{ fileid: 12, etag: 'etag-b', basename: 'b.md' },
		])
	})
})
