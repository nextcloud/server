/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'

import { expect } from '@playwright/test'

export class PasswordSettingsPage {
	constructor(private readonly page: Page) {}

	heading(): Locator {
		// "Passwordless Authentication" is on the same page
		return this.page.getByRole('heading', { name: 'Password', level: 2, exact: true })
	}

	async open(): Promise<void> {
		await this.page.goto('settings/user/security')
		await expect(this.heading()).toBeVisible()
	}

	editButton(): Locator {
		return this.page.getByRole('button', { name: 'Edit Change password' })
	}

	currentPasswordInput(): Locator {
		return this.page.getByLabel('Current password', { exact: true })
	}

	newPasswordInput(): Locator {
		return this.page.getByLabel('New password', { exact: true })
	}

	async enterCurrentPassword(currentPassword: string): Promise<void> {
		await this.editButton().click()
		await this.currentPasswordInput().fill(currentPassword)
		await this.currentPasswordInput().press('Enter')
	}

	async changePassword(currentPassword: string, newPassword: string): Promise<void> {
		await this.enterCurrentPassword(currentPassword)
		await this.newPasswordInput().fill(newPassword)
		await this.newPasswordInput().press('Enter')
	}
}
