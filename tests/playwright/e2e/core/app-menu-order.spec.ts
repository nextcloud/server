/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect } from '@playwright/test'
import { test } from '../../support/fixtures/random-user-session.ts'
import { NavigationHeaderPage } from '../../support/sections/NavigationHeaderPage.ts'

test.describe('Header: App menu order', () => {
	test('shows an edit button', async ({ page }) => {
		await page.goto('/')
		const navigationHeader = new NavigationHeaderPage(page)

		await navigationHeader.openMenu()

		await expect(navigationHeader.editAppOrderButton()).toBeVisible()
		await expect(navigationHeader.saveAppOrderButton()).toHaveCount(0)
		await expect(navigationHeader.cancelAppOrderButton()).toHaveCount(0)
		await expect(navigationHeader.resetAppOrderButton()).toHaveCount(0)
	})

	test('shows Save and Cancel after the edit button is pressed', async ({ page }) => {
		await page.goto('/')
		const navigationHeader = new NavigationHeaderPage(page)

		await navigationHeader.openMenu()
		await navigationHeader.editAppOrderButton().click()

		await expect(navigationHeader.saveAppOrderButton()).toBeVisible()
		await expect(navigationHeader.cancelAppOrderButton()).toBeVisible()
		await expect(navigationHeader.resetAppOrderButton()).toBeVisible()
		await expect(navigationHeader.editAppOrderButton()).toHaveCount(0)
	})

	test('makes the app menu draggable while editing', async ({ page }) => {
		await page.goto('/')
		const navigationHeader = new NavigationHeaderPage(page)

		await navigationHeader.openMenu()
		expect(await navigationHeader.isAppMenuDraggable()).toBe(false)

		await navigationHeader.editAppOrderButton().click()

		await expect.poll(() => navigationHeader.isAppMenuDraggable()).toBe(true)
	})

	test('keeps a moved app in place after saving and reloading', async ({ page }) => {
		await page.goto('/')
		const navigationHeader = new NavigationHeaderPage(page)

		await navigationHeader.openMenu()
		const orderBefore = await navigationHeader.appNames()
		const filesIndex = orderBefore.indexOf('Files')
		expect(filesIndex).toBeGreaterThan(0)

		await navigationHeader.editAppOrderButton().click()
		await navigationHeader.moveAppBefore('Files')
		await navigationHeader.saveAppOrderButton().click()

		// Edit mode ends only after the order has been stored.
		await expect(navigationHeader.editAppOrderButton()).toBeVisible()

		const expectedOrder = [...orderBefore]
		const movedApp = expectedOrder[filesIndex]
		expectedOrder.splice(filesIndex, 1)
		expectedOrder.splice(filesIndex - 1, 0, movedApp)

		await expect.poll(() => navigationHeader.appNames()).toEqual(expectedOrder)

		await page.reload()
		await navigationHeader.openMenu()
		await expect.poll(() => navigationHeader.appNames()).toEqual(expectedOrder)
	})
})
