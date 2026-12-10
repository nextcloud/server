/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { getClosestExpiryDays, getExpiryHint, getExpiryOptions, getExpiryState } from './expiry.ts'

const now = 1_800_000_000
const day = 24 * 60 * 60

describe('getExpiryState', () => {
	it.each([
		['no hard expiration', null, 'none'],
		['no hard expiration stored as 0', 0, 'none'],
		['more than a week left', now + 8 * day, 'valid'],
		['exactly a week left', now + 7 * day, 'soon'],
		['a few hours left', now + 3600, 'soon'],
		['expires right now', now, 'expired'],
		['expired yesterday', now - day, 'expired'],
	])('%s', (_, maxExpires, expected) => {
		expect(getExpiryState(maxExpires, now)).toBe(expected)
	})
})

describe('getExpiryOptions', () => {
	const labels = (maxLifetime: number) => getExpiryOptions(maxLifetime).map(({ label }) => label)

	it('offers never and all presets without a maximum', () => {
		expect(labels(0)).toEqual(['Never', '30 days', '90 days', '1 year'])
	})

	it('offers only shorter presets under a maximum, which replaces never', () => {
		expect(labels(90 * day)).toEqual(['90 days (maximum)', '30 days'])
		expect(getExpiryOptions(90 * day)[0]!.days).toBeNull()
	})
})

describe('getExpiryHint', () => {
	it('says so when the password never expires', () => {
		expect(getExpiryHint(null, 0, now)).toBe('Never expires. Revoke it here when you no longer use it.')
	})

	it('names the date of the picked lifetime', () => {
		expect(getExpiryHint(30, 0, now)).toMatch(/^Expires on .+\. Apps and devices using it then have to log in again\.$/)
	})

	it('names the date of the maximum when nothing shorter is picked', () => {
		expect(getExpiryHint(null, 90 * day, now)).toBe(getExpiryHint(90, 0, now))
	})
})

describe('getClosestExpiryDays', () => {
	it('keeps no limit for a password that never expires', () => {
		expect(getClosestExpiryDays(null, 0, now)).toBeNull()
	})

	it.each([
		[25, 30],
		[80, 90],
		[300, 365],
		[-2, 30],
	])('picks the closest preset for %i days left', (daysLeft, expected) => {
		expect(getClosestExpiryDays(now + daysLeft * day, 0, now)).toBe(expected)
	})

	it('picks the maximum when it is closest', () => {
		expect(getClosestExpiryDays(now + 85 * day, 90 * day, now)).toBeNull()
	})
})
