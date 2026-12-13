/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import { fetchSystemTags } from './systemTags.ts'

const { getDirectoryContents } = vi.hoisted(() => ({ getDirectoryContents: vi.fn() }))

vi.mock('@nextcloud/files/dav', () => ({
	getClient: () => ({ getDirectoryContents }),
}))

describe('fetchSystemTags', () => {
	it('keeps tag ids and names as strings', async () => {
		// The WebDAV client parses small numbers but keeps larger ones as strings
		getDirectoryContents.mockResolvedValue({
			data: [
				{ props: { id: 3, 'display-name': 2024, 'user-visible': true, 'user-assignable': false, 'can-assign': true } },
				{ props: { id: '187654321098765432', 'display-name': 'Snowflake', 'user-visible': true, 'user-assignable': true, 'can-assign': true } },
			],
		})

		expect(await fetchSystemTags()).toEqual([
			{ id: '3', displayName: '2024', userVisible: true, userAssignable: false, canAssign: true },
			{ id: '187654321098765432', displayName: 'Snowflake', userVisible: true, userAssignable: true, canAssign: true },
		])
		expect(getDirectoryContents).toHaveBeenCalledWith('/systemtags', expect.objectContaining({ details: true }))
	})
})
