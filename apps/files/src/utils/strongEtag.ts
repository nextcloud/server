/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode } from '@nextcloud/files'

/**
 * @param node File or folder as displayed in the current listing
 */
export function strongEtag(node: INode) {
	const value = node.attributes.getetag ?? node.attributes.etag
	if (typeof value !== 'string' || value.startsWith('W/')) {
		return
	}
	const normalized = value.startsWith('"') ? value : '"' + value + '"'
	// A DAV conditional ETag is enclosed in square brackets.
	if (/^"[\x21\x23-\x5A\x5C\x5E-\x7E]{1,200}"$/.test(normalized)) {
		return normalized
	}
}
