/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { validateEmail } from './validate.js'

describe('validateEmail', () => {
	it.each([
		'user@example.com',
		'first.last+tag@sub.example.co.uk',
		'user@xn--mnchen-3ya.de',
		'user@example.xn--p1ai',
		'user@my--host.example.org',
		'"quoted@user"@example.com',
		'user@[127.0.0.1]',
		'user@[IPv6:2001:db8::1]',
	])('accepts %s', (email) => {
		expect(validateEmail(email)).toBe(true)
	})

	it.each([
		'',
		'user',
		'user@',
		'@example.com',
		'user@example.',
		'user@.example.com',
		'user@example..com',
		'user@-example.com',
		'user@example-.com',
		'user@example.com\n',
		`user@${'a'.repeat(64)}.com`,
	])('rejects %j', (email) => {
		expect(validateEmail(email)).toBe(false)
	})

	it.each([
		['xn--0.', 'a@' + 'xn--0.'.repeat(15) + '!'],
		['0.', 'a@' + '0.'.repeat(30) + '!'],
	])('rejects many repetitions of %j in linear time', (_, email) => {
		const start = performance.now()
		expect(validateEmail(email)).toBe(false)
		expect(performance.now() - start).toBeLessThan(500)
	})
})
