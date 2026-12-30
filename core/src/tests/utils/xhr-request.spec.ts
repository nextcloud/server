/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { interceptRequests } from '../../utils/xhr-request.js'

describe('interceptRequests: fetch', () => {
	const originalOpen = XMLHttpRequest.prototype.open
	const fetchMock = vi.fn()
	const url = `${window.location.origin}/ocs/v2.php/test`

	/** The request as sent by the browser: headers of the options replace the ones of a Request object */
	const getSentRequest = () => {
		const [resource, options] = fetchMock.mock.calls[0]!
		return new Request(resource, options)
	}

	beforeEach(() => {
		window._oc_webroot = ''
		fetchMock.mockReset().mockResolvedValue(new Response())
		vi.stubGlobal('fetch', fetchMock)
		interceptRequests()
	})

	afterEach(() => {
		XMLHttpRequest.prototype.open = originalOpen
		vi.unstubAllGlobals()
	})

	it('adds the header to a request without options', async () => {
		await window.fetch(url)

		expect(getSentRequest().headers.get('X-Requested-With')).toBe('XMLHttpRequest')
	})

	it('keeps the headers of the options', async () => {
		await window.fetch(url, { headers: { requesttoken: 'token' } })

		expect(getSentRequest().headers.get('requesttoken')).toBe('token')
		expect(getSentRequest().headers.get('X-Requested-With')).toBe('XMLHttpRequest')
	})

	it.each([
		['without options', undefined],
		['with options', { keepalive: true }],
	])('keeps the headers of a Request object %s', async (_, options) => {
		await window.fetch(new Request(url, { method: 'DELETE', headers: { requesttoken: 'token' } }), options)

		expect(getSentRequest().method).toBe('DELETE')
		expect(getSentRequest().headers.get('requesttoken')).toBe('token')
		expect(getSentRequest().headers.get('X-Requested-With')).toBe('XMLHttpRequest')
	})
})
