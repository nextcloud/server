/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'

export class NavigationHeaderPage {
	constructor(private readonly page: Page) {}

	private get header(): Locator {
		return this.page.locator('header#header')
	}

	logo(): Locator {
		return this.header.locator('#nextcloud')
	}

	navigation(): Locator {
		return this.header.getByRole('navigation', { name: 'Applications' })
	}

	private waffleButton(): Locator {
		return this.navigation().locator('.app-menu__waffle')
	}

	/**
	 * Open the waffle launcher popover.
	 * The app entries only exist in the DOM while the popover is open.
	 */
	async openMenu(): Promise<void> {
		const isOpen = await this.waffleButton().getAttribute('aria-expanded') === 'true'
		if (!isOpen) {
			await this.waffleButton().click()
		}
		await this.popover().waitFor({ state: 'visible' })
	}

	popover(): Locator {
		return this.page.locator('[role="menu"][aria-label="Apps"]')
	}

	/**
	 * Returns navigation entries from the waffle popover.
	 * Call {@link openMenu} first — entries are only in the DOM while the popover is open.
	 */
	navigationEntries(): Locator {
		return this.popover().getByRole('menuitem')
	}

	editAppOrderButton(): Locator {
		return this.popover().getByRole('button', { name: 'Edit app order' })
	}

	saveAppOrderButton(): Locator {
		return this.popover().getByRole('button', { name: 'Save' })
	}

	cancelAppOrderButton(): Locator {
		return this.popover().getByRole('button', { name: 'Cancel' })
	}

	resetAppOrderButton(): Locator {
		return this.popover().getByRole('button', { name: 'Reset default app order' })
	}

	/**
	 * App names in the waffle grid, from start to end.
	 * Call {@link openMenu} first — the grid is only in the DOM while the popover is open.
	 */
	async appNames(): Promise<string[]> {
		const labels = this.popover().locator('.app-menu__grid .app-item__label')
		return (await labels.allInnerTexts()).map((name) => name.replace(/\s+/g, ' ').trim())
	}

	appItem(name: string): Locator {
		return this.popover().locator('.app-menu__grid').getByRole('menuitem', { name, exact: true })
	}

	/**
	 * Move one tile toward the start of the order.
	 * The app menu must already be in edit mode.
	 *
	 * @param name - App to move
	 */
	async moveAppBefore(name: string): Promise<void> {
		await this.appItem(name).click()
		await this.page.getByRole('menu', { name: `Reorder ${name}` }).getByRole('menuitem', { name: 'Move before' }).click()
	}

	/**
	 * True while edit mode has enabled dragging on the app grid.
	 * Sortable keeps `disabled` set until the edit button is pressed.
	 */
	async isAppMenuDraggable(): Promise<boolean> {
		return this.page.evaluate(() => {
			const grid = document.querySelector('.app-menu__grid')
			if (!grid) {
				return false
			}
			const sortableKey = Object.keys(grid).find((key) => key.startsWith('Sortable'))
			if (!sortableKey) {
				return false
			}
			const sortable = (grid as unknown as Record<string, { option?: (name: string) => unknown }>)[sortableKey]
			return sortable.option?.('disabled') === false
		})
	}
}
