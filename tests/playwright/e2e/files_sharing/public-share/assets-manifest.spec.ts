/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect } from '@playwright/test'
import { test } from '../../../support/fixtures/public-share-page.ts'
import { uploadContent } from '../../../support/utils/dav.ts'
import { createLinkShare } from '../../../support/utils/sharing.ts'

interface AssetRequests {
	css: string[]
	js: string[]
	cspViolations: string[]
}

test('assets manifest: public share loads assets without duplicates or CSP violations', async ({ page, user, ownerRequest, publicShare }) => {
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
		// only violations caused by manifest-emitted assets (modulepreload / dist chunks)
		if (msg.type() === 'error' && /content security policy/i.test(msg.text()) && /modulepreload|dist\/.*\.mjs/i.test(msg.text())) {
			assets.cspViolations.push(msg.text())
		}
	})

	await uploadContent(ownerRequest, user, 'content', 'text/plain', '/manifest-share-test.txt')
	const share = await createLinkShare(ownerRequest, '/manifest-share-test.txt')
	await publicShare.open(share.url)

	const preloadHrefs = await page.locator('link[rel="modulepreload"]').evaluateAll((els) => els.map((el) => el.getAttribute('href') ?? ''))
	await page.waitForLoadState('networkidle')

	const cssDupes = assets.css.filter((url, i) => assets.css.indexOf(url) !== i)
	expect(cssDupes, `duplicate stylesheet requests: ${cssDupes.join(', ')}`).toEqual([])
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
})
