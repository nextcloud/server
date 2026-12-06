<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<tr
		:class="{
			'files-list__row--active': isSelected,
			'files-list__row--single-selection': isOnlySelected,
			'files-list__row--dragover': dragover,
			'files-list__row--loading': isLoading,
		}"
		:style="isCutSource(source.source) ? { opacity: 0.6 } : undefined"
		data-cy-files-list-row
		:data-cy-files-list-row-fileid="fileid"
		:data-cy-files-list-row-name="source.basename"
		:draggable="canDrag"
		class="files-list__row"
		@click.self="onEntrySurfaceClick"
		@dblclick.self="onEntryDoubleClick"
		@contextmenu="onRightClick"
		@dragover="onDragOver"
		@dragleave="onDragLeave"
		@dragstart="onDragStart"
		@dragend="onDragEnd"
		@drop="onDrop">
		<!-- Failed indicator -->
		<span v-if="isFailedSource" class="files-list__row--failed" />

		<!-- Checkbox -->
		<FileEntryCheckbox
			:fileid="fileid"
			:isLoading="isLoading"
			:nodes="nodes"
			:source="source" />

		<!-- Link to file -->
		<td
			class="files-list__row-name"
			data-cy-files-list-row-name
			@click.self="onEntrySurfaceClick"
			@dblclick="onEntryDoubleClick">
			<!-- Icon or preview -->
			<FileEntryPreview
				ref="preview"
				:dragover="dragover"
				:gridMode="true"
				:source="source"
				@auxclick="execDefaultAction"
				@click="onEntryClick" />

			<FileEntryName
				ref="name"
				:basename="basename"
				:extension="extension"
				:source="source"
				@auxclick="execDefaultAction"
				@click="onEntryClick" />
		</td>

		<!-- Mtime -->
		<td
			v-if="!compact && isMtimeAvailable"
			:style="mtimeOpacity"
			class="files-list__row-mtime"
			data-cy-files-list-row-mtime
			@click="onEntryMetadataClick"
			@dblclick="onEntryDoubleClick">
			<NcDateTime
				v-if="mtime"
				ignoreSeconds
				:timestamp="mtime" />
		</td>

		<!-- Actions -->
		<FileEntryActions
			ref="actions"
			v-model:opened="openedMenu"
			:class="`files-list__row-actions-${uniqueId}`"
			:grid-mode="true"
			:is-server-busy="isServerBusy"
			:source="source" />
	</tr>
</template>

<script lang="ts">
import { storeToRefs } from 'pinia'
import { defineComponent } from 'vue'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import FileEntryActions from './FileEntry/FileEntryActions.vue'
import FileEntryCheckbox from './FileEntry/FileEntryCheckbox.vue'
import FileEntryName from './FileEntry/FileEntryName.vue'
import FileEntryPreview from './FileEntry/FileEntryPreview.vue'
import { useFileActions } from '../composables/useFileActions.ts'
import { useFileListWidth } from '../composables/useFileListWidth.ts'
import { useRouteParameters } from '../composables/useRouteParameters.ts'
import { useActionsMenuStore } from '../store/actionsmenu.ts'
import { useActiveStore } from '../store/active.ts'
import { useDragAndDropStore } from '../store/dragging.ts'
import { useFilesStore } from '../store/files.ts'
import { useRenamingStore } from '../store/renaming.ts'
import { isCutSource } from '../composables/useFileClipboard.ts'
import { useSelectionStore } from '../store/selection.ts'
import { useUserConfigStore } from '../store/userconfig.ts'
import FileEntryMixin from './FileEntryMixin.ts'

export default defineComponent({
	name: 'FileEntryGrid',

	components: {
		FileEntryActions,
		FileEntryCheckbox,
		FileEntryName,
		FileEntryPreview,
		NcDateTime,
	},

	mixins: [
		FileEntryMixin,
	],

	inheritAttrs: false,

	// keep in sync with FileEntry.vue
	setup() {
		const actionsMenuStore = useActionsMenuStore()
		const draggingStore = useDragAndDropStore()
		const filesStore = useFilesStore()
		const renamingStore = useRenamingStore()
		const selectionStore = useSelectionStore()
		const { isNarrow } = useFileListWidth()
		const {
			fileId: currentRouteFileId,
		} = useRouteParameters()

		const activeStore = useActiveStore()
		const {
			activeFolder,
			activeNode,
			activeView,
		} = storeToRefs(activeStore)

		const actions = useFileActions()

		return {
			actions,
			actionsMenuStore,
			activeFolder,
			activeNode,
			activeStore,
			activeView,
			currentRouteFileId,
			draggingStore,
			isNarrow,
			filesStore,
			renamingStore,
			selectionStore,
			isCutSource,
			userConfigStore: useUserConfigStore(),
		}
	},

	data() {
		return {
			gridMode: true,
		}
	},
})
</script>
