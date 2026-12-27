/*!
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ActionContext, ActionContextSingle, IFileAction, INode } from '@nextcloud/files'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { NodeStatus } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { useActiveStore } from '../store/active.ts'
import { useFilesStore } from '../store/files.ts'
import { useSelectionStore } from '../store/selection.ts'
import { logger } from '../utils/logger.ts'

/**
 * How the execution of an action was triggered.
 * `hotkey` means the action was triggered by a keyboard shortcut,
 * `menu` means it was triggered from the actions menu or an inline action button.
 */
export type ActionTrigger = 'hotkey' | 'menu'

/**
 * Action context enriched with the trigger that started the execution.
 * The trigger is undefined if the action was executed programmatically.
 */
export type TriggeredActionContext = ActionContextSingle & { trigger?: ActionTrigger }

/**
 * Batch action context enriched with the trigger that started the execution.
 * The trigger is undefined if the action was executed programmatically.
 */
export type TriggeredBatchActionContext = ActionContext & { trigger?: ActionTrigger }

/**
 * Execute an action on the current active node.
 * A hotkey acts on the selection instead when there is one.
 *
 * @param action The action to execute
 * @param trigger How the execution was triggered
 */
export async function executeAction(action: IFileAction, trigger?: ActionTrigger) {
	const activeStore = useActiveStore()
	const currentFolder = activeStore.activeFolder
	const currentView = activeStore.activeView

	const selection = trigger === 'hotkey' ? getSelectedNodes() : []
	if (selection.length > 1) {
		return executeBatchAction(action, selection, trigger)
	}
	const currentNode = selection[0] ?? activeStore.activeNode

	if (!currentFolder || !currentNode || !currentView) {
		logger.error('No active folder, node or view', { folder: currentFolder, node: currentNode, view: currentView })
		return
	}

	if (currentNode.status === NodeStatus.LOADING) {
		logger.debug('Node is already loading', { node: currentNode })
		return
	}

	// @ts-expect-error _children is private
	const contents = currentFolder?._children || []
	const context = {
		nodes: [currentNode],
		view: currentView,
		folder: currentFolder,
		contents,
		trigger,
	} as TriggeredActionContext

	if (!action.enabled!(context)) {
		logger.debug('Action is not not available for the current context', { action, node: currentNode, view: currentView })
		return
	}

	let displayName = action.id
	try {
		displayName = action.displayName(context) || displayName
	} catch (error) {
		logger.error('Error while getting action display name', { action, error })
	}

	try {
		// Set the loading marker
		currentNode.status = NodeStatus.LOADING
		activeStore.activeAction = action

		const success = await action.exec(context)

		// If the action returns null, we stay silent
		if (success === null || success === undefined) {
			return
		}

		if (success) {
			showSuccess(t('files', '{displayName}: done', { displayName }))
			return
		}
		showError(t('files', '{displayName}: failed', { displayName }))
	} catch (error) {
		logger.error('Error while executing action', { action, error })
		showError(t('files', '{displayName}: failed', { displayName }))
	} finally {
		// Reset the loading marker
		currentNode.status = undefined
		activeStore.activeAction = undefined
	}
}

/**
 * Execute an action in batch on the selected nodes,
 * keeping the failed nodes selected
 *
 * @param action The action to execute
 * @param nodes The selected nodes
 * @param trigger How the execution was triggered
 */
async function executeBatchAction(action: IFileAction, nodes: INode[], trigger?: ActionTrigger) {
	const activeStore = useActiveStore()
	const selectionStore = useSelectionStore()
	const currentFolder = activeStore.activeFolder
	const currentView = activeStore.activeView

	if (!currentFolder || !currentView) {
		logger.error('No active folder or view', { folder: currentFolder, view: currentView })
		return
	}

	if (!action.execBatch) {
		logger.debug('Action cannot run on several nodes', { action })
		return
	}

	if (nodes.some((node) => node.status === NodeStatus.LOADING)) {
		logger.debug('Some nodes are already loading', { nodes })
		return
	}

	// @ts-expect-error _children is private
	const contents = currentFolder?._children || []
	const context = {
		nodes,
		view: currentView,
		folder: currentFolder,
		contents,
		trigger,
	} as TriggeredBatchActionContext

	if (!action.enabled!(context)) {
		logger.debug('Action is not not available for the current context', { action, nodes, view: currentView })
		return
	}

	let displayName = action.id
	try {
		displayName = action.displayName(context) || displayName
	} catch (error) {
		logger.error('Error while getting action display name', { action, error })
	}

	try {
		nodes.forEach((node) => {
			node.status = NodeStatus.LOADING
		})
		activeStore.activeAction = action

		const results = await action.execBatch(context)

		// If all the actions returned null, we stay silent
		if (!results.some((result) => result !== null)) {
			selectionStore.reset()
			return
		}

		if (results.some((result) => result === false)) {
			selectionStore.set(nodes
				.filter((node, index) => results[index] === false)
				.map((node) => node.source))

			// If some actions returned null, the action handles its own error messages
			if (results.some((result) => result === null)) {
				return
			}

			showError(t('files', '{displayName}: failed on some elements', { displayName }))
			return
		}

		showSuccess(t('files', '{displayName}: done', { displayName }))
		selectionStore.reset()
	} catch (error) {
		logger.error('Error while executing action', { action, error })
		showError(t('files', '{displayName}: failed', { displayName }))
	} finally {
		nodes.forEach((node) => {
			node.status = undefined
		})
		activeStore.activeAction = undefined
	}
}

/**
 * The selected nodes, resolved from the selected sources
 */
function getSelectedNodes(): INode[] {
	const filesStore = useFilesStore()
	return useSelectionStore().selected
		.map((source) => filesStore.getNode(source))
		.filter((node): node is INode => node !== undefined)
}
