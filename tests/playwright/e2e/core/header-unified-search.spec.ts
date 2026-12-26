/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect } from '@playwright/test'
import { resolve } from 'node:path'
import { test } from '../../support/fixtures/random-user-session.ts'
import { UnifiedSearchPage } from '../../support/sections/UnifiedSearchPage.ts'
import { uploadContent } from '../../support/utils/dav.ts'

// A distinctive token so the files provider is the only thing that matches, which
// keeps the row set (and therefore the selection order) deterministic.
const TOKEN = 'kbdnav'

test.describe('Header: unified search keyboard navigation', () => {
	let fileIdsByName: Map<string, string>

	// Seed a few matching files for this test's own user, then land on the Files
	// app — a page that does not own the Ctrl+F / Ctrl+K shortcut. Read-only per
	// user, so the specs stay parallel-safe.
	test.beforeEach(async ({ page, user }) => {
		const request = page.request
		const names = [`${TOKEN}-alpha.txt`, `${TOKEN}-bravo.txt`, `${TOKEN}-charlie.txt`]
		fileIdsByName = new Map(await Promise.all(names.map(async (name) => [name, await uploadContent(request, user, 'content', 'text/plain', `/${name}`)] as const)))
		await page.goto('apps/files')
	})

	test('Ctrl+K focuses the header search input', async ({ page }) => {
		const search = new UnifiedSearchPage(page)
		await expect(search.input()).not.toBeFocused()

		await page.keyboard.press('Control+k')

		await expect(search.input()).toBeFocused()
	})

	test('Escape drops focus from the empty resting input', async ({ page }) => {
		const search = new UnifiedSearchPage(page)
		await page.keyboard.press('Control+k')
		await expect(search.input()).toBeFocused()

		// With no query the popover is closed, so the input blurs itself on Escape
		// like a native find bar (the modal only owns Escape while it is open).
		await page.keyboard.press('Escape')

		await expect(search.input()).not.toBeFocused()
	})

	test('typing auto-selects the first result', async ({ page }) => {
		const search = new UnifiedSearchPage(page)
		await search.input().fill(TOKEN)
		// A row rendering is not enough: a provider settling later re-renders the
		// list and re-establishes the selection, so read it only once it is final.
		await search.waitForSettledResults()

		const firstOption = search.options().first()
		await expect(firstOption).toBeVisible()

		// The first row is selected on render; the input names it via aria-activedescendant.
		const firstId = await firstOption.getAttribute('id')
		await expect(search.input()).toHaveAttribute('aria-activedescendant', firstId!)
	})

	test('arrow keys move the selection while focus stays in the input', async ({ page }) => {
		const search = new UnifiedSearchPage(page)
		await search.input().fill(TOKEN)
		await search.waitForSettledResults()
		// Need at least two rows to have somewhere to move to.
		await expect(search.options().nth(1)).toBeVisible()

		const firstId = await search.activeOptionId()

		await page.keyboard.press('ArrowDown')
		// Selection advanced to another row and the input never lost focus.
		await expect(search.input()).not.toHaveAttribute('aria-activedescendant', firstId)
		await expect(search.input()).toBeFocused()

		await page.keyboard.press('ArrowUp')
		await expect(search.input()).toHaveAttribute('aria-activedescendant', firstId)
		await expect(search.input()).toBeFocused()
	})

	test('Enter opens the selected result', async ({ page }) => {
		const search = new UnifiedSearchPage(page)
		await search.input().fill(TOKEN)
		// Enter activates whatever is selected *at that moment* and does nothing at
		// all when the list is mid-flight (no selection), so the search has to have
		// settled before the key is pressed.
		await search.waitForSettledResults()

		const activeId = await search.activeOptionId()
		// The row opens the file's short URL (/f/<id>), which the server redirects
		// into the Files viewer.
		const rowText = await search.option(activeId).textContent()
		const fileId = [...fileIdsByName].find(([name]) => rowText?.includes(name))?.[1]
		expect(fileId).toBeTruthy()

		// Arm the wait before the key press: the URL is only reached after a
		// server-side redirect, which outlives the default assertion timeout on a
		// loaded CI machine.
		const opened = page.waitForURL(new RegExp(`/files/${fileId}(?:[/?]|$)`), { timeout: 15_000 })
		await page.keyboard.press('Enter')
		await opened
	})

	test('result options contain no nested interactive controls', async ({ page }) => {
		const search = new UnifiedSearchPage(page)
		await search.input().fill(TOKEN)
		await search.waitForSettledResults()
		await expect(search.options().first()).toBeVisible()

		await page.addScriptTag({ path: resolve(process.cwd(), 'node_modules/axe-core/axe.min.js') })
		const violations = await page.evaluate(async () => (await (window as any).axe.run('#unified-search-results', { runOnly: ['nested-interactive'] })).violations)

		expect(violations).toEqual([])
	})

	test('Escape closes the open results popover', async ({ page }) => {
		const search = new UnifiedSearchPage(page)
		await search.input().fill(TOKEN)
		await expect(search.panel()).toBeVisible()

		await page.keyboard.press('Escape')

		await expect(search.panel()).toHaveCount(0)
	})

	test('closing a funnel-opened popover returns focus to the input', async ({ page }) => {
		const search = new UnifiedSearchPage(page)
		await page.keyboard.press('Control+k')
		await expect(search.input()).toBeFocused()

		// Reveal the filters from the pre-typing funnel, then close with Escape.
		await search.filterToggle().click()
		await expect(search.filters()).toBeVisible()

		await page.keyboard.press('Escape')

		// The trap must hand focus back to the header input, not <body>. Only a real
		// browser can prove this (jsdom focus is unreliable), so it belongs here.
		await expect(search.input()).toBeFocused()
		await expect(search.panel()).toHaveCount(0)
	})

	test('the trailing X clears a query, then dismisses the empty field', async ({ page }) => {
		const search = new UnifiedSearchPage(page)
		await search.input().fill(TOKEN)
		await expect(search.panel()).toBeVisible()

		// With a query the X clears the text and keeps focus for continued typing.
		await search.clearButton().click()
		await expect(search.input()).toHaveValue('')
		await expect(search.input()).toBeFocused()

		// Empty but still focused, the same X now dismisses: focus leaves, popover closes.
		await search.closeButton().click()
		await expect(search.input()).not.toBeFocused()
		await expect(search.panel()).toHaveCount(0)
	})

	test('"More from" opens the uncapped detail view, pages it, and Back returns to the aggregate list', async ({ page, user }) => {
		// The three files from beforeEach plus nine more give twelve matches: past the
		// aggregate cap of three (so "More from" shows) and past the ten-row first page
		// (so the detail view offers "Load more results").
		for (let i = 0; i < 9; i++) {
			await uploadContent(page.request, user, 'content', 'text/plain', `/${TOKEN}-more-${i}.txt`)
		}
		const search = new UnifiedSearchPage(page)
		await search.input().fill(TOKEN)

		// Aggregate view: capped at three rows, with the overflow control.
		await expect(search.options()).toHaveCount(3)
		await expect(search.moreFrom('Files')).toBeVisible()

		// The detail view shows the full first page (PAGE_SIZE) for that one category.
		await search.moreFrom('Files').click()
		await expect(search.detailBack()).toBeVisible()
		await expect(search.detailHeading('Files')).toBeVisible()
		await expect(search.options()).toHaveCount(10)
		await expect(search.loadMore()).toBeVisible()

		// Paging appends the next page.
		await search.loadMore().click()
		await expect(search.options()).toHaveCount(12)

		// Back returns to the capped aggregate list.
		await search.detailBack().click()
		await expect(search.moreFrom('Files')).toBeVisible()
		await expect(search.options()).toHaveCount(3)
	})

	test('the open search overlay suppresses the app keyboard shortcuts behind it', async ({ page }) => {
		const search = new UnifiedSearchPage(page)
		// `v` toggles the Files grid/list view (a useHotKey). The toggle button's name
		// flips with the mode, so use it to observe whether the shortcut fired.
		const toGrid = page.getByRole('button', { name: 'Switch to grid view' })
		const toList = page.getByRole('button', { name: 'Switch to list view' })

		// It fires on the bare page: list -> grid -> list.
		await expect(toGrid).toBeVisible()
		await page.keyboard.press('v')
		await expect(toList).toBeVisible()
		await page.keyboard.press('v')
		await expect(toGrid).toBeVisible()

		// Open the search and move focus onto a result, off the input (where the app's
		// `v` would otherwise fire). The scrim's `modal-mask` makes useHotKey suppress
		// background shortcuts, the same guard that stops arrow keys driving the file
		// list behind the overlay.
		await search.input().fill(TOKEN)
		await expect(search.options().first()).toBeVisible()
		await page.keyboard.press('Tab')
		await expect(search.input()).not.toBeFocused()

		await page.keyboard.press('v')
		// The view did not toggle: the shortcut was suppressed while the overlay was open.
		await expect(toGrid).toBeVisible()
	})
})
