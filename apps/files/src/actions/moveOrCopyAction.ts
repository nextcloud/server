/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFilePickerButton } from '@nextcloud/dialogs'
import type { IFileAction, IFolder, INode } from '@nextcloud/files'
import type { FileOperationEntry } from '../services/fileOperationBatches.ts'
import type { TriggeredBatchActionContext } from '../utils/actionUtils.ts'
import type { MoveCopyResult } from './moveOrCopyActionUtils.ts'

import FolderMoveSvg from '@mdi/svg/svg/folder-move-outline.svg?raw'
import CopyIconSvg from '@mdi/svg/svg/folder-multiple-outline.svg?raw'
import axios from '@nextcloud/axios'
import { FilePickerClosed, getFilePickerBuilder, openConflictPicker, showError, showLoading } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { FileType, getUniqueName, NodeStatus, Permission } from '@nextcloud/files'
import { n, t } from '@nextcloud/l10n'
import { basename, join } from '@nextcloud/paths'
import { strongEtag } from '../utils/strongEtag.ts'
import { runFileOperationBatch } from '../services/fileOperationBatches.ts'
import { defaultGetContents } from '../services/Files.ts'
import { fetchNode } from '../services/WebdavClient.ts'
import { logger } from '../utils/logger.ts'
import { canCopy, canMove, getQueue, MoveCopyAction } from './moveOrCopyActionUtils.ts'

export const ACTION_COPY_MOVE = 'move-copy'

export const action: IFileAction = {
	id: ACTION_COPY_MOVE,
	order: 15,
	displayName({ nodes }) {
		switch (getActionForNodes(nodes)) {
			case MoveCopyAction.MOVE:
				return t('files', 'Move')
			case MoveCopyAction.COPY:
				return t('files', 'Copy')
			case MoveCopyAction.MOVE_OR_COPY:
				return t('files', 'Move or copy')
		}
	},
	iconSvgInline: () => FolderMoveSvg,
	enabled({ nodes, view }): boolean {
		// We can not copy or move in single file shares
		if (view.id === 'public-file-share') {
			return false
		}
		// We only support moving/copying files within the user folder
		if (!nodes.every((node) => node.root?.startsWith('/files/'))) {
			return false
		}
		return nodes.length > 0 && (canMove(nodes) || canCopy(nodes))
	},

	async exec(context) {
		return (await this.execBatch!(context))[0] ?? null
	},

	async execBatch({ nodes, folder, onServerAccepted }: TriggeredBatchActionContext) {
		try {
			const target = await openFilePickerForAction(getActionForNodes(nodes), folder.path, nodes)
			if (target === false) {
				return nodes.map(() => null)
			}

			const result = await handleCopyMoveNodesTo(nodes, target.destination, target.action, undefined, onServerAccepted)
			return result
		} catch (error) {
			logger.error('Failed to prepare file operation', { nodes, error })
			showError(t('files', 'Move or copy operation failed'))
			return nodes.map(() => null)
		}
	},
}

/**
 * Use the same conflict plan and file operation runner for menu and drop actions.
 *
 * @param nodes Nodes selected by the user
 * @param destination Picked folder
 * @param method Transfer type
 * @param contents Contents already obtained by the drop handler
 * @param onServerAccepted Release the selection lock once the server has accepted the task
 */
