/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { User } from '@nextcloud/e2e-test-server'
import type { Page } from '@playwright/test'

import { runOcc } from '@nextcloud/e2e-test-server/docker'
import { createRandomUser } from '@nextcloud/e2e-test-server/playwright'
import { expect } from '@playwright/test'
import { test as adminUserTest } from '../../support/fixtures/admin-with-user.ts'
import { SettingsUsersPage } from '../../support/sections/SettingsUsersPage.ts'
import { getToast } from '../../support/utils/toast.ts'

const test = adminUserTest.extend<{ manager: User }>({
	manager: async ({}, use) => {
		const manager = await createRandomUser()
		await use(manager)
		await runOcc(['user:delete', manager.userId]).catch(() => {})
	},
})

/**
 * Read an account through the OCS API (the page shares the admin auth cookies)
 *
 * @param page The page
 * @param userId The account to read
 */
async function getAccount(page: Page, userId: string) {
	const response = await page.request.get(
		`/ocs/v2.php/cloud/users/${userId}`,
		{ headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' } },
	)
	return (await response.json())?.ocs?.data
}

test.describe('Settings: User Manager Management', () => {
	test('can assign a report through the edit dialog of the manager', async ({ page, user, manager }) => {
		const settingsPage = new SettingsUsersPage(page)
		await settingsPage.open()

		await settingsPage.openEditDialog(manager.userId)
		const dialog = settingsPage.editUserDialog()

		const reportsCombobox = dialog.getByRole('combobox', { name: 'Manager of' })
		await reportsCombobox.fill(user.userId)
		await page.getByRole('option', { name: user.userId }).click()

		await settingsPage.saveEditDialog()

		await expect(getToast(page, /Account updated/i)).toBeVisible()
		expect((await getAccount(page, user.userId))?.manager).toBe(manager.userId)
	})

	test('can remove a report through the edit dialog of the manager', async ({ page, user, manager }) => {
		await runOcc(['user:setting', user.userId, 'settings', 'manager', `["${manager.userId}"]`])

		const settingsPage = new SettingsUsersPage(page)
		await settingsPage.open()

		await settingsPage.openEditDialog(manager.userId)
		const dialog = settingsPage.editUserDialog()

		// Shows up once the current reports are loaded
		await dialog.getByRole('button', { name: new RegExp(`Deselect ${user.userId}`) }).click()

		await settingsPage.saveEditDialog()

		await expect(getToast(page, /Account updated/i)).toBeVisible()
		expect((await getAccount(page, user.userId))?.manager).toBeFalsy()
	})

	test('can add a team through the edit dialog', async ({ page, user }) => {
		const settingsPage = new SettingsUsersPage(page)
		await settingsPage.open()

		await settingsPage.openEditDialog(user.userId)
		const dialog = settingsPage.editUserDialog()

		const teamsCombobox = dialog.getByRole('combobox', { name: 'Teams' })
		await teamsCombobox.fill('Files team')
		await teamsCombobox.press('Enter')

		await settingsPage.saveEditDialog()

		await expect(getToast(page, /Account updated/i)).toBeVisible()
		expect((await getAccount(page, user.userId))?.teams).toEqual(['Files team'])
	})
})
