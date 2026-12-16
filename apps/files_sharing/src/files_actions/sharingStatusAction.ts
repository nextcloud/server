/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFileAction, INode } from '@nextcloud/files'

import AccountGroupSvg from '@mdi/svg/svg/account-group-outline.svg?raw'
import AccountPlusSvg from '@mdi/svg/svg/account-plus-outline.svg?raw'
import LinkSvg from '@mdi/svg/svg/link.svg?raw'
import { getCurrentUser } from '@nextcloud/auth'
import { showError } from '@nextcloud/dialogs'
import { getSidebar, Permission } from '@nextcloud/files'
import { translate as t } from '@nextcloud/l10n'
import { ShareType } from '@nextcloud/sharing'
import { isPublicShare } from '@nextcloud/sharing/public'
import CircleSvg from '../../../../core/img/apps/circles.svg?raw'
import { isShareCreationDisabled } from '../../../files/src/utils/permissions.ts'
import { generateAvatarSvg } from '../utils/AccountIcon.ts'

import './sharingStatusAction.scss'

/**
 * Check if the node is external (federated)
 *
 * @param node - The node to check
 */
function isExternal(node: INode) {
	return node.attributes?.['is-federated'] ?? false
}

export const ACTION_SHARING_STATUS = 'sharing-status'
export const action: IFileAction = {
	id: ACTION_SHARING_STATUS,
	displayName({ nodes }) {
		const node = nodes[0]!
		const shareTypes = Object.values(node?.attributes?.['share-types'] || {}).flat() as number[]

		if (shareTypes.length > 0
			|| (node.owner !== getCurrentUser()?.uid || isExternal(node))) {
			return t('files_sharing', 'Shared')
		}

		return ''
	},

	title({ nodes }) {
		const node = nodes[0]!
		if (node.owner && (node.owner !== getCurrentUser()?.uid || isExternal(node))) {
			const ownerDisplayName = node?.attributes?.['owner-display-name']
			return t('files_sharing', 'Shared by {ownerDisplayName}', { ownerDisplayName })
		}

		const shareTypes = Object.values(node?.attributes?.['share-types'] || {}).flat() as number[]
		if (shareTypes.length > 1) {
			return t('files_sharing', 'Shared multiple times with different people')
		}

		const sharees = node.attributes.sharees?.sharee as { id: string, 'display-name': string, type: ShareType }[] | undefined
		if (!sharees) {
			// No sharees so just show the default message to create a new share
			return t('files_sharing', 'Sharing options')
		}

		const sharee = [sharees].flat()[0] // the property is sometimes weirdly normalized, so we need to compensate
		switch (sharee?.type) {
			case ShareType.User:
				return t('files_sharing', 'Shared with {user}', { user: sharee['display-name'] })
			case ShareType.Group:
				return t('files_sharing', 'Shared with group {group}', { group: sharee['display-name'] ?? sharee.id })
			default:
				return t('files_sharing', 'Shared with others')
		}
	},

	iconSvgInline({ nodes }) {
		const node = nodes[0]!
		// Shared by someone else, like the title. The share types also hold the received share in some responses
		if (node.owner && (node.owner !== getCurrentUser()?.uid || isExternal(node))) {
			return generateAvatarSvg(node.owner, isExternal(node))
		}

		const shareTypes = Object.values(node?.attributes?.['share-types'] || {}).flat() as number[]

		// Mixed share types
		if (Array.isArray(node.attributes?.['share-types']) && node.attributes?.['share-types'].length > 1) {
			return AccountPlusSvg
		}

		// Link shares
		if (shareTypes.includes(ShareType.Link)
			|| shareTypes.includes(ShareType.Email)) {
			return LinkSvg
		}

		// Group shares
		if (shareTypes.includes(ShareType.Group)
			|| shareTypes.includes(ShareType.RemoteGroup)) {
			return AccountGroupSvg
		}

		// Circle shares
		if (shareTypes.includes(ShareType.Team)) {
			return CircleSvg
		}

		return AccountPlusSvg
	},

	enabled({ nodes }) {
		if (nodes.length !== 1) {
			return false
		}

		// Do not leak information about users to public shares
		if (isPublicShare()) {
			return false
		}

		const node = nodes[0]!
		if (isShareCreationDisabled(node)) {
			return false
		}
		const shareTypes = node.attributes?.['share-types']
		const isMixed = Array.isArray(shareTypes) && shareTypes.length > 0

		// If the node is shared multiple times with
		// different share types to the current user
		if (isMixed) {
			return true
		}

		// If the node is shared by someone else
		if (node.owner !== getCurrentUser()?.uid || isExternal(node)) {
			return true
		}

		// You need share permissions to share this file
		// and read permissions to see the sidebar
		return (node.permissions & Permission.SHARE) !== 0
			&& (node.permissions & Permission.READ) !== 0
	},

	async exec({ nodes }) {
		// You need read permissions to see the sidebar
		const node = nodes[0]
		if ((node.permissions & Permission.READ) !== 0) {
			const sidebar = getSidebar()
			sidebar.open(node, 'sharing')
			return null
		}

		// Should not happen as the enabled check should prevent this
		// leaving it here for safety or in case someone calls this action directly
		showError(t('files_sharing', 'You do not have enough permissions to share this file.'))
		return null
	},

	inline: () => true,

}
