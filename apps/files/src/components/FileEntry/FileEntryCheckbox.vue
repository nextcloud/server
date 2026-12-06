<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<td
		class="files-list__row-checkbox"
		@keyup.esc.exact="resetSelection">
		<NcLoadingIcon v-if="isLoading" :name="loadingLabel" />
		<NcCheckboxRadioSwitch
			v-else
			:aria-label="ariaLabel"
			:modelValue="isSelected"
			data-cy-files-list-row-checkbox
			@update:modelValue="onSelectionChange" />
	</td>
</template>

<script lang="ts">
import type { Node } from '@nextcloud/files'
import type { PropType } from 'vue'
import type { FileSource } from '../../types.ts'

import { FileType } from '@nextcloud/files'
import { translate as t } from '@nextcloud/l10n'
import { useHotKey } from '@nextcloud/vue/composables/useHotKey'
import { defineComponent } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { useActiveStore } from '../../store/active.ts'
import { useKeyboardStore } from '../../store/keyboard.ts'
import { useSelectionStore } from '../../store/selection.ts'
import { logger } from '../../utils/logger.ts'
import { isFileNavigationTarget } from '../../utils/selectionNavigation.ts'

export default defineComponent({
	name: 'FileEntryCheckbox',

	components: {
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
	},

	props: {
		fileid: {
			type: Number,
			required: true,
		},

		isLoading: {
			type: Boolean,
			default: false,
		},

		nodes: {
			type: Array as PropType<Node[]>,
			required: true,
		},

		source: {
			type: Object as PropType<Node>,
			required: true,
		},
	},

	setup() {
		const selectionStore = useSelectionStore()
		const keyboardStore = useKeyboardStore()
		const activeStore = useActiveStore()

		return {
			activeStore,
			keyboardStore,
			selectionStore,
			t,
		}
	},

	computed: {
		isActive() {
			return this.activeStore.activeNode?.source === this.source.source
		},

		selectedFiles() {
			return this.selectionStore.selected
		},

		isSelected() {
			return this.selectedFiles.includes(this.source.source)
		},

		index() {
			return this.nodes.findIndex((node: Node) => node.source === this.source.source)
		},

		isFile() {
			return this.source.type === FileType.File
		},

		ariaLabel() {
			return this.isFile
				? t('files', 'Toggle selection for file "{displayName}"', { displayName: this.source.basename })
				: t('files', 'Toggle selection for folder "{displayName}"', { displayName: this.source.basename })
		},

		loadingLabel() {
			if (this.selectionStore.isOperationBusy(this.source.source)) {
				return t('files', 'The files are locked')
			}
			return this.isFile
				? t('files', 'File is loading')
				: t('files', 'Folder is loading')
		},
	},

	created() {
		useHotKey((event) => event.key === ' ' && this.isToggleTarget(event), this.onToggleSelect, {
			allowInInput: true,
			stop: true,
			prevent: true,
			ctrl: true,
		})
	},

	methods: {
		onSelectionChange(selected: boolean, range = this.keyboardStore.shiftKey) {
			if (this.isLoading) {
				return
			}
			const list = this.$el.closest<HTMLElement>('[data-cy-files-list]')
			if (list && !list.contains(document.activeElement)) {
				list.focus({ preventScroll: true })
			}
			const newSelectedIndex = this.index
			const lastSelectedIndex = this.nodes.findIndex((node) => node.source === this.selectionStore.anchor)

			// Get the last selected and select all files in between
			if (range && lastSelectedIndex >= 0 && newSelectedIndex >= 0) {
				const isAlreadySelected = this.selectedFiles.includes(this.source.source)

				const start = Math.min(newSelectedIndex, lastSelectedIndex)
				const end = Math.max(lastSelectedIndex, newSelectedIndex)

				const lastSelection = this.selectionStore.lastSelection
				const filesToSelect = this.nodes
					.map((file) => file.source)
					.slice(start, end + 1)
					.filter(Boolean) as FileSource[]

				// If already selected, update the new selection _without_ the current file
				const selection = [...lastSelection, ...filesToSelect]
					.filter((source) => !isAlreadySelected || source !== this.source.source)

				logger.debug('Shift key pressed, selecting all files in between', { start, end, filesToSelect, isAlreadySelected })
				// Preserve the anchor for further Shift selections.
				this.selectionStore.set(selection)
				return
			}

			const selection = selected
				? [...this.selectedFiles, this.source.source]
				: this.selectedFiles.filter((source) => source !== this.source.source)

			logger.debug('Updating selection', { selection })
			this.selectionStore.set(selection)
			this.selectionStore.setAnchor(this.source.source as FileSource)
		},

		resetSelection() {
			this.selectionStore.reset()
		},

		isToggleTarget(event: KeyboardEvent): boolean {
			if (this.activeStore.isFolderNavigating || this.isLoading
				|| event.isComposing || event.defaultPrevented || !isFileNavigationTarget(event.target)) {
				return false
			}

			const focusedRow = event.target.closest('[data-cy-files-list-row-fileid]')
			if (focusedRow) {
				return focusedRow === this.$el.parentElement
			}
			return this.selectedFiles.length === 1 ? this.isSelected : this.isActive
		},

		onToggleSelect(event: KeyboardEvent) {
			logger.debug('Toggling selection for file', { source: this.source })
			this.onSelectionChange(!this.isSelected, event.shiftKey)
		},
	},
})
</script>
