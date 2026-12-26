/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { readFileSync } from 'node:fs'
import { expect, test } from '../../support/fixtures/files-page.ts'
import { mediaFixturePath } from '../../support/fixtures/viewer-page.ts'
import { uploadContent } from '../../support/utils/dav.ts'

test('caches preview requests but ignores preview-like query strings', async ({
	page,
	context,
	user,
	filesListPage,
}) => {
	const fileId = await uploadContent(
		page.request,
		user,
		readFileSync(mediaFixturePath('image1.jpg')),
		'image/jpeg',
		'/worker-preview.jpg',
	)
	expect(fileId).not.toBe('0')

	await filesListPage.open()
	await expect.poll(() => page.evaluate(() => {
		const scriptURL = navigator.serviceWorker.controller?.scriptURL
		return scriptURL ? new URL(scriptURL).pathname : ''
	}), { timeout: 20_000 }).toMatch(/\/apps\/files\/preview-service-worker\.js$/)

	const preview = new URL('/index.php/core/preview', page.url())
	preview.searchParams.set('fileId', fileId)
	preview.searchParams.set('x', '64')
	preview.searchParams.set('y', '64')
	preview.searchParams.set('swTest', 'preview-worker')
	const previewUrl = preview.href

	const [previewResponse, original] = await Promise.all([
		page.waitForResponse((response) => response.url() === previewUrl),
		page.evaluate(async (url) => {
			const response = await fetch(url, { cache: 'no-store' })
			return {
				status: response.status,
				contentType: response.headers.get('content-type'),
				size: (await response.arrayBuffer()).byteLength,
			}
		}, previewUrl),
	])
	expect(previewResponse.fromServiceWorker()).toBe(true)
	expect(original.status).toBe(200)
	expect(original.contentType).toMatch(/^image\//)
	expect(original.size).toBeGreaterThan(0)

	await expect.poll(() => page.evaluate(async (url) => {
		const cache = await caches.open('previews')
		return (await cache.match(url)) !== undefined
	}, previewUrl)).toBe(true)

	// This is a valid Files page URL, not a preview endpoint.
	const excludedUrl = `${page.url().split('?')[0]}?swProbe=/core/preview`
	const [excludedResponse, excludedStatus] = await Promise.all([
		page.waitForResponse((response) => response.url() === excludedUrl),
		page.evaluate(async (url) => {
			const response = await fetch(url, { cache: 'no-store' })
			return response.status
		}, excludedUrl),
	])
	expect(excludedStatus).toBe(200)
	expect(excludedResponse.fromServiceWorker()).toBe(false)
	expect(await page.evaluate(async (url) => {
		const cache = await caches.open('previews')
		return (await cache.match(url)) !== undefined
	}, excludedUrl)).toBe(false)

	// Going offline verifies that the response is reused from the worker cache.
	await context.setOffline(true)
	try {
		const cached = await page.evaluate(async (url) => {
			const response = await fetch(url, { cache: 'no-store' })
			return {
				status: response.status,
				contentType: response.headers.get('content-type'),
				size: (await response.arrayBuffer()).byteLength,
			}
		}, previewUrl)
		expect(cached).toEqual(original)
	} finally {
		await context.setOffline(false)
	}
})
