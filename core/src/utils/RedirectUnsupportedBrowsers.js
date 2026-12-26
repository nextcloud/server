/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { generateUrl } from '@nextcloud/router'
import browserStorage from '../services/BrowserStorageService.ts'
import { logger } from './logger.ts'

export const browserStorageKey = 'unsupported-browser-ignore'
const supportedBrowsersRegExp = new RegExp(__SUPPORTED_BROWSERS_REGEXP__)
// The lowest supported Chrome version, Chromium derivatives report it as the version of their `Chromium` brand
export const minimumChromiumVersion = __MINIMUM_CHROMIUM_VERSION__
const redirectPath = generateUrl('/unsupported')

const isBrowserOverridden = browserStorage.getItem(browserStorageKey) === 'true'

/**
 * Check the brands of `navigator.userAgentData` for a supported Chromium version.
 * This also covers Chromium derivatives that the user agent regex does not know.
 *
 * @param {{ brand: string, version: string }[]} [brands] - The brands reported by the browser, undefined if `navigator.userAgentData` is not available
 * @return {boolean}
 */
export function isSupportedChromium(brands) {
	if (!Array.isArray(brands)) {
		return false
	}
	return brands.some(({ brand, version }) => brand === 'Chromium' && Number.parseInt(version) >= minimumChromiumVersion)
}

/**
 * Test the current browser against our official browserslist config
 * and redirect if unsupported
 */
export function testSupportedBrowser() {
	// userAgentData is only exposed by Chromium based browsers in secure contexts, so the user agent is still needed
	if (isSupportedChromium(navigator.userAgentData?.brands) || supportedBrowsersRegExp.test(navigator.userAgent)) {
		logger.debug('this browser is officially supported ! 🚀')
		return
	}

	// If incompatible BUT ignored, let's keep going
	if (isBrowserOverridden) {
		logger.debug('this browser is NOT supported but has been manually overridden ! ⚠️')
		return
	}

	// If incompatible, NOT overridden AND NOT already on the warning page,
	// redirect to the unsupported warning page
	if (window.location.pathname.indexOf(redirectPath) === -1) {
		const redirectUrl = window.location.href.replace(window.location.origin, '')
		const base64Param = btoa(redirectUrl)
		history.pushState(null, null, `${redirectPath}?redirect_url=${base64Param}`)
		window.location.reload()
	}
}
