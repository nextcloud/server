/*!
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode } from '@nextcloud/files'
import type { ShareAttribute } from '../../../files_sharing/src/sharing.ts'

import { Permission } from '@nextcloud/files'

/**
 * An explicit creation restriction takes precedence over inherited share permissions.
 *
 * @param node - Node with the DAV properties returned by the storage provider
 */
export function isShareCreationDisabled(node: INode): boolean {
	return Number(node.attributes['share-creation-disabled']) === 1
}

/**
 * Whether the node is eligible as the source of a new share.
 *
 * @param node - File or folder to share
 */
export function canCreateShare(node: INode): boolean {
	return Boolean(node.permissions & Permission.SHARE) && !isShareCreationDisabled(node)
}

/**
 * Check permissions on the node if it can be downloaded
 *
 * @param node The node to check
 * @return True if downloadable, false otherwise
 */
export function isDownloadable(node: INode): boolean {
	if ((node.permissions & Permission.READ) === 0) {
		return false
	}

	// check hide-download property of shares
	if (node.attributes['hide-download'] === true
		|| node.attributes['hide-download'] === 'true') {
		return false
	}

	// If the mount type is a share, ensure it got download permissions.
	if (node.attributes['share-attributes']) {
		const shareAttributes = JSON.parse(node.attributes['share-attributes'] || '[]') as Array<ShareAttribute>
		const downloadAttribute = shareAttributes.find(({ scope, key }: ShareAttribute) => scope === 'permissions' && key === 'download')
		if (downloadAttribute !== undefined) {
			return downloadAttribute.value === true
		}
	}

	return true
}

/**
 * Check permissions on the node if it can be synced/open locally
 *
 * @param node The node to check
 * @return True if syncable, false otherwise
 */
export function isSyncable(node: INode): boolean {
	if (!node.isDavResource) {
		return false
	}

	if ((node.permissions & Permission.WRITE) === 0) {
		return false
	}

	// Syncable has the same permissions as downloadable for now
	return isDownloadable(node)
}
