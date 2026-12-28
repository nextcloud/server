/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { TagWithId } from '../types.ts'

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getContents } from './systemtags.ts'

const { fetchTags, getDirectoryContents } = vi.hoisted(() => ({
	fetchTags: vi.fn<() => Promise<TagWithId[]>>(),
	getDirectoryContents: vi.fn(),
}))

vi.mock('./api.ts', () => ({ fetchTags }))

vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: () => ({ uid: 'emma' }),
}))

vi.mock('@nextcloud/files/dav', async (orig) => {
	// eslint-disable-next-line @typescript-eslint/consistent-type-imports -- vitest importOriginal idiom
	const actual = await orig<typeof import('@nextcloud/files/dav')>()
	return {
		...actual,
		getRootPath: () => '/files/emma',
		getRemoteURL: () => 'https://cloud.example/remote.php/dav',
		getClient: () => ({ getDirectoryContents }),
	}
})

/**
 * Create a user visible tag
 *
 * @param id - The tag id
 * @param displayName - The tag name
 */
function createTag(id: string, displayName: string): TagWithId {
	return {
		id,
		displayName,
		userVisible: true,
		userAssignable: true,
		canAssign: true,
		etag: '',
		color: '',
	}
}

describe('systemtags - getContents', () => {
	beforeEach(() => {
		fetchTags.mockReset()
		getDirectoryContents.mockReset()
		getDirectoryContents.mockResolvedValue({ data: [] })
	})

	it('opens a tag with an id beyond the safe integer range', async () => {
		// Both ids round to the same JavaScript number
		fetchTags.mockResolvedValue([
			createTag('187654321098765440', 'Other'),
			createTag('187654321098765432', 'Snowflake'),
		])

		const { folder } = await getContents('/187654321098765432')

		expect(folder.displayname).toBe('Snowflake')
		expect(getDirectoryContents).toHaveBeenCalledOnce()
		expect(getDirectoryContents.mock.calls[0]![1].data).toContain('<oc:systemtag>187654321098765432</oc:systemtag>')
	})

	it('rejects an unknown tag', async () => {
		fetchTags.mockResolvedValue([createTag('187654321098765432', 'Snowflake')])

		await expect(getContents('/42')).rejects.toThrow('Tag not found')
		expect(getDirectoryContents).not.toHaveBeenCalled()
	})
})
