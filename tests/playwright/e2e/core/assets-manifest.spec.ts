/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { expect } from '@playwright/test'
import { test } from '../../support/fixtures/random-user-session.ts'
import { uploadContent } from '../../support/utils/dav.ts'

interface AssetRequests {
	css: string[]
	js: string[]
	cspViolations: string[]
}

function watchAssets(page: Page): AssetRequests {
	const assets: AssetRequests = { css: [], js: [], cspViolations: [] }
	page.on('response', (response) => {
		const url = response.url()
		if (url.includes('.css')) {
			assets.css.push(url)
		} else if (/\.m?js(\?|$)/.test(url)) {
			assets.js.push(url)
		}
	})
	page.on('console', (msg) => {
		// only violations caused by manifest-emitted assets (modulepreload / dist chunks);
		// e.g. the preview service worker registration is blocked by CSP in the e2e setup already
		if (msg.type() === 'error' && /content security policy/i.test(msg.text()) && /modulepreload|dist\/.*\.mjs/i.test(msg.text())) {
			assets.cspViolations.push(msg.text())
		}
	})
	return assets
}

/**
 * Navigate, collect preloads from the initial HTML (Vite's runtime preloader may
 * add more modulepreload links for dynamically imported chunks later), then wait
 * for network idle and assert on duplicates, CSP and preload shape.
 */
async function checkAssets(page: Page, assets: AssetRequests) {
	const preloadHrefs = await page.locator('link[rel="modulepreload"]').evaluateAll((els) => els.map((el) => el.getAttribute('href') ?? ''))
	await page.waitForLoadState('networkidle')

	const cssDupes = assets.css.filter((url, i) => assets.css.indexOf(url) !== i)
	expect(cssDupes, `duplicate stylesheet requests: ${cssDupes.join(', ')}`).toEqual([])
	// the manifest css of entry closures must actually be requested (chunk css, not only entry css)
	expect(assets.css.some((url) => /\.chunk\.css/.test(url)), 'expected at least one chunk stylesheet from the manifest closure').toBe(true)
	// a preload URL that differs from the URL a module is imported with makes it load twice
	const jsPaths = assets.js.map((url) => new URL(url).pathname)
	const jsDupes = jsPaths.filter((path, i) => jsPaths.indexOf(path) !== i)
	expect(jsDupes, `duplicate script requests: ${jsDupes.join(', ')}`).toEqual([])
	expect(assets.cspViolations, `CSP violations: ${assets.cspViolations.join(' | ')}`).toEqual([])

	// the server preloads the first-level imports of the page's entry scripts, but not the scripts themselves
	expect(preloadHrefs.some((href) => href.includes('.chunk.')), 'expected chunk preloads').toBe(true)
	const scriptSrcs = new Set(await page.locator('script[type="module"][src]').evaluateAll((els) => els.map((el) => new URL((el as HTMLScriptElement).src).pathname)))
	for (const href of preloadHrefs) {
		// server-emitted preloads are relative, absolute-URL preloads are added at runtime by Vite's preloader
		if (!href.startsWith('/')) {
			continue
		}
		expect(scriptSrcs.has(href.split('?')[0]), `page scripts must not be preloaded: ${href}`).toBe(false)
	}
}

async function gotoAndCheck(page: Page, url: string, assets: AssetRequests) {
	await page.goto(url, { waitUntil: 'domcontentloaded' })
	await checkAssets(page, assets)
}

test.describe('Assets manifest loading', () => {
	test('files app loads assets without duplicates or CSP violations', async ({ page, user }) => {
		const assets = watchAssets(page)
		await uploadContent(page.request, user, 'content', 'text/plain', '/manifest-test.txt')
		await gotoAndCheck(page, 'apps/files', assets)
	})

	test('login page loads assets without duplicates or CSP violations', async ({ page }) => {
		const assets = watchAssets(page)
		await gotoAndCheck(page, 'login', assets)
	})

	test('settings page loads assets without duplicates or CSP violations', async ({ page }) => {
		const assets = watchAssets(page)
		await gotoAndCheck(page, 'settings/user', assets)
	})
})
