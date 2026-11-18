/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect } from '@playwright/test'
import { test } from '../../support/fixtures/random-user-session.ts'
import { AccountMenuPage } from '../../support/sections/AccountMenuPage.ts'

test.describe('User status: account menu entry', () => {
	test.beforeEach(async ({ page }) => {
		await page.goto('/')
		await new AccountMenuPage(page).open()
	})

	test('is not nested in another entry', async ({ page }) => {
		const statusEntry = new AccountMenuPage(page).entry('Set status')
		await expect(statusEntry).toBeVisible()
		await expect(statusEntry.getByRole('listitem')).toHaveCount(0)
	})

	test('opens the status modal', async ({ page }) => {
		await new AccountMenuPage(page).entry('Set status').getByRole('link').click()
		await expect(page.getByRole('dialog', { name: 'Online status' })).toBeVisible()
	})
})
