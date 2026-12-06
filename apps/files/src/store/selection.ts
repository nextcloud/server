/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Node } from '@nextcloud/files'
import type { FileSource, SelectionStore } from '../types.ts'

import { NodeStatus } from '@nextcloud/files'
import { defineStore } from 'pinia'
import { takeOpenedFile } from '../utils/fileUtils.ts'
import { useFilesStore } from './files.ts'

export const useSelectionStore = defineStore('selection', {
	state: () => ({
		selected: [],
		lastSelection: [],
		anchor: null,
		serverBusy: new Set<FileSource>(),
		localOperations: new Set<FileSource>(),
	} as SelectionStore & {
		serverBusy: ReadonlySet<FileSource>
		localOperations: ReadonlySet<FileSource>
	}),

	getters: {
		isOperationBusy: (state) => (source: FileSource) => state.serverBusy.has(source) || state.localOperations.has(source),

		isSelectable(): (source: FileSource) => boolean {
			return (source) => !this.isOperationBusy(source) && useFilesStore().getNode(source)?.status !== NodeStatus.LOADING
		},
	},

	actions: {
		setServerBusy(sources: ReadonlySet<FileSource>) {
			this.serverBusy = sources
			this.remove(sources)
		},

		remove(sources: ReadonlySet<FileSource>) {
			const remaining = this.selected.filter((source) => !sources.has(source))
			if (remaining.length !== this.selected.length) {
				this.selected = remaining
			}
			if (this.anchor !== null && sources.has(this.anchor)) {
				this.setAnchor()
			} else if (this.lastSelection.some((source) => sources.has(source))) {
				this.lastSelection = this.lastSelection.filter((source) => !sources.has(source))
			}
		},

		addLocalOperations(sources: FileSource[]) {
			this.localOperations = new Set([...this.localOperations, ...sources])
		},

		removeLocalOperations(sources: ReadonlySet<FileSource>) {
			this.localOperations = new Set([...this.localOperations].filter((source) => !sources.has(source)))
		},

		/**
		 * Set the selection of fileIds
		 *
		 * @param selection Sources to select
		 */
		set(selection = [] as FileSource[]) {
			takeOpenedFile()
			this.selected = [...new Set(selection)].filter((source) => this.isSelectable(source))
		},

		/**
		 * Remember the range anchor by source so it survives a change in sort order.
		 *
		 * @param anchor Source of the anchor for subsequent range selections
		 */
		setAnchor(anchor: FileSource | null = null) {
			const selectableAnchor = anchor !== null && this.isSelectable(anchor) ? anchor : null
			this.lastSelection = selectableAnchor === null ? [] : this.selected
			this.anchor = selectableAnchor
		},

		selectEntry(nodes: readonly Pick<Node, 'source'>[], source: FileSource, { range = false, additive = false }) {
			if (!this.isSelectable(source)) {
				return
			}
			if (range && this.anchor !== null) {
				const anchorIndex = nodes.findIndex((node) => node.source === this.anchor)
				const index = nodes.findIndex((node) => node.source === source)
				if (anchorIndex >= 0 && index >= 0) {
					const start = Math.min(anchorIndex, index)
					const end = Math.max(anchorIndex, index)
					const sources = nodes.slice(start, end + 1).map((node) => node.source).filter(Boolean) as FileSource[]
					this.set(additive ? [...this.lastSelection, ...sources] : sources)
					return
				}
			}

			if (additive && this.selected.includes(source)) {
				this.set(this.selected.filter((selected) => selected !== source))
			} else {
				this.set(additive ? [...this.selected, source] : [source])
			}
			this.setAnchor(source)
		},

		/**
		 * Reset the selection
		 */
		reset() {
			this.set()
			this.setAnchor()
		},
	},
})
