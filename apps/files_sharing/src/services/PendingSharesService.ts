/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode, Node } from '@nextcloud/files'

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { ShareType } from '@nextcloud/sharing'
import { dirname } from 'path'
import { getContents } from './SharingService.ts'
import { defaultGetContents } from '~/apps/files/src/services/Files.ts'

/**
 * Get the OCS url parameters for a share node
 *
 * @param node The share node
 */
function getShareParams(node: INode) {
	return {
		shareBase: node.attributes.remote ? 'remote_shares' : 'shares',
		id: node.attributes['share-id'],
	}
}

/**
 * Get the shares that still wait for the user to accept or decline them.
 * Declined group shares stay in the pending list, but also show up as deleted shares.
 */
export async function getPendingShares(): Promise<INode[]> {
	const [pending, deleted] = await Promise.all([
		getContents(false, false, true, false),
		getContents(false, false, false, true),
	])
	// Deleted share ids have a provider prefix, e.g. "ocinternal:123"
	const declinedIds = new Set(deleted.contents.map((node) => String(node.attributes['share-id']).split(':').pop()))
	return pending.contents.filter((node) => node.attributes.remote || !declinedIds.has(String(node.attributes['share-id'])))
}

/**
 * Whether a pending share can be rejected.
 * Rejected remote group shares land back in the pending list, so do not offer it.
 *
 * @param node The pending share node
 */
export function canRejectShare(node: INode): boolean {
	return !(node.attributes.remote_id && node.attributes.share_type === ShareType.RemoteGroup)
}

/**
 * Accept a pending share
 *
 * @param node The pending share node
 */
export async function acceptShare(node: INode): Promise<void> {
	await axios.post(generateOcsUrl('apps/files_sharing/api/v1/{shareBase}/pending/{id}', getShareParams(node)))
}

/**
 * Get the path an accepted share is mounted at.
 * It can differ from the pending one, e.g. on name conflicts.
 *
 * @param node The accepted share node
 */
async function getAcceptedSharePath(node: INode): Promise<string> {
	const { id } = getShareParams(node)
	if (!node.attributes.remote) {
		const { data } = await axios.get(generateOcsUrl('apps/files_sharing/api/v1/shares/{id}', { id }))
		return data.ocs.data[0].path
	}

	// Accepting a remote group share creates a share for the user, with the group share as parent
	const { data } = await axios.get(generateOcsUrl('apps/files_sharing/api/v1/remote_shares'))
	const share = data.ocs.data.find((share: { id: string, parent: string | null }) => [share.id, share.parent].includes(String(id)))
	if (!share) {
		throw new Error('Accepted remote share not found')
	}
	return share.mountpoint
}

/**
 * Find an accepted share in the files.
 * This lists the parent folder, as fetching a new federated mount directly can fail.
 *
 * @param node The accepted share node
 */
export async function getAcceptedShare(node: INode): Promise<{ path: string, node?: Node }> {
	const path = await getAcceptedSharePath(node)
	const { contents } = await defaultGetContents(dirname(path))
	return { path, node: contents.find((child) => child.path === path) }
}

/**
 * Reject a pending share
 *
 * @param node The pending share node
 */
export async function rejectShare(node: INode): Promise<void> {
	const url = node.attributes.accepted === 0
		? 'apps/files_sharing/api/v1/{shareBase}/pending/{id}'
		: 'apps/files_sharing/api/v1/{shareBase}/{id}'
	await axios.delete(generateOcsUrl(url, getShareParams(node)))
}
