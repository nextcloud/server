/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, test } from 'vitest'
import { getFolderOnReturn, rememberOpenedFile, takeOpenedFile } from './fileUtils.ts'

describe('restoring Files selection', () => {
	test.each([
		['/', '/Alpha/Bravo', 'Alpha'],
		['/Alpha', '/Alpha/Bravo', 'Bravo'],
		['/Alpha', '/Alpha/Bravo/Charlie', 'Bravo'],
		['/Alpha', '/Alphabet/Bravo', null],
		['/Alpha', '/Alpha', null],
		['/Alpha/Bravo', '/Alpha', null],
	])('return to %s from %s', (directory, previousDirectory, expected) => {
		expect(getFolderOnReturn(directory, previousDirectory)).toBe(expected)
	})

	test('restores a file once without removing the router history state', () => {
		const previousState = window.history.state
		try {
			window.history.replaceState({ key: 'router-key' }, '')
			rememberOpenedFile('/dav/report.pdf')

			expect(takeOpenedFile()).toBe('/dav/report.pdf')
			expect(takeOpenedFile()).toBeNull()
			expect(window.history.state).toEqual({ key: 'router-key' })
		} finally {
			window.history.replaceState(previousState, '')
		}
	})
})
