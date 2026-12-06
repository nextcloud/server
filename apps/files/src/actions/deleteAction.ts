/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFileAction, INode } from '@nextcloud/files'
import type { TriggeredActionContext, TriggeredBatchActionContext } from '../utils/actionUtils.ts'

import CloseSvg from '@mdi/svg/svg/close.svg?raw'
import NetworkOffSvg from '@mdi/svg/svg/network-off.svg?raw'
import TrashCanSvg from '@mdi/svg/svg/trash-can-outline.svg?raw'
import { emit } from '@nextcloud/event-bus'
import { FileType, Permission } from '@nextcloud/files'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import PQueue from 'p-queue'
import { strongEtag } from '../utils/strongEtag.ts'
import { runFileOperationBatch } from '../services/fileOperationBatches.ts'
import { logger } from '../utils/logger.ts'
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

	async exec({ nodes, view }: TriggeredActionContext) {
		try {
			const requireTrash = !shouldAskForConfirmation(nodes, view)
			let confirm = true

			if (!requireTrash) {
				confirm = await askConfirmation(nodes, view)
			}

			// If the user cancels the deletion, we don't want to do anything
			if (confirm === false) {
				return null
			}

			return (await runDeleteAction(nodes, requireTrash))[0] ?? null
		} catch (error) {
			logger.error('Error while deleting a file', { error, source: nodes[0].source, node: nodes[0] })
			return false
		}
	},

	async execBatch({ nodes, view, onServerAccepted }: TriggeredBatchActionContext) {
		const requireTrash = !shouldAskForConfirmation(nodes, view)
		let confirm = true

		if (!requireTrash) {
			confirm = await askConfirmation(nodes, view)
		}

		// If the user cancels the deletion, we don't want to do anything
		if (confirm === false) {
			return nodes.map(() => null)
		}

		return runDeleteAction(nodes, requireTrash, onServerAccepted)
	},

	destructive: true,
	order: 100,

	hotkey: {
		description: t('files', 'Delete'),
		key: 'Delete',
	},
}

/**
 * @param nodes Files and folders selected for deletion
 * @param onServerAccepted Release the selection lock once the server has accepted the task
 */
async function runDeleteAction(nodes: INode[], requireTrash: boolean, onServerAccepted?: () => void) {
	const selected = new Set<string>()
	const parents = nodes.filter((node) => node.type === FileType.Folder && (node.permissions & Permission.DELETE) !== 0)
	const entries = nodes.map((node) => {
		const entry = { source: node.encodedSource, fileId: node.fileid, sourceEtag: strongEtag(node), ...(requireTrash && { requireTrash }) }
		if ((node.permissions & Permission.DELETE) === 0) {
			return { ...entry, status: 'failed' as const }
		}
		if (selected.has(node.source) || parents.some((parent) => node.source.startsWith(parent.source.replace(/\/$/, '') + '/'))) {
			return { ...entry, status: 'skipped' as const }
		}
		selected.add(node.source)
		return entry
	})
	const results = await runFileOperationBatch('delete', entries, async (_entry, index) => {
		const node = nodes[index]!
		try {
			await deleteNode(node)
		} catch (error) {
			logger.error('Error while deleting a file', { error, source: node.source, node })
			throw error
		}
	}, async (_entry, index) => {
		emit('files:node:deleted', nodes[index]!)
	}, { queue, parallel: true, onServerAccepted })

	return results.map(({ status }) => status === 'skipped' || status === 'cancelled' ? null : status === 'succeeded')
}
