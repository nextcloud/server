/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IAppstoreApp, IAppstoreExApp } from '../apps.d.ts'

type App = IAppstoreApp | IAppstoreExApp

export type AppSortOrder = 'relevance' | 'rating' | 'release' | 'name'

export const APP_SORT_ORDERS: readonly AppSortOrder[] = ['relevance', 'rating', 'release', 'name']

/**
 * Get the time of the latest release of an app, 0 if unknown
 *
 * @param app - The app
 */
function latestRelease(app: App): number {
	return Date.parse(app.releases?.[0]?.lastModified ?? '') || 0
}

const comparators: Record<AppSortOrder, (a: App, b: App) => number> = {
	// Like "Relevance" on apps.nextcloud.com: supported and featured apps first
	relevance: (a, b) => (b.level ?? 0) - (a.level ?? 0)
		|| (b.ratingNumRecent ?? 0) - (a.ratingNumRecent ?? 0)
		|| latestRelease(b) - latestRelease(a),
	rating: (a, b) => (b.ratingOverall ?? 0) - (a.ratingOverall ?? 0)
		|| (b.ratingNumOverall ?? 0) - (a.ratingNumOverall ?? 0),
	release: (a, b) => latestRelease(b) - latestRelease(a),
	name: () => 0,
}

/**
 * Sort apps by the given order, apps with equal rank are sorted by name
 *
 * @param apps - The apps to sort
 * @param order - The sort order
 */
export function sortApps<T extends App>(apps: T[], order: AppSortOrder): T[] {
	return apps.toSorted((a, b) => comparators[order](a, b) || a.name.localeCompare(b.name))
}
