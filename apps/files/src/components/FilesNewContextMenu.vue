<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup lang="ts">
import type { Entry, Folder, Node } from '@nextcloud/files'

import FolderUploadSvg from '@mdi/svg/svg/folder-upload-outline.svg?raw'
import UploadSvg from '@mdi/svg/svg/tray-arrow-up.svg?raw'
import { getNewFileMenuEntries, NewMenuEntryCategory } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

const props = defineProps<{
	destination: Folder
	content: () => Promise<Node[]>
	x: number
	y: number
}>()
const emit = defineEmits<{
	upload: [folders: boolean]
	close: []
}>()

const open = ref(false)
const supportsFolders = 'webkitdirectory' in document.createElement('input')
const entries = computed(() => getNewFileMenuEntries(props.destination))
const uploadEntries = computed(() => entries.value.filter((entry) => entry.category === NewMenuEntryCategory.UploadFromDevice))
const newEntries = computed(() => entries.value.filter((entry) => entry.category === NewMenuEntryCategory.CreateNew))
const otherEntries = computed(() => entries.value.filter((entry) => entry.category === NewMenuEntryCategory.Other))

function setOpen(value: boolean) {
	open.value = value
	if (!value) {
		emit('close')
	}
}

async function run(entry: Entry) {
	const destination = props.destination
	const contents = await props.content().catch(() => [])
	await entry.handler(destination, contents)
}

onMounted(() => {
	open.value = true
})
</script>

<template>
	<div class="files-new-context-menu"
		:style="{ left: `${x}px`, top: `${y}px` }">
		<NcActions
			:aria-label="t('files', 'Create new')"
			:open="open"
			force-menu
			manual-open
			placement="bottom-start"
			@update:open="setOpen">
			<NcActionCaption :name="t('files', 'Upload from device')" />
			<NcActionButton
				close-after-click
				data-cy-upload-picker-menu-entry="upload-file"
				@click="emit('upload', false)">
				<template #icon>
					<NcIconSvgWrapper :svg="UploadSvg" />
				</template>
				{{ t('files', 'Upload files') }}
			</NcActionButton>
			<NcActionButton
				v-if="supportsFolders"
				close-after-click
				data-cy-upload-picker-menu-entry="upload-folder"
				@click="emit('upload', true)">
				<template #icon>
					<NcIconSvgWrapper :svg="FolderUploadSvg" />
				</template>
				{{ t('files', 'Upload folders') }}
			</NcActionButton>

			<NcActionButton
				v-for="entry in uploadEntries"
				:key="entry.id"
				:icon="entry.iconClass"
				close-after-click
				:data-cy-upload-picker-menu-entry="entry.id"
				@click="run(entry)">
				<template v-if="entry.iconSvgInline" #icon>
					<NcIconSvgWrapper :svg="entry.iconSvgInline" />
				</template>
				{{ entry.displayName }}
			</NcActionButton>

			<template v-if="newEntries.length > 0">
				<NcActionSeparator />
				<NcActionCaption :name="t('files', 'Create new')" />
				<NcActionButton
					v-for="entry in newEntries"
					:key="entry.id"
					:icon="entry.iconClass"
					close-after-click
					:data-cy-upload-picker-menu-entry="entry.id"
					@click="run(entry)">
					<template v-if="entry.iconSvgInline" #icon>
						<NcIconSvgWrapper :svg="entry.iconSvgInline" />
					</template>
					{{ entry.displayName }}
				</NcActionButton>
			</template>

			<template v-if="otherEntries.length > 0">
				<NcActionSeparator />
				<NcActionButton
					v-for="entry in otherEntries"
					:key="entry.id"
					:icon="entry.iconClass"
					close-after-click
					:data-cy-upload-picker-menu-entry="entry.id"
					@click="run(entry)">
					<template v-if="entry.iconSvgInline" #icon>
						<NcIconSvgWrapper :svg="entry.iconSvgInline" />
					</template>
					{{ entry.displayName }}
				</NcActionButton>
			</template>
		</NcActions>
	</div>
</template>

<style scoped lang="scss">
.files-new-context-menu {
	position: fixed;
	width: 1px;
	height: 1px;
	pointer-events: none;

	:deep(.action-item__menutoggle) {
		width: 1px !important;
		min-width: 1px !important;
		height: 1px !important;
		min-height: 1px !important;
		padding: 0 !important;
		opacity: 0;
	}
}
</style>
