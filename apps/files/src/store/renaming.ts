/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode } from '@nextcloud/files'

import axios from '@nextcloud/axios'
import { emit, subscribe } from '@nextcloud/event-bus'
import { FileType, NodeStatus } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { basename, extname } from '@nextcloud/paths'
import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import { defineStore } from 'pinia'
import { defineAsyncComponent, ref } from 'vue'
import { strongEtag } from '../utils/strongEtag.ts'
import { runFileOperationBatch } from '../services/fileOperationBatches.ts'
import { fetchNode } from '../services/WebdavClient.ts'
import { logger } from '../utils/logger.ts'
import { useSelectionStore } from './selection.ts'
import { useUserConfigStore } from './userconfig.ts'

export const useRenamingStore = defineStore('renaming', () => {
	/**
	 * The currently renamed node
	 */
	const renamingNode = ref<INode>()
	/**
	 * The new name of the currently renamed node
	 */
	const newNodeName = ref('')

	/**
	 * Internal flag to only allow calling `rename` once.
	 */
	const pendingSources = new Set<string>()

	function isRenamingNode(node: INode): boolean {
		const editing = renamingNode.value
		return editing === node || (!!editing?.fileid && editing.fileid === node.fileid && editing.source === node.source)
	}

	/**
	 * Execute the renaming.
	 * This will rename the node set as `renamingNode` to the configured new name `newName`.
	 *
	 * @return true if success, false if skipped (e.g. new and old name are the same)
	 * @throws {Error} if renaming fails, details are set in the error message
	 */
	async function rename(): Promise<boolean> {
		if (renamingNode.value === undefined) {
			throw new Error('No node is currently being renamed')
		}

		const node = renamingNode.value
		const oldName = node.basename
		const oldSource = node.source
		const oldEncodedSource = node.encodedSource
		let newName = newNodeName.value.trim()
		if (newName === oldName || pendingSources.has(oldSource)) {
			return false
		}

		const userConfig = useUserConfigStore()
		const selection = useSelectionStore()
		const sourceToDeselect = new Set([oldSource])
		const closeEditor = () => {
			if (renamingNode.value === node) {
				$reset()
			}
		}
		pendingSources.add(oldSource)
		node.status = NodeStatus.LOADING
		try {
			if (userConfig.userConfig.show_dialog_file_extension) {
				const oldExtension = extname(oldName)
				const newExtension = extname(newName)
				// Check for extension change for files
				if (node.type === FileType.File
					&& oldExtension !== newExtension
					&& !(await showFileExtensionDialog(oldExtension, newExtension))) {
					// user selected to use the old extension
					newName = basename(newName, newExtension) + oldExtension
					if (oldName === newName) {
						return false
					}
				}

				if (!userConfig.userConfig.show_hidden
					&& newName.startsWith('.')
					&& !oldName.startsWith('.')
					&& !(await showHiddenFileDialog(newName))) {
					return false
				}
			}

			const target = new URL(oldEncodedSource)
			const path = target.pathname.replace(/\/$/, '')
			target.pathname = path.slice(0, path.lastIndexOf('/') + 1) + encodeURIComponent(newName)
			const destination = target.href
			const [result] = await runFileOperationBatch('move', [{
				source: oldEncodedSource,
				destination,
				fileId: node.fileid,
				sourceEtag: strongEtag(node),
				overwrite: false,
			}], async () => axios({
				method: 'MOVE',
				url: oldEncodedSource,
				headers: { Destination: destination, Overwrite: 'F' },
			}), async () => {
				selection.remove(sourceToDeselect)
				node.rename(newName)
				closeEditor()
				let renamedNode = node
				if (extname(oldName) !== extname(newName)) {
					try {
						renamedNode = await fetchNode(node.path)
					} catch (error) {
						logger.warn('Could not refresh renamed file metadata', { error })
					}
				}
				emit('files:node:moved', { node: renamedNode, oldSource })
				emit('files:node:updated', renamedNode)
				emit('files:node:renamed', renamedNode)
			}, {
				onServerAccepted: () => {
					selection.remove(sourceToDeselect)
					closeEditor()
				},
			})

			if (result?.status === 'succeeded') {
				return true
			}
			if (result?.status === 'skipped') {
				return false
			}
			if (result?.status === 'uncertain') {
				throw new Error(t('files', 'Could not confirm the operation status'))
			}
			if (result?.statusCode === 404) {
				throw new Error(t('files', 'Could not rename "{oldName}", it does not exist any more', { oldName }))
			}
			if (result?.statusCode === 412) {
				throw new Error(t('files', 'The name "{newName}" is already used in the folder "{dir}". Please choose a different name.', {
					newName,
					dir: basename(node.dirname),
				}))
			}
			throw new Error(t('files', 'Could not rename "{oldName}"', { oldName }))
		} finally {
			node.status = undefined
			pendingSources.delete(oldSource)
		}
	}

	/**
	 * Reset the store state
	 */
	function $reset(): void {
		newNodeName.value = ''
		renamingNode.value = undefined
	}

	// Make sure we only register the listeners once
	subscribe('files:node:rename', (node: INode) => {
		renamingNode.value = node
		newNodeName.value = node.basename
	})

	return {
		$reset,

		newNodeName,
		isRenamingNode,
		rename,
		renamingNode,
	}
})

/**
 * Show a dialog asking user for confirmation about changing the file extension.
 *
 * @param oldExtension the old file name extension
 * @param newExtension the new file name extension
 */
async function showFileExtensionDialog(oldExtension: string, newExtension: string): Promise<boolean> {
	return await spawnDialog(
		defineAsyncComponent(() => import('../views/DialogConfirmFileExtension.vue')),
		{ oldExtension, newExtension },
	)
}

/**
 * Show a dialog asking user for confirmation about renaming a file to a hidden file.
 *
 * @param filename - The new filename
 */
async function showHiddenFileDialog(filename: string): Promise<boolean> {
	return await spawnDialog(
		defineAsyncComponent(() => import('../views/DialogConfirmFileHidden.vue')),
		{ filename },
	)
}
