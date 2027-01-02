/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const axios = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: axios }))

describe('Maintenance page', () => {
	beforeEach(() => {
		vi.useFakeTimers()
		vi.resetModules()
		vi.resetAllMocks()
	})

	afterEach(() => {
		vi.useRealTimers()
	})

	it.each([
		['maintenance mode is still active', () => Promise.resolve({ data: { maintenance: true } })],
		['the status request fails', () => Promise.reject(new Error('Request failed with status code 503'))],
	])('checks the status again if %s', async (_, response) => {
		axios.get.mockImplementation(response)

		await import('../maintenance.ts')
		await vi.advanceTimersByTimeAsync(0)
		expect(axios.get).toHaveBeenCalledTimes(1)

		await vi.advanceTimersByTimeAsync(20 * 1000)
		expect(axios.get).toHaveBeenCalledTimes(2)
	})
})
