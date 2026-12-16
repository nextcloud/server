/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { getExpiryState } from './expiry.ts'

const now = 1_800_000_000
const day = 24 * 60 * 60

describe('getExpiryState', () => {
	it.each([
		['no hard expiration', null, 'none'],
		['more than a week left', now + 8 * day, 'valid'],
		['exactly a week left', now + 7 * day, 'soon'],
		['expires right now', now, 'expired'],
	])('%s', (_, maxExpires, expected) => {
		expect(getExpiryState(maxExpires, now)).toBe(expected)
	})
})
