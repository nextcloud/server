/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export type ExpiryState = 'none' | 'valid' | 'soon' | 'expired'

/** Matches the first expiry notification sent by the server */
const WARNING_PERIOD = 7 * 24 * 60 * 60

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
