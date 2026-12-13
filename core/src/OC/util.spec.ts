/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { setLanguage, setLocale } from '@nextcloud/l10n'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import Util from './util.js'

// 2026-03-04 15:06:07 UTC
const timestamp = Date.UTC(2026, 2, 4, 15, 6, 7)

beforeEach(() => {
	setLocale('en_US')
	setLanguage('en')
})

describe('OC.Util.formatDate', () => {
	it('defaults to the localized date and time', () => {
		// @ts-expect-error testing the default behavior of formatDate without a format string
		expect(Util.formatDate(timestamp)).toBe(new Intl.DateTimeFormat('en-US', { dateStyle: 'long', timeStyle: 'short' }).format(timestamp))
	})

	it('formats localized tokens with the user locale', () => {
		setLocale('de_DE')
		expect(Util.formatDate(timestamp, 'L LT')).toBe('04.03.2026 15:06')
		expect(Util.formatDate(timestamp, 'LL')).toBe('4. März 2026')
	})

	it('formats numeric tokens', () => {
		expect(Util.formatDate(timestamp, 'YYYY-MM-DD HH:mm:ss')).toBe('2026-03-04 15:06:07')
		expect(Util.formatDate(timestamp, 'YY/M/D H:m:s')).toBe('26/3/4 15:6:7')
		expect(Util.formatDate(timestamp, 'hh h d X x')).toBe(`03 3 3 ${timestamp / 1000} ${timestamp}`)
		expect(Util.formatDate(timestamp, 'Z ZZ')).toBe('+00:00 +0000')
	})

	it('formats name tokens with the user locale', () => {
		expect(Util.formatDate(timestamp, 'dddd, MMMM h A')).toBe('Wednesday, March 3 PM')
		expect(Util.formatDate(timestamp, 'ddd MMM a')).toBe('Wed Mar pm')
		setLocale('de_DE')
		expect(Util.formatDate(timestamp, 'dddd, MMMM')).toBe('Mittwoch, März')
	})

	it('keeps escaped text and unknown characters', () => {
		expect(Util.formatDate(timestamp, '[Today is] dddd [at] HH:mm!')).toBe('Today is Wednesday at 15:06!')
	})

	it('accepts date strings', () => {
		expect(Util.formatDate('2026-03-04T15:06:07Z', 'YYYY-MM-DD')).toBe('2026-03-04')
	})
})

describe('OC.Util.relativeModifiedDate', () => {
	beforeEach(() => {
		vi.useFakeTimers()
		vi.setSystemTime(timestamp)
		vi.stubGlobal('t', (app: string, text: string) => text)
	})

	afterEach(() => {
		vi.useRealTimers()
		vi.unstubAllGlobals()
	})

	it('shows "seconds ago" for the last 45 seconds', () => {
		expect(Util.relativeModifiedDate(timestamp - 30 * 1000)).toBe('seconds ago')
	})

	it('formats older timestamps relative to now', () => {
		expect(Util.relativeModifiedDate(timestamp - 5 * 60 * 1000)).toBe('5 minutes ago')
		expect(Util.relativeModifiedDate(timestamp - 2 * 24 * 60 * 60 * 1000)).toBe('2 days ago')
	})

	it('formats future timestamps relative to now', () => {
		expect(Util.relativeModifiedDate(timestamp + 3 * 60 * 60 * 1000)).toBe('in 3 hours')
	})

	it('uses the user language', () => {
		setLanguage('de')
		expect(Util.relativeModifiedDate(timestamp - 5 * 60 * 1000)).toBe('vor 5 Minuten')
	})
})
