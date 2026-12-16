/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { User } from '@nextcloud/e2e-test-server'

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

test.describe('Settings: User Manager Management', () => {
	test('can assign a manager through the edit dialog', async ({ page, user, manager }) => {
		const settingsPage = new SettingsUsersPage(page)
		await settingsPage.open()

		await settingsPage.openEditDialog(user.userId)
		const dialog = settingsPage.editUserDialog()

		const managerCombobox = dialog.getByRole('combobox', { name: /Manager/i })
		await managerCombobox.fill(manager.userId)
		await page.getByRole('option', { name: manager.userId }).click()

		await settingsPage.saveEditDialog()

		await expect(getToast(page, /Account updated/i)).toBeVisible()

		// Verify via OCS API (page shares admin auth cookies)
		const response = await page.request.get(
			`/ocs/v2.php/cloud/users/${user.userId}`,
			{ headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' } },
		)
		const data = await response.json()
		expect(data?.ocs?.data?.manager).toBe(manager.userId)
	})

	test('can remove a manager through the edit dialog', async ({ page, user, manager }) => {
		// Set manager via OCC first
		await runOcc([
			'user:setting',
			user.userId,
			'settings',
			'manager',
			`["${manager.userId}"]`,
		])

		const settingsPage = new SettingsUsersPage(page)
		await settingsPage.open()

		await settingsPage.openEditDialog(user.userId)
		const dialog = settingsPage.editUserDialog()

		// Clear the currently-set manager using the NcSelect's clear button
		await dialog.getByRole('button', { name: /Clear Selected/i }).click()

		await settingsPage.saveEditDialog()

		await expect(getToast(page, /Account updated/i)).toBeVisible()

		// Verify backend: manager must be empty
		const response = await page.request.get(
			`/ocs/v2.php/cloud/users/${user.userId}`,
			{ headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' } },
		)
		const data = await response.json()
		expect(data?.ocs?.data?.manager).toBeFalsy()
	})

	test('the lead of a department becomes the manager of its members', async ({ page, playwright, baseURL, user, manager }) => {
		// send: 'always', the OCS API does not issue a Basic auth challenge
		const adminRequest = await playwright.request.newContext({
			baseURL,
			httpCredentials: { username: 'admin', password: 'admin', send: 'always' },
		})
		await adminRequest.patch(`/ocs/v2.php/cloud/users/${manager.userId}`, {
			headers: { 'OCS-APIRequest': 'true' },
			data: { managedDepartments: [['QA department', 'Release team']] },
		})
		await adminRequest.dispose()

		const settingsPage = new SettingsUsersPage(page)
		await settingsPage.open()

		await settingsPage.openEditDialog(user.userId)
		const dialog = settingsPage.editUserDialog()

		const departments = dialog.getByRole('combobox', { name: 'Departments' })
		await departments.fill('Release')
		// The option has no accessible name of its own, NcSelect puts it on an inner element
		await page.getByRole('option').filter({ hasText: 'Release team' }).click()

		await settingsPage.saveEditDialog()

		await expect(getToast(page, /Account updated/i)).toBeVisible()
		const response = await page.request.get(
			`/ocs/v2.php/cloud/users/${user.userId}`,
			{ headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' } },
		)
		const data = (await response.json())?.ocs?.data
		expect(data?.departments).toEqual([['QA department', 'Release team']])
		expect(data?.manager).toBe(manager.userId)
	})
})
