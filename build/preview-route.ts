/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Used by vite.config.ts; extracted to enable testing.
// Keep self-contained: Workbox serializes this function into the worker.
//
// Match preview endpoints regardless of installation path.
// Covered: core, references, trash and versions.
// Photos has its own worker; dedicated public-share preview routes are excluded.
export function isPreviewRequest({ url, sameOrigin }: { url: URL, sameOrigin: boolean }): boolean {
	return sameOrigin
		&& /\/(?:core\/(?:preview(?:\.png)?|references\/preview\/[^/]+)|apps\/files_(?:trashbin|versions)\/preview)$/.test(url.pathname)
}
