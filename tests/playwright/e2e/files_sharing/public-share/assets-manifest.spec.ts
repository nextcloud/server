/*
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
	const jsDupes = assets.js.filter((url, i) => assets.js.indexOf(url) !== i)
	expect(jsDupes, `duplicate script requests: ${jsDupes.join(', ')}`).toEqual([])
	expect(assets.cspViolations, `CSP violations: ${assets.cspViolations.join(' | ')}`).toEqual([])

	expect(preloadHrefs.length).toBeGreaterThan(0)
	const scriptSrcs = new Set(await page.locator('script[type="module"][src]').evaluateAll((els) => els.map((el) => new URL((el as HTMLScriptElement).src).pathname)))
	for (const href of preloadHrefs) {
		// server-emitted preloads are relative and only target entry scripts;
		// absolute-URL chunk preloads are added at runtime by Vite's preloader
		if (!href.startsWith('/')) {
			continue
		}
		expect(href.includes('.chunk.'), `chunks must not be preloaded: ${href}`).toBe(false)
		expect(scriptSrcs.has(href.split('?')[0]), `preload target must be a loaded entry: ${href}`).toBe(true)
	}
})
