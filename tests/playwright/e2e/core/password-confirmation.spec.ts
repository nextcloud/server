/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect } from '@playwright/test'
import { test } from '../../support/fixtures/random-user-session.ts'
import { AccountMenuPage } from '../../support/sections/AccountMenuPage.ts'
import { awaitPasswordGuardedRequest } from '../../support/utils/password-confirmation.ts'

test.describe('core: Password confirmation handler', () => {
	test('answers a strict confirmation once while its request is slow', async ({ page }) => {
		let passwordEntries = 0
		await page.exposeFunction('onPasswordEntered', () => passwordEntries++)

		await page.goto('/')
		await page.evaluate(() => {
			const { onPasswordEntered } = window as unknown as { onPasswordEntered: () => void }
			document.addEventListener('input', (event) => {
				if ((event.target as Element).matches('input[type="password"]')) {
					onPasswordEntered()
				}
			})
		})

		// a strict confirmation stays open until the guarded request returns,
		// here longer than the default expect timeout
		await page.route('**/settings/personal/authtokens', async (route) => {
			await new Promise((resolve) => setTimeout(resolve, 6_000))
			await route.continue()
		})

		const accountMenu = new AccountMenuPage(page)
		await accountMenu.open()
		const created = page.waitForResponse((r) => r.request().method() === 'POST'
			&& r.url().includes('/settings/personal/authtokens')
			&& r.ok())
		await accountMenu.qrCodeButton().click()
		await awaitPasswordGuardedRequest(page, created)

		expect(passwordEntries).toBe(1)
		await expect(page.getByRole('dialog', { name: 'Scan QR code to log in' })).toBeVisible()
	})
})
