/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'

import { expect } from '@playwright/test'

/**
 * The left-hand files navigation (the view list: All files, Favorites, Recent, …).
 * Distinct from {@link NavigationHeaderPage}, which models the top app bar.
 */
export class FilesNavigationPage {
	constructor(private readonly page: Page) {}

	/** The left-hand "Files" navigation region. */
	navigation(): Locator {
		return this.page.getByRole('navigation', { name: 'Files' })
	}

	/** The search/filter input in the navigation. */
	searchInput(): Locator {
		return this.navigation().getByRole('searchbox')
	}

	searchClearButton(): Locator {
		return this.navigation().getByRole('button', { name: /clear search/i })
	}

	/** Switch the search scope to "everywhere" (global search) via the scope menu. */
	async searchEverywhere(): Promise<void> {
		await this.navigation().getByRole('button', { name: /search scope options/i }).click()
		const menu = this.page.getByRole('menu', { name: /search scope options/i })
		await menu.getByRole('menuitem', { name: /search everywhere/i }).click()
	}

	/**
	 * A navigation entry, e.g. the "favorites" view.
	 * Uses the product-owned data-cy attribute set on NcAppNavigationItem.
	 */
	getNavigationItem(viewId: string): Locator {
		return this.page.locator(`[data-cy-files-navigation-item="${viewId}"]`)
	}

	/**
	 * Expand a collapsible navigation view to reveal its child entries.
	 * Collapsed children are `display: none`, so they must be expanded to be visible.
	 * "Open menu" is the accessible name of NcAppNavigationItem's collapse toggle.
	 */
	async expandNavigationItem(viewId: string): Promise<void> {
		await this.getNavigationItem(viewId)
			.getByRole('button', { name: 'Open menu' })
			.click()
	}

	/**
	 * A navigation entry addressed by its visible name, e.g. "Shared by link".
	 *
	 * @param name - The name of the view as shown in the navigation
	 */
	getNavigationEntry(name: string): Locator {
		return this.navigation().getByRole('link', { name, exact: true })
	}

	/**
	 * The list item wrapping a navigation entry - it also contains the entry's
	 * collapse toggle and, once expanded, its child entries.
	 *
	 * @param name - The name of the view as shown in the navigation
	 */
	getNavigationEntryItem(name: string): Locator {
		return this.navigation()
			.getByRole('listitem')
			.filter({ has: this.page.getByRole('link', { name, exact: true }) })
			.first()
	}

	/**
	 * Expand a collapsible navigation entry by name to reveal its child entries.
	 *
	 * @param name - The name of the view as shown in the navigation
	 */
	async expandNavigationEntry(name: string): Promise<void> {
		const item = this.getNavigationEntryItem(name)
		await expect(item).toBeVisible()

		await expect(async () => {
			const toggle = item.getByRole('button', { name: 'Open menu' })
			if (await toggle.isVisible()) {
				await toggle.click()
			}
			await expect(item.getByRole('button', { name: 'Collapse menu' })).toBeVisible()
		}).toPass()
	}

	/** The "Files settings" dialog opened from the navigation footer. */
	settingsDialog(): Locator {
		return this.page.getByRole('dialog', { name: 'Files settings' })
	}

	/** Open the "Files settings" dialog and return its locator. */
	async openSettings(): Promise<Locator> {
		await this.page.getByRole('link', { name: 'Files settings' }).click()
		const dialog = this.settingsDialog()
		await dialog.waitFor({ state: 'visible' })
		return dialog
	}

	async closeSettings(): Promise<void> {
		const dialog = this.settingsDialog()
		await dialog.getByRole('button', { name: 'Close' }).click()
		// The dialog is hidden at once but only reports being closed 300ms later, so wait
		// until it is removed. Opening it again before that would be ignored.
		await dialog.waitFor({ state: 'detached' })
	}

	/**
	 * Toggle "Show hidden files" in the Files settings dialog, then close it.
	 * Opens the dialog itself, so call from any files view.
	 */
	async setShowHiddenFiles(show: boolean): Promise<void> {
		const dialog = await this.openSettings()
		const toggle = dialog.getByRole('switch', { name: /show hidden files/i })
		await toggle.scrollIntoViewIfNeeded()
		if (show) {
			await toggle.check({ force: true })
		} else {
			await toggle.uncheck({ force: true })
		}
		await this.closeSettings()
	}
}
