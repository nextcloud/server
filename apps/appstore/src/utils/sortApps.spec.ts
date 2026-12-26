/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IAppstoreApp } from '../apps.d.ts'

import { describe, expect, it } from 'vitest'
import { sortApps } from './sortApps.ts'

/**
 * Create a minimal app for testing
 *
 * @param data - The app data
 */
function app(data: Partial<IAppstoreApp> & { name: string, released?: string }): IAppstoreApp {
	return {
		id: data.name.toLowerCase(),
		level: 100,
		releases: data.released ? [{ version: '1.0.0', lastModified: data.released, translations: {} }] : [],
		...data,
	} as IAppstoreApp
}

const apps = [
	app({ name: 'Bravo', ratingOverall: 0.9, ratingNumOverall: 10, ratingNumRecent: 2, released: '2026-01-01T00:00:00Z' }),
	app({ name: 'alpha', ratingOverall: 0.5, ratingNumOverall: 50, ratingNumRecent: 8, released: '2025-01-01T00:00:00Z' }),
	app({ name: 'Charlie', level: 300, ratingOverall: 0.5, ratingNumOverall: 5, released: '2024-01-01T00:00:00Z' }),
	app({ name: 'Delta' }),
]

const names = (list: IAppstoreApp[]) => list.map(({ name }) => name)

describe('sortApps', () => {
	it('sorts by relevance: level, then recent ratings, then latest release', () => {
		expect(names(sortApps(apps, 'relevance'))).toEqual(['Charlie', 'alpha', 'Bravo', 'Delta'])
	})

	it('sorts by rating, then number of ratings', () => {
		expect(names(sortApps(apps, 'rating'))).toEqual(['Bravo', 'alpha', 'Charlie', 'Delta'])
	})

	it('sorts by latest release', () => {
		expect(names(sortApps(apps, 'release'))).toEqual(['Bravo', 'alpha', 'Charlie', 'Delta'])
	})

	it('sorts by name, ignoring case', () => {
		expect(names(sortApps(apps, 'name'))).toEqual(['alpha', 'Bravo', 'Charlie', 'Delta'])
	})

	it('does not change the input', () => {
		const input = [...apps]
		sortApps(input, 'name')
		expect(input).toEqual(apps)
	})
})
