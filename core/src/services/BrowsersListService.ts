/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import browserslistConfig from '@nextcloud/browserslist-config'
import browserslist from 'browserslist'
import { getUserAgentRegex } from 'browserslist-useragent-regexp'

// Generate a regex that matches user agents to detect incompatible browsers
export const supportedBrowsersRegExp = new RegExp(getUserAgentRegex({ allowHigherVersions: true, browsers: browserslistConfig }).source + '|AscDesktopEditor')
export const supportedBrowsers = browserslist(browserslistConfig)

// Chromium derivatives report the Chrome version they are based on as the version of their `Chromium` brand
export const minimumChromiumVersion = Math.min(...supportedBrowsers
	.filter((browser) => browser.startsWith('chrome '))
	.map((browser) => Number.parseInt(browser.split(' ')[1])))

/**
 * Check the brands of `navigator.userAgentData` for a supported Chromium version.
 * This also covers Chromium derivatives that the user agent regex does not know.
 *
 * @param brands - The brands reported by the browser, undefined if `navigator.userAgentData` is not available
 */
export function isSupportedChromium(brands?: { brand: string, version: string }[]): boolean {
	if (!Array.isArray(brands)) {
		return false
	}
	return brands.some(({ brand, version }) => brand === 'Chromium' && Number.parseInt(version) >= minimumChromiumVersion)
}
