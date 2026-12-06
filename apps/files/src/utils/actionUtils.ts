/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { ActionContext, ActionContextSingle, IFileAction } from '@nextcloud/files'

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
export type TriggeredBatchActionContext = ActionContext & { trigger?: ActionTrigger, onServerAccepted?: () => void }

/**
 * Execute an action on the selection or current active node
 *
 * @param action The action to execute
 * @param trigger How the execution was triggered
 */
export async function executeAction(action: IFileAction, trigger?: ActionTrigger) {
	const activeStore = useActiveStore()
	if (trigger === 'hotkey' && activeStore.isFolderNavigating) {
		return
	}
	const currentFolder = activeStore.activeFolder
	const currentNode = activeStore.activeNode
	const currentView = activeStore.activeView

	if (!currentFolder || !currentView) {
		logger.error('No active folder or view', { folder: currentFolder, view: currentView })
		return
	}

	const selectionStore = useSelectionStore()
	const selectedSources = trigger === 'hotkey' ? selectionStore.selected : []
	const hasSelection = selectedSources.length > 0
	// A destructive shortcut must have an explicit selection.
	const requiresSelection = trigger === 'hotkey' && action.destructive
	const nodes = hasSelection
		? useFilesStore().getNodes(selectedSources)
		: currentNode && !requiresSelection ? [currentNode] : []

	if (nodes.length === 0 || (hasSelection && nodes.length !== selectedSources.length)
		|| (nodes.length > 1 && !action.execBatch) || nodes.some((node) => !selectionStore.isSelectable(node.source))) {
		return
	}

	// @ts-expect-error _children is private
	const contents = currentFolder?._children || []
	const context: TriggeredBatchActionContext = {
		nodes,
		view: currentView,
		folder: currentFolder,
		contents,
		trigger,
	}

	if (action.enabled?.(context) === false) {
		logger.debug('Action is not available for the current context', { action, nodes, view: currentView })
		return
	}

	let displayName = action.id
	try {
		displayName = action.displayName(context) || displayName
	} catch (error) {
		logger.error('Error while getting action display name', { action, error })
	}

	try {
		nodes.forEach((node) => node.status = NodeStatus.LOADING)
		activeStore.activeAction = action

		const results = nodes.length === 1
			? [await action.exec({ ...context, nodes: [nodes[0]!] })]
			: await action.execBatch!(context)

		if (requiresSelection && results.includes(true)) {
			const deleted = new Set(nodes.filter((_, index) => results[index] === true).map((node) => node.source))
			selectionStore.set(selectionStore.selected.filter((source) => !deleted.has(source)))
		}

		if (results.includes(false)) {
			showError(results.includes(true)
				? t('files', '{displayName}: failed on some elements', { displayName })
				: t('files', '{displayName}: failed', { displayName }))
		} else if (results.includes(true)) {
			showSuccess(t('files', '{displayName}: done', { displayName }))
		}
	} catch (error) {
		logger.error('Error while executing action', { action, error })
		showError(t('files', '{displayName}: failed', { displayName }))
	} finally {
		// Reset the loading marker
		nodes.forEach((node) => node.status = undefined)
		activeStore.activeAction = undefined
	}
}
