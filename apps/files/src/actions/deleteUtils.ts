/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode, IView } from '@nextcloud/files'
import type { Capabilities } from '../types.ts'

import axios from '@nextcloud/axios'
import { getCapabilities } from '@nextcloud/capabilities'
import { FileType } from '@nextcloud/files'
import { n, t } from '@nextcloud/l10n'
import { supportsSessionReceipts } from '../services/fileOperationBatches.ts'
import { pinia } from '../store/index.ts'
import { useUserConfigStore } from '../store/userconfig.ts'

export const isTrashbinEnabled = () => (getCapabilities() as Capabilities)?.files?.undelete === true

/**
 * @param nodes
 */
export function canUnshareOnly(nodes: INode[]) {
	return nodes.every((node) => node.attributes['is-mount-root'] === true
		&& node.attributes['mount-type'] === 'shared')
}

/**
 *
 * @param nodes
 */
export function canDisconnectOnly(nodes: INode[]) {
	return nodes.every((node) => node.attributes['is-mount-root'] === true
		&& node.attributes['mount-type'] === 'external')
}

/**
 *
 * @param nodes
 */
export function isMixedUnshareAndDelete(nodes: INode[]) {
	if (nodes.length === 1) {
		return false
	}

	const hasSharedItems = nodes.some((node) => canUnshareOnly([node]))
	const hasDeleteItems = nodes.some((node) => !canUnshareOnly([node]))
	return hasSharedItems && hasDeleteItems
}

/**
 *
 * @param nodes
 */
export function isAllFiles(nodes: INode[]) {
	return !nodes.some((node) => node.type !== FileType.File)
}

/**
 *
 * @param nodes
 */
export function isAllFolders(nodes: INode[]) {
	return !nodes.some((node) => node.type !== FileType.Folder)
}

/**
 * Get the display name for the delete action
 *
 * @param context - The context
 * @param context.nodes - The nodes to delete
 * @param context.view - The current view
 */
export function displayName({ nodes, view }: { nodes: INode[], view: IView }) {
	/**
	 * If those nodes are all the root node of a
	 * share, we can only unshare them.
	 */
	if (canUnshareOnly(nodes)) {
		if (nodes.length === 1) {
			return t('files', 'Leave this share')
		}
		return t('files', 'Leave these shares')
	}

	/**
	 * If those nodes are all the root node of an
	 * external storage, we can only disconnect it.
	 */
	if (canDisconnectOnly(nodes)) {
		if (nodes.length === 1) {
			return t('files', 'Disconnect storage')
		}
		return t('files', 'Disconnect storages')
	}

	/**
	 * If we're in the trashbin, we can only delete permanently
	 */
	if (view.id === 'trashbin' || !isTrashbinEnabled()) {
		return t('files', 'Delete permanently')
	}

	/**
	 * If we're in the sharing view, we can only unshare
	 */
	if (isMixedUnshareAndDelete(nodes)) {
		return t('files', 'Delete and unshare')
	}

	/**
	 * If we're only selecting files, use proper wording
	 */
	if (isAllFiles(nodes)) {
		if (nodes.length === 1) {
			return t('files', 'Delete file')
		}
		return t('files', 'Delete files')
	}

	/**
	 * If we're only selecting folders, use proper wording
	 */
	if (isAllFolders(nodes)) {
		if (nodes.length === 1) {
			return t('files', 'Delete folder')
		}
		return t('files', 'Delete folders')
	}

	return t('files', 'Delete')
}

/**
 *
 */
export function shouldAskForConfirmation(nodes: INode[], view: IView) {
	if (!isTrashbinEnabled() || !supportsSessionReceipts() || view.id === 'trashbin' || nodes.some((node) => node.attributes['is-mount-root'] === true)) {
		return true
	}
	const userConfig = useUserConfigStore(pinia)
	return userConfig.userConfig.show_dialog_deletion !== false
}

/**
 *
 * @param nodes
 * @param view
 */
export async function askConfirmation(nodes: INode[], view: IView) {
	const message = view.id === 'trashbin' || !isTrashbinEnabled()
		? n('files', 'You are about to permanently delete {count} item', 'You are about to permanently delete {count} items', nodes.length, { count: nodes.length })
		: n('files', 'You are about to delete {count} item', 'You are about to delete {count} items', nodes.length, { count: nodes.length })

	return new Promise<boolean>((resolve) => {
		// TODO: Use the new dialog API
		window.OC.dialogs.confirmDestructive(
			message,
			t('files', 'Confirm deletion'),
			{
				type: window.OC.dialogs.YES_NO_BUTTONS,
				confirm: displayName({ nodes, view }),
				confirmClasses: 'error',
				cancel: t('files', 'Cancel'),
			},
			(decision: boolean) => {
				resolve(decision)
			},
		)
	})
}

/**
 *
 * @param node
 */
export async function deleteNode(node: INode) {
	await axios.delete(node.encodedSource)
}