export async function handleCopyMoveNodesTo(
	nodes: INode[],
	destination: IFolder,
	method: MoveCopyAction.COPY | MoveCopyAction.MOVE,
	contents?: INode[],
	onServerAccepted?: () => void,
): Promise<(true | false | null)[]> {
	if (destination.type !== FileType.Folder) {
		throw new Error(t('files', 'Destination is not a folder'))
	}

	const isMove = method === MoveCopyAction.MOVE
	const availability = nodes.map((node): 'failed' | 'skipped' | undefined => {
		if (isMove ? !canMove([node]) : !canCopy([node])) {
			return 'failed'
		}
		if (node.source === destination.source || isWithin(destination.source, node.source)) {
			return 'failed'
		}
		if (isMove && node.root === destination.root && node.dirname === destination.path) {
			return 'skipped'
		}
	})
	const standalone = nodes.filter((node, index) => availability[index] === undefined)
	const selectedSources = new Set<string>()
	const eligible = nodes.filter((node, index) => {
		if (availability[index] !== undefined) {
			return false
		}
		const descendant = standalone.some((parent) => parent.type === FileType.Folder && isWithin(node.source, parent.source))
		if (descendant || selectedSources.has(node.source)) {
			availability[index] = 'skipped'
			return false
		}
		selectedSources.add(node.source)
		return true
	})
	const existing = eligible.length ? contents ?? (await defaultGetContents(destination.path)).contents : []
	const folderTargets = new Set(existing.filter((node) => node.type === FileType.Folder).map((node) => node.basename))
	const existingEtags = new Map(existing.map((node) => [node.basename, strongEtag(node)]))
	const occupied = new Set(existing.map((node) => node.basename))
	const reserved = new Set<string>()
	const conflicts: INode[] = []
	for (const node of isMove ? eligible : []) {
		if (occupied.has(node.basename) && !reserved.has(node.basename)) {
			reserved.add(node.basename)
			conflicts.push(node)
		}
	}
	const conflictNames = new Set(conflicts.map((node) => node.basename))
	const conflictResolution = conflicts.length
		? await openConflictPicker(destination.path, conflicts, existing.filter((node) => conflictNames.has(node.basename)), { overwriting: true })
		: undefined
	const replacements = new Set((conflictResolution?.selected ?? []).map((node) => node instanceof File ? node.name : node.source))
	const renamed = new Set((conflictResolution?.renamed ?? []).map((node) => node instanceof File ? node.name : node.source))
	const conflictingSources = new Set(conflicts.map((node) => node.source))

	const names = nodes.map((node) => node.basename)
	const usedNames = new Set([...occupied, ...eligible.map((node) => node.basename)])
	const takenNames = new Set<string>()
	const plan = nodes.map((node, index): FileOperationEntry => {
		const status = availability[index]
		const entry = { source: node.encodedSource, fileId: node.fileid, sourceEtag: strongEtag(node) }
		if (status) {
			return { ...entry, status }
		}

		if (conflictResolution === null) {
			return { ...entry, status: 'cancelled' }
		}

		const isConflict = conflictingSources.has(node.source)
		if (isConflict && !replacements.has(node.source) && !renamed.has(node.source)) {
			return { ...entry, status: 'skipped' }
		}

		const overwrite = isConflict && replacements.has(node.source)
		if (!overwrite && (occupied.has(node.basename) || takenNames.has(node.basename))) {
			names[index] = getUniqueName(node.basename, [...usedNames], { ignoreFileExtension: node.type === FileType.Folder })
			usedNames.add(names[index]!)
		}
		takenNames.add(names[index]!)
		const target = destination.encodedSource.replace(/\/$/, '') + '/' + encodeURIComponent(names[index]!)
		return {
			...entry,
			destination: target,
			overwrite,
			destinationEtag: overwrite ? existingEtags.get(node.basename) : undefined,
		}
	})

	const actionFinished = plan.some((entry) => !entry.status)
		? createLoadingNotification(method, nodes.map((node) => node.displayname), join(destination.dirname, destination.displayname).replace(/^\//, ''))
		: () => {}
	try {
		const result = await runFileOperationBatch(isMove ? 'move' : 'copy', plan, async (entry, index) => {
			nodes[index]!.status = NodeStatus.LOADING
			const targetEtag = entry.destinationEtag
			const targetIsFolder = folderTargets.has(names[index]!)
			if (targetEtag && targetIsFolder) {
				// SabreDAV only checks tagged ETags on files. Verify a folder immediately before the MOVE.
				const target = await fetchNode(join(destination.path, names[index]!))
				if (target.type !== FileType.Folder || strongEtag(target) !== targetEtag) {
					throw Object.assign(new Error('The destination folder changed after confirmation'), { status: 412 })
				}
			}
			await axios.request({
				method: isMove ? 'MOVE' : 'COPY',
				url: entry.source,
				headers: {
					Destination: entry.destination!,
					Overwrite: entry.overwrite ? 'T' : 'F',
					...(targetEtag && !targetIsFolder && { If: `<${entry.destination}> ([${targetEtag}])` }),
				},
			})
		}, async (_entry, index) => {
			const node = nodes[index]!
			try {
				const target = await fetchNode(join(destination.path, names[index]!))
				if (isMove) {
					emit('files:node:moved', { node: target, oldSource: node.source })
				} else {
					emit('files:node:created', target)
				}
			} catch (error) {
				if (isMove) {
					emit('files:node:deleted', node)
				}
				throw error
			}
		}, { queue: getQueue(), onServerAccepted })
		return result.map(({ status }) => ({
			succeeded: true,
			failed: false,
			conflict: false,
			uncertain: false,
			skipped: null,
			cancelled: null,
			queued: false,
			running: false,
		})[status])
	} finally {
		for (const node of nodes) {
			node.status = undefined
		}
		actionFinished()
	}
}

/**
 * @param location Path or source URL
 * @param parent Potential ancestor
 */
function isWithin(location: string, parent: string) {
	return location.startsWith(parent.replace(/\/$/, '') + '/')
}

/**
 * Return the action that is possible for the given nodes
 *
 * @param nodes The nodes to check against
 * @return The action that is possible for the given nodes
 */
function getActionForNodes(nodes: INode[]): MoveCopyAction {
	if (canMove(nodes)) {
		if (canCopy(nodes)) {
			return MoveCopyAction.MOVE_OR_COPY
		}
		return MoveCopyAction.MOVE
	}

	// Assuming we can copy as the enabled checks for copy permissions
	return MoveCopyAction.COPY
}

/**
 * Create a loading notification toast
 *
 * @param mode The move or copy mode
 * @param sources Names of the nodes that are copied / moved
 * @param destination Destination path
 * @return Function to hide the notification
 */
function createLoadingNotification(mode: MoveCopyAction, sources: string[], destination: string): () => void {
	const text = mode === MoveCopyAction.MOVE
		? (sources.length === 1
				? t('files', 'Moving "{source}" to "{destination}" …', { source: sources[0]!, destination })
				: n('files', 'Moving %n file to "{destination}" …', 'Moving %n files to "{destination}" …', sources.length, { destination })
			)
		: (sources.length === 1
				? t('files', 'Copying "{source}" to "{destination}" …', { source: sources[0]!, destination })
				: n('files', 'Copying %n file to "{destination}" …', 'Copying %n files to "{destination}" …', sources.length, { destination })
			)

	const toast = showLoading(text)
	return () => toast && toast.hideToast()
}

/**
 * Open a file picker for the given action
 *
 * @param action The action to open the file picker for
 * @param dir The directory to start the file picker in
 * @param nodes The nodes to move/copy
 * @return The picked destination or false if cancelled by user
 */
async function openFilePickerForAction(
	action: MoveCopyAction,
	dir = '/',
	nodes: INode[],
): Promise<MoveCopyResult | false> {
	const { resolve, reject, promise } = Promise.withResolvers<MoveCopyResult | false>()
	const fileIDs = nodes.map((node) => node.fileid).filter(Boolean)
	const filePicker = getFilePickerBuilder(t('files', 'Choose destination'))
		.allowDirectories(true)
		.setFilter((n) => {
			// We don't want to show the current nodes in the file picker
			return !fileIDs.includes(n.fileid)
		})
		.setCanPick((n) => {
			const hasCreatePermissions = (n.permissions & Permission.CREATE) === Permission.CREATE
			return hasCreatePermissions
		})
		.setMimeTypeFilter([])
		.setMultiSelect(false)
		.startAt(dir)
		.setButtonFactory((selection, path) => {
			const buttons: IFilePickerButton[] = []
			const target = basename(path)

			const dirnames = nodes.map((node) => node.dirname)
			const paths = nodes.map((node) => node.path)

			if (action === MoveCopyAction.COPY || action === MoveCopyAction.MOVE_OR_COPY) {
				buttons.push({
					label: target ? t('files', 'Copy to {target}', { target }, { escape: false, sanitize: false }) : t('files', 'Copy'),
					disabled: selection.length === 0,
					variant: 'primary',
					icon: CopyIconSvg,
					async callback(destination) {
						resolve({
							destination: destination[0] as unknown as IFolder,
							action: MoveCopyAction.COPY,
						} as MoveCopyResult)
					},
				})
			}

			// Invalid MOVE targets (but valid copy targets)
			if (paths.every((source, index) => dirnames[index] === path || source === path || isWithin(path, source))) {
				return buttons
			}

			if (selection.some((node) => (node.permissions & Permission.CREATE) === 0)) {
				// Missing 'CREATE' permissions for selected destination
				return buttons
			}

			if (action === MoveCopyAction.MOVE || action === MoveCopyAction.MOVE_OR_COPY) {
				buttons.push({
					label: target ? t('files', 'Move to {target}', { target }, { escape: false, sanitize: false }) : t('files', 'Move'),
					disabled: selection.length === 0,
					variant: action === MoveCopyAction.MOVE ? 'primary' : 'secondary',
					icon: FolderMoveSvg,
					async callback(destination) {
						resolve({
							destination: destination[0] as unknown as IFolder,
							action: MoveCopyAction.MOVE,
						} as MoveCopyResult)
					},
				})
			}

			return buttons
		})
		.build()

	filePicker.pick()
		.catch((error: Error) => {
			logger.debug(error as Error)
			if (error instanceof FilePickerClosed) {
				resolve(false)
			} else {
				reject(new Error(t('files', 'Move or copy operation failed')))
			}
		})

	return promise
}
