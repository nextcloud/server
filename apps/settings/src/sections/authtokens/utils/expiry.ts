/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCanonicalLocale, n, t } from '@nextcloud/l10n'

export type ExpiryState = 'none' | 'valid' | 'soon' | 'expired'

const DAY = 24 * 60 * 60

/** Matches the first expiry notification sent by the server */
const WARNING_PERIOD = 7 * DAY

/**
 * Where a token stands against its hard expiration date
 *
 * @param maxExpires - Hard expiration date as UNIX timestamp (in seconds), if any
 * @param now - Current time as UNIX timestamp (in seconds)
 */
export function getExpiryState(maxExpires: number | null | undefined, now: number): ExpiryState {
	if (!maxExpires) {
		return 'none'
	}
	if (maxExpires <= now) {
		return 'expired'
	}
	return maxExpires - now <= WARNING_PERIOD ? 'soon' : 'valid'
}

/**
 * Seconds an option keeps a new app password working, 0 for never
 *
 * @param days - Picked lifetime in days, null for no own limit
 * @param maxLifetime - Maximum lifetime set by the admin in seconds, 0 for none
 */
function lifetimeOf(days: number | null, maxLifetime: number): number {
	return days === null ? maxLifetime : days * DAY
}

export interface ExpiryOption {
	/** Days until the app password stops working, null for no own limit */
	days: number | null
	label: string
}

/**
 * Lifetimes a user can pick for a new app password
 *
 * @param maxLifetime - Maximum lifetime set by the admin in seconds, 0 for none
 */
export function getExpiryOptions(maxLifetime: number): ExpiryOption[] {
	const presets = [30, 90, 365]
		.filter((days) => !maxLifetime || days * DAY < maxLifetime)
		// TRANSLATORS How long a new app password keeps working
		.map((days) => ({ days, label: days === 365 ? n('settings', '%n year', '%n years', 1) : n('settings', '%n day', '%n days', days) }))
	return [
		maxLifetime
			// TRANSLATORS The longest lifetime the administrator allows for an app password
			? { days: null, label: n('settings', '%n day (maximum)', '%n days (maximum)', Math.round(maxLifetime / DAY)) }
			// TRANSLATORS The app password never expires
			: { days: null, label: t('settings', 'Never') },
		...presets,
	]
}

/**
 * Sentence telling when a new app password would stop working
 *
 * @param days - Picked lifetime in days, null for no own limit
 * @param maxLifetime - Maximum lifetime set by the admin in seconds, 0 for none
 * @param now - Current time as UNIX timestamp (in seconds)
 */
export function getExpiryHint(days: number | null, maxLifetime: number, now: number): string {
	const lifetime = lifetimeOf(days, maxLifetime)
	if (!lifetime) {
		return t('settings', 'Never expires. Revoke it here when you no longer use it.')
	}
	const date = new Date((now + lifetime) * 1000).toLocaleDateString(getCanonicalLocale(), { dateStyle: 'medium' })
	// TRANSLATORS {date} is the day the app password stops working
	return t('settings', 'Expires on {date}. Apps and devices using it then have to log in again.', { date }, undefined, { escape: false })
}

/**
 * Option closest to the time a token has left, so regenerating keeps roughly the same lifetime
 *
 * @param maxExpires - Hard expiration date of the token as UNIX timestamp (in seconds), if any
 * @param maxLifetime - Maximum lifetime set by the admin in seconds, 0 for none
 * @param now - Current time as UNIX timestamp (in seconds)
 */
export function getClosestExpiryDays(maxExpires: number | null | undefined, maxLifetime: number, now: number): number | null {
	if (!maxExpires) {
		return null
	}
	const remaining = maxExpires - now
	const distance = (days: number | null) => Math.abs(lifetimeOf(days, maxLifetime) - remaining)
	return getExpiryOptions(maxLifetime)
		.map(({ days }) => days)
		.filter((days) => days !== null || maxLifetime)
		.reduce((best, days) => (distance(days) < distance(best) ? days : best))
}
