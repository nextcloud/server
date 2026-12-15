/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { supportedBrowsers } from '../../services/BrowsersListService.ts'
import { isSupportedChromium, minimumChromiumVersion, testSupportedBrowser } from '../../utils/RedirectUnsupportedBrowsers.js'

// Mock the router so generateUrl returns a predictable path
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path: string) => `/index.php${path}`,
}))

// Mock the logger to suppress output
vi.mock('../../utils/logger.ts', () => ({
	logger: { debug: vi.fn() },
}))

const browserStorage = vi.hoisted(() => ({ getItem: vi.fn(() => null) }))
vi.mock('../../services/BrowserStorageService.ts', () => ({ default: browserStorage }))

const supportedUA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/134.0.0.0 Safari/537.36'
const unsupportedUA = 'Mozilla/5.0 (compatible; MSIE 9.0; Windows NT 6.1; Trident/5.0)'
// A Chromium derivative that does not send a `Chrome/` token
const derivativeUA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Bertina/158.0.0.0 Safari/537.36'

/**
 * Expose `navigator.userAgentData` with the given Chromium brand version
 *
 * @param version - Major version reported for the `Chromium` brand
 */
function mockChromiumBrand(version: number) {
	Object.defineProperty(window.navigator, 'userAgentData', {
		configurable: true,
		value: {
			brands: [
				{ brand: 'Not)A;Brand', version: '8' },
				{ brand: 'Chromium', version: String(version) },
			],
		},
	})
}

describe('testSupportedBrowser', () => {
	let originalLocation: Location

	beforeEach(() => {
		originalLocation = window.location

		// Reset the override flag
		browserStorage.getItem.mockReturnValue(null)

		// Default to a path that isn't the unsupported-browser page
		Object.defineProperty(window, 'location', {
			configurable: true,
			writable: true,
			value: {
				href: 'http://localhost/apps/files',
				origin: 'http://localhost',
				pathname: '/apps/files',
				reload: vi.fn(),
			},
		})

		vi.spyOn(window.history, 'pushState').mockImplementation(() => {})
	})

	afterEach(() => {
		Object.defineProperty(window, 'location', {
			configurable: true,
			writable: true,
			value: originalLocation,
		})
		Reflect.deleteProperty(window.navigator, 'userAgentData')
		vi.restoreAllMocks()
	})

	it('does nothing for a supported browser', () => {
		Object.defineProperty(window.navigator, 'userAgent', { configurable: true, value: supportedUA })

		testSupportedBrowser()

		expect(window.history.pushState).not.toHaveBeenCalled()
		expect(window.location.reload).not.toHaveBeenCalled()
	})

	it('does nothing for a Chromium derivative reporting a supported Chromium brand', () => {
		Object.defineProperty(window.navigator, 'userAgent', { configurable: true, value: derivativeUA })
		mockChromiumBrand(minimumChromiumVersion)

		testSupportedBrowser()

		expect(window.history.pushState).not.toHaveBeenCalled()
		expect(window.location.reload).not.toHaveBeenCalled()
	})

	it('redirects a Chromium derivative reporting an outdated Chromium brand', () => {
		Object.defineProperty(window.navigator, 'userAgent', { configurable: true, value: derivativeUA })
		mockChromiumBrand(minimumChromiumVersion - 1)

		testSupportedBrowser()

		expect(window.history.pushState).toHaveBeenCalledOnce()
		expect(window.location.reload).toHaveBeenCalledOnce()
	})

	it('falls back to the user agent when userAgentData is not exposed', () => {
		Object.defineProperty(window.navigator, 'userAgent', { configurable: true, value: derivativeUA })

		testSupportedBrowser()

		expect(window.history.pushState).toHaveBeenCalledOnce()
		expect(window.location.reload).toHaveBeenCalledOnce()
	})

	it('redirects an unsupported browser to the warning page', () => {
		Object.defineProperty(window.navigator, 'userAgent', { configurable: true, value: unsupportedUA })

		testSupportedBrowser()

		expect(window.history.pushState).toHaveBeenCalledOnce()
		const [, , url] = (window.history.pushState as ReturnType<typeof vi.fn>).mock.calls[0]
		expect(url).toMatch(/^\/index\.php\/unsupported\?redirect_url=/)
		expect(window.location.reload).toHaveBeenCalledOnce()
	})

	it('encodes the redirect URL with btoa, not window.Buffer', () => {
		Object.defineProperty(window.navigator, 'userAgent', { configurable: true, value: unsupportedUA })

		testSupportedBrowser()

		const [, , url] = (window.history.pushState as ReturnType<typeof vi.fn>).mock.calls[0]
		const encoded = new URL(`http://localhost${url}`).searchParams.get('redirect_url')
		expect(encoded).toBe(btoa('/apps/files'))
	})

	it('does not throw regardless of override flag state', () => {
		// isBrowserOverridden is read at module-load time so the mock won't flip it
		// retroactively — but we can at least assert the function never throws,
		// which is the regression guard for the window.Buffer removal.
		Object.defineProperty(window.navigator, 'userAgent', { configurable: true, value: unsupportedUA })
		expect(() => testSupportedBrowser()).not.toThrow()
	})

	it('does not redirect when already on the unsupported-browser page', () => {
		Object.defineProperty(window.navigator, 'userAgent', { configurable: true, value: unsupportedUA })
		Object.defineProperty(window, 'location', {
			configurable: true,
			writable: true,
			value: {
				href: 'http://localhost/index.php/unsupported',
				origin: 'http://localhost',
				pathname: '/index.php/unsupported',
				reload: vi.fn(),
			},
		})

		testSupportedBrowser()

		expect(window.history.pushState).not.toHaveBeenCalled()
		expect(window.location.reload).not.toHaveBeenCalled()
	})
})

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
		expect(isSupportedChromium(brands)).toBe(false)
	})
})
