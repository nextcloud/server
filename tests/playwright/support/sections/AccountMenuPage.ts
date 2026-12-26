/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'

/**
 * The "Settings menu" (account / user menu) in the Nextcloud header bar.
 * Rendered by AccountMenu.vue using NcHeaderMenu (id="user-menu", is-nav).
 *
 * Each entry is a NcListItem rendered as an <li> inside
 * <ul class="account-menu__list">.  The entry names ("View profile",
 * "Log out", …) are visible text inside those items.
 */
export class AccountMenuPage {
	constructor(private readonly page: Page) {}

	private trigger(): Locator {
		return this.page.getByRole('button', { name: 'Settings menu' })
	}

	private panel(): Locator {
		return this.page.locator('#header-menu-user-menu')
	}

	async open(): Promise<void> {
		const isOpen = await this.trigger().getAttribute('aria-expanded') === 'true'
		if (!isOpen) {
			await this.trigger().click()
		}
		await this.panel().waitFor({ state: 'visible' })
	}

	entries(): Locator {
		// Apps like user_status mount their entry in a `display: contents` wrapper
		return this.panel()
			.locator('ul.account-menu__list > li, ul.account-menu__list > div > li')
	}

	qrCodeButton(): Locator {
		return this.panel().getByRole('button', { name: 'Show QR code for mobile app login' })
	}

	/**
	 * A single entry matched by visible text.
	 */
	entry(name: string): Locator {
		return this.entries().filter({ hasText: name })
	}
}
