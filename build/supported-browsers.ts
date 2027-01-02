/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import browserslistConfig from '@nextcloud/browserslist-config'
import browserslist from 'browserslist'
import { getUserAgentRegex } from 'browserslist-useragent-regexp'

// Chromium derivatives report the Chrome version they are based on as the version of their `Chromium` brand
const minimumChromiumVersion = Math.min(...browserslist(browserslistConfig)
	.filter((browser) => browser.startsWith('chrome '))
	.map((browser) => Number.parseInt(browser.split(' ')[1])))

/**
 * Build-time constants for the unsupported browser check,
 * so browserslist and caniuse-lite are not shipped to the browser.
 */
export const supportedBrowsersDefine = {
	__SUPPORTED_BROWSERS_REGEXP__: JSON.stringify(getUserAgentRegex({ allowHigherVersions: true, browsers: browserslistConfig }).source + '|AscDesktopEditor'),
	__MINIMUM_CHROMIUM_VERSION__: JSON.stringify(minimumChromiumVersion),
}
