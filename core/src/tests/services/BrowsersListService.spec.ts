/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { isSupportedChromium, minimumChromiumVersion, supportedBrowsers } from '../../services/BrowsersListService.ts'

describe('minimumChromiumVersion', () => {
	it('is the lowest Chrome version of the browserslist config', () => {
		const versions = supportedBrowsers
			.filter((browser) => browser.startsWith('chrome '))
			.map((browser) => Number.parseInt(browser.split(' ')[1]))

		expect(versions).toContain(minimumChromiumVersion)
		expect(versions.every((version) => version >= minimumChromiumVersion)).toBe(true)
	})
})

describe('isSupportedChromium', () => {
	it.each([
		['the minimum version', [{ brand: 'Chromium', version: String(minimumChromiumVersion) }]],
		['a newer version', [{ brand: 'Chromium', version: String(minimumChromiumVersion + 20) }]],
		['a full version string', [{ brand: 'Chromium', version: `${minimumChromiumVersion}.0.1234.56` }]],
		['other brands next to Chromium', [
			{ brand: 'Not)A;Brand', version: '8' },
			{ brand: 'Bertina Browser', version: '1' },
			{ brand: 'Chromium', version: String(minimumChromiumVersion) },
		]],
	])('accepts %s', (_, brands) => {
		expect(isSupportedChromium(brands)).toBe(true)
	})

	it.each([
		['an outdated version', [{ brand: 'Chromium', version: String(minimumChromiumVersion - 1) }]],
		['a high version of another brand only', [{ brand: 'Not)A;Brand', version: '999' }]],
		['a brand that only contains the name', [{ brand: 'NotChromium', version: '999' }]],
		['a version that is not a number', [{ brand: 'Chromium', version: 'latest' }]],
		['a missing version', [{ brand: 'Chromium' }]],
		['an empty list', []],
		['no list', undefined],
		['a value that is not a list', 'Chromium 999'],
	])('rejects %s', (_, brands) => {
		// @ts-expect-error mocking malformed values
		expect(isSupportedChromium(brands)).toBe(false)
	})
})
