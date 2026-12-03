<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { RenderedFilesView } from '../services/renderFilesView.ts'

import { getNavigation, View } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { getContents } from '../services/Files.ts'
import { logger } from '../utils/logger.ts'

const props = defineProps<{
	richObject: { path: string, url: string }
	accessible: boolean
	interactive: boolean
}>()
const el = ref<HTMLElement | null>(null)
const failed = ref(false)
const canEmbed = ref(false)
const viewId = 'files-team-folder'
let rendered: RenderedFilesView | undefined

onMounted(() => {
	const render = window.OCP.Files?.renderFilesApp
	const sidebar = document.querySelector<HTMLElement>('[data-files-sidebar-host]')
	if (!props.accessible || !props.interactive || !el.value || !sidebar) {
		return
	}
	if (!render) {
		logger.error('Could not render the team folder: Files is not initialized')
		failed.value = true
		return
	}
	const root = props.richObject.path.replace(/\/+$/, '') || '/'
	const navigation = getNavigation()
	let registered = false
	try {
		navigation.register(new View({
			id: viewId,
			name: t('files', 'Team folder'),
			icon: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M10 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-8z"/></svg>',
			hidden: true,
			getContents: (path, options) => {
				if (path.split('/').includes('..') || (path !== root && !path.startsWith(root === '/' ? root : `${root}/`))) {
					throw new Error('The requested path is outside the team folder')
				}
				return getContents(path, options)
			},
		}))
		registered = true
		rendered = render(el.value, viewId, { rootDir: root, sidebarEl: sidebar })
		canEmbed.value = true
	} catch (error) {
		logger.error('Could not render the team folder', { error })
		if (registered && navigation.views.some((view) => view.id === viewId)) {
			navigation.remove(viewId)
		}
		failed.value = true
	}
})

onBeforeUnmount(() => {
	rendered?.destroy()
	if (rendered && getNavigation().views.some((view) => view.id === viewId)) {
		getNavigation().remove(viewId)
	}
})
</script>

<template>
	<div v-if="!accessible" role="alert">
		{{ t('files', 'This folder cannot be accessed') }}
	</div>
	<div v-else-if="failed" role="alert">
		{{ t('files', 'Could not load the team folder') }}
	</div>
	<div v-else class="team-folder-reference">
		<div ref="el" class="team-folder-reference__content" />
		<a v-if="!canEmbed" :href="richObject.url">{{ t('files', 'Open team folder') }}</a>
	</div>
</template>

<style scoped>
.team-folder-reference,
.team-folder-reference__content {
	height: 100%;
}
</style>
