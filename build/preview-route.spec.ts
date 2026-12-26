/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { isPreviewRequest } from './preview-route.ts'

describe('preview service worker route', () => {
	const origin = 'https://cloud.example'

	it.each([
		'/core/preview?fileId=42',
		'/core/preview.png?file=/test.jpg',
		'/core/references/preview/abc123',
		'/apps/files_trashbin/preview?fileId=42',
		'/apps/files_versions/preview?file=/test.jpg&version=1',
		'/nextcloud/core/preview?fileId=42',
		'/nextcloud/index.php/apps/files_versions/preview?file=/test.jpg',
	])('matches %s', (path) => {
		const url = new URL(path, origin)
		expect(isPreviewRequest({ url, sameOrigin: true })).toBe(true)
	})

	it.each([
		'/core/preview-extra',
		'/core/Preview',
		'/core/references/preview/',
		'/core/references/preview/abc/extra',
		'/apps/files_sharing/publicpreview/token',
		'/apps/photos/api/v1/preview/42',
		'/apps/assistant/preview',
		'/other?url=/core/preview',
	])('does not match %s', (path) => {
		const url = new URL(path, origin)
		expect(isPreviewRequest({ url, sameOrigin: true })).toBe(false)
	})

	it('does not match a cross-origin preview URL', () => {
		const url = new URL('https://other.example/core/preview?fileId=42')
		expect(isPreviewRequest({ url, sameOrigin: false })).toBe(false)
	})
})
