/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFileAction } from '@nextcloud/files'
import type { TriggeredActionContext, TriggeredBatchActionContext } from '../utils/actionUtils.ts'

import CloseSvg from '@mdi/svg/svg/close.svg?raw'
import NetworkOffSvg from '@mdi/svg/svg/network-off.svg?raw'
import TrashCanSvg from '@mdi/svg/svg/trash-can-outline.svg?raw'
import { Permission } from '@nextcloud/files'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import PQueue from 'p-queue'
import { logger } from '../utils/logger.ts'
import { deleteNodesInBatches } from './deleteBatchUtils.ts'
import { askConfirmation, canDisconnectOnly, canUnshareOnly, deleteNode, displayName, shouldAskForConfirmation } from './deleteUtils.ts'

// TODO: once the files app is migrated to the new frontend use the import instead:
// import { TRASHBIN_VIEW_ID } from '../../../files_trashbin/src/files_views/trashbinView.ts'
const TRASHBIN_VIEW_ID = 'trashbin'

const queue = new PQueue({ concurrency: 5 })

export const ACTION_DELETE = 'delete'

export const action: IFileAction = {
	id: ACTION_DELETE,
	displayName,
	iconSvgInline: ({ nodes }) => {
		if (canUnshareOnly(nodes)) {
			return CloseSvg
		}

		if (canDisconnectOnly(nodes)) {
			return NetworkOffSvg
		}

		return TrashCanSvg
	},

	enabled({ nodes, view }) {
		if (view.id === TRASHBIN_VIEW_ID) {
			const config = loadState('files_trashbin', 'config', { allow_delete: true })
			if (config.allow_delete === false) {
				return false
			}
		}

		return nodes.length > 0 && nodes
			.map((node) => node.permissions)
			.every((permission) => (permission & Permission.DELETE) !== 0)
	},

	async exec({ nodes, view, trigger }: TriggeredActionContext) {
		try {
			let confirm = true

			// Deleting via the hotkey is easy to trigger by accident, so always confirm it
			if (shouldAskForConfirmation() || trigger === 'hotkey') {
				confirm = await askConfirmation([nodes[0]], view)
			}

			// If the user cancels the deletion, we don't want to do anything
			if (confirm === false) {
				return null
			}

			await deleteNode(nodes[0])

			return true
		} catch (error) {
			logger.error('Error while deleting a file', { error, source: nodes[0].source, node: nodes[0] })
			return false
		}
	},

	async execBatch({ nodes, view, trigger }: TriggeredBatchActionContext) {
		let confirm = true

		// Deleting via the hotkey is easy to trigger by accident, so always confirm it
		if (shouldAskForConfirmation() || trigger === 'hotkey') {
			confirm = await askConfirmation(nodes, view)
		} else if (nodes.length >= 5 && !canUnshareOnly(nodes) && !canDisconnectOnly(nodes)) {
			confirm = await askConfirmation(nodes, view)
		}

		// If the user cancels the deletion, we don't want to do anything
		if (confirm === false) {
			return Promise.all(nodes.map(() => null))
		}

		const batchResult = deleteNodesInBatches(nodes, view, queue)
		if (batchResult !== null) {
			return batchResult
		}

		// Map each node to a promise that resolves with the result of exec(node)
		const promises = nodes.map((node) => {
			// Create a promise that resolves with the result of exec(node)
			const promise = new Promise<boolean>((resolve) => {
				queue.add(async () => {
					try {
						await deleteNode(node)
						resolve(true)
					} catch (error) {
						logger.error('Error while deleting a file', { error, source: node.source, node })
						resolve(false)
					}
				})
			})
			return promise
		})

		return Promise.all(promises)
	},

	destructive: true,
	order: 100,

	hotkey: {
		description: t('files', 'Delete'),
		key: 'Delete',
	},
}
