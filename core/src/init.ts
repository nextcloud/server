/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { setUp as setUpContactsMenu } from './components/ContactsMenu.ts'
import { setUp as setUpUserMenu } from './components/UserMenu.ts'
import { initSessionHeartBeat } from './session-heartbeat.ts'
import { initFallbackClipboardAPI } from './utils/ClipboardFallback.ts'
import { interceptRequests } from './utils/xhr-request.js'

/**
 * Initializes core
 */
export function initCore() {
	interceptRequests()
	initFallbackClipboardAPI()

	initSessionHeartBeat()

	setUpUserMenu()
	setUpContactsMenu()
}
