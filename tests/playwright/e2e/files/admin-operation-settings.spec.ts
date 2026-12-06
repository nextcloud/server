/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect } from '@playwright/test'
import { test } from '../../support/fixtures/admin-session.ts'
import { AccountMenuPage } from '../../support/sections/AccountMenuPage.ts'

test('Loads the Files radio group styles on the admin settings page', async ({ page }) => {
	await page.goto('./')
	const accountMenu = new AccountMenuPage(page)
	await accountMenu.open()
	await accountMenu.entry('Administration settings').getByRole('link').click()
	await page.getByRole('link', { name: 'Basic settings', exact: true }).click()

	const mode = page.getByRole('radio', { name: 'Execute on the server', exact: true })
	await expect(mode).toHaveCSS('position', 'absolute')
	await expect(mode).toHaveCSS('pointer-events', 'none')
})
