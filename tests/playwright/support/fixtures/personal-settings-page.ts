/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { DevicesSessionsSettingsPage } from '../sections/DevicesSessionsSettingsPage.ts'
import { LanguageLocaleSettingsPage } from '../sections/LanguageLocaleSettingsPage.ts'
import { PasswordSettingsPage } from '../sections/PasswordSettingsPage.ts'
import { ProfileContactSettingsPage } from '../sections/ProfileContactSettingsPage.ts'
import { test as userSessionTest } from './random-user-session.ts'

/**
 * Extends the random user session with the personal settings page objects.
 */
export const test = userSessionTest.extend<{
	profileContactPage: ProfileContactSettingsPage
	languageLocalePage: LanguageLocaleSettingsPage
	devicesSessionsPage: DevicesSessionsSettingsPage
	passwordPage: PasswordSettingsPage
}>({
	profileContactPage: async ({ page, user }, use) => {
		await use(new ProfileContactSettingsPage(page, user))
	},

	languageLocalePage: async ({ page, user }, use) => {
		await use(new LanguageLocaleSettingsPage(page, user))
	},

	devicesSessionsPage: async ({ page }, use) => {
		await use(new DevicesSessionsSettingsPage(page))
	},

	passwordPage: async ({ page }, use) => {
		await use(new PasswordSettingsPage(page))
	},
})
