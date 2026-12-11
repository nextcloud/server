<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="node" class="versions-tab__container">
		<VirtualScrolling
			:sections="sections"
			:headerHeight="0">
			<template #default="{ visibleSections }">
				<ul :aria-label="t('files_versions', 'File versions')" data-files-versions-versions-list>
					<template v-if="visibleSections.length === 1">
						<VersionEntry
							v-for="(row) of visibleSections[0].rows"
							:key="row.items[0].version.mtime"
							:canView="canView"
							:canCompare="canCompare"
							:loadPreview="active"
							:version="row.items[0].version"
							:node="node"
							:isCurrent="row.items[0].version.mtime === currentVersionMtime"
							:isFirstVersion="row.items[0].version.mtime === initialVersionMtime"
							@click="openVersion"
							@compare="compareVersion"
							@restore="handleRestore"
							@labelUpdateRequest="handleLabelUpdateRequest(row.items[0].version)"
							@delete="handleDelete" />
					</template>
				</ul>
			</template>
			<template #loader>
				<NcLoadingIcon v-if="loading" class="files-list-viewer__loader" />
			</template>
		</VirtualScrolling>
		<VersionLabelDialog
			v-if="editedVersion"
			v-model:open="showVersionLabelForm"
			:label="editedVersion.label"
			@update:label="handleLabelUpdate" />
	</div>
</template>

<script lang="ts" setup>
import type { IFile, IFolder, INode, IView } from '@nextcloud/files'
import type { Version } from '../utils/versions.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import { getViewer, canCompare as viewerCanCompare, canView as viewerCanView } from '@nextcloud/viewer'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import { watchDebounced } from '@vueuse/core'
import { computed, ref, watch } from 'vue'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import VersionEntry from '../components/VersionEntry.vue'
import VersionLabelDialog from '../components/VersionLabelDialog.vue'
import VirtualScrolling from '../components/VirtualScrolling.vue'
import logger from '../utils/logger.ts'
import { deleteVersion, fetchVersions, restoreVersion, setVersionLabel, versionToNode } from '../utils/versions.ts'
import { fetchNode } from '~/apps/files/src/services/WebdavClient.ts'

const props = defineProps<{
	active: boolean
	node: INode

	// eslint-disable-next-line vue/no-unused-properties -- part of the SidebarTab interface but we do not need it
	folder?: IFolder
	// eslint-disable-next-line vue/no-unused-properties -- part of the SidebarTab interface but we do not need it
	view?: IView
}>()

const isMobile = useIsMobile()
const versions = ref<Version[]>([])
const loading = ref(false)
const showVersionLabelForm = ref(false)
const editedVersion = ref<Version | null>(null)

// The mtime of the file on the server when the versions were loaded,
// which tells the current version apart from the others
const currentVersionMtime = ref(toVersionMtime(props.node))
// Only the latest request may update the list when the node changes quickly
let lastLoadId = 0

/**
 * Order versions by mtime.
 * Put the current version at the top.
 */
const orderedVersions = computed(() => {
	return [...versions.value].sort((a, b) => {
		if (!props.node) {
			return 0
		}

		if (a.mtime === currentVersionMtime.value) {
			return -1
		} else if (b.mtime === currentVersionMtime.value) {
			return 1
		} else {
			return b.mtime - a.mtime
		}
	})
})

const sections = computed(() => {
	const rows = orderedVersions.value.map((version) => ({
		key: version.mtime.toString(),
		height: 68,
		sectionKey: 'versions',
		items: [{ id: version.mtime.toString(), version }],
	}))
	return [{ key: 'versions', rows, height: 68 * orderedVersions.value.length }]
})

/**
 * Return the mtime of the first version to display "Initial version" label
 */
const initialVersionMtime = computed(() => {
	return versions.value
		.map((version) => version.mtime)
		.reduce((a, b) => Math.min(a, b))
})

const canView = computed(() => props.node !== null && viewerCanView(props.node))

// Comparison puts two files side by side, which needs the width for it, and
// is only offered where the handler showing the file says it means
// something: two pictures or two documents, not two clips playing at once.
const canCompare = computed(() => !isMobile.value
	&& props.node !== null
	&& viewerCanCompare(props.node))

// When the id changed we immediately show changes
watch(() => props.node.id, loadVersions, { immediate: true })
// On mtime changes we debounce to prevent too many requests,
// and skip those the versions were already loaded for
watchDebounced(() => props.node.mtime?.getTime(), () => {
	if (toVersionMtime(props.node) !== currentVersionMtime.value) {
		loadVersions()
	}
}, { debounce: 600 })

/**
 * Load versions for the current node
 */
async function loadVersions() {
	const loadId = ++lastLoadId
	const node = props.node
	try {
		loading.value = true
		const currentNode = await fetchCurrentNode(node)
		const fetchedVersions = await fetchVersions(currentNode)
		if (loadId !== lastLoadId) {
			return
		}

		currentVersionMtime.value = toVersionMtime(currentNode)
		versions.value = fetchedVersions

		// Nodes from the sharing views are built from share data and have no etag:
		// a node fetched over WebDAV would drop their share attributes
		if (currentNode !== node && node.attributes.etag) {
			emit('files:node:updated', currentNode)
		}
	} finally {
		if (loadId === lastLoadId) {
			loading.value = false
		}
	}
}

/**
 * Get the node as it is on the server, as the file can have changed since
 * the given node was loaded, e.g. by a background job while the file list
 * was open.
 *
 * @param node - The node to check
 * @return The node fetched from the server, or the given one if it is up to date or cannot be fetched
 */
async function fetchCurrentNode(node: INode): Promise<INode> {
	try {
		const currentNode = await fetchNode(node.path)
		if (toVersionMtime(currentNode) !== toVersionMtime(node)
			|| (node.attributes.etag && currentNode.attributes.etag !== node.attributes.etag)) {
			logger.debug('The file changed on the server', { node: currentNode })
			return currentNode
		}
	} catch (exception) {
		logger.warn('Could not check whether the file changed on the server', { exception })
	}
	return node
}

/**
 * Get the mtime of a node as versions report it, in whole seconds.
 *
 * @param node - The node
 */
function toVersionMtime(node: INode): number {
	return Math.floor((node.mtime?.getTime() ?? 0) / 1000) * 1000
}

/**
 * Handle restored event from Version.vue
 *
 * @param version The version to restore
 */
async function handleRestore(version: Version) {
	if (!props.node) {
		return
	}

	// Update local copy of fileInfo as rendering depends on it.
	const restoredNode = props.node.clone()
	restoredNode.attributes.etag = version.etag
	restoredNode.size = version.size
	restoredNode.mtime = new Date(version.mtime)

	const restoreStartedEventState = {
		preventDefault: false,
		node: restoredNode,
		version,
	}
	emit('files_versions:restore:requested', restoreStartedEventState)
	if (restoreStartedEventState.preventDefault) {
		return
	}

	try {
		await restoreVersion(version)
		if (version.label) {
			showSuccess(t('files_versions', `${version.label} restored`))
		} else if (version.mtime === initialVersionMtime.value) {
			showSuccess(t('files_versions', 'Initial version restored'))
		} else {
			showSuccess(t('files_versions', 'Version restored'))
		}
		currentVersionMtime.value = version.mtime
		emit('files:node:updated', restoredNode)
		emit('files_versions:restore:restored', { node: restoredNode, version })
		loadVersions()
	} catch {
		showError(t('files_versions', 'Could not restore version'))
		emit('files_versions:restore:failed', version)
	}
}

/**
 * Handle label-updated event from Version.vue
 *
 * @param version The version to update
 */
function handleLabelUpdateRequest(version: Version) {
	showVersionLabelForm.value = true
	editedVersion.value = version
}

/**
 * Handle label-updated event from Version.vue
 *
 * @param newLabel The new label
 */
async function handleLabelUpdate(newLabel: string) {
	if (editedVersion.value === null) {
		throw new Error('editedVersion should be set at that point')
	}

	const oldLabel = editedVersion.value.label
	editedVersion.value.label = newLabel
	showVersionLabelForm.value = false

	try {
		await setVersionLabel(editedVersion.value, newLabel)
		editedVersion.value = null
	} catch (exception) {
		editedVersion.value!.label = oldLabel
		showError(t('files_versions', 'Could not set version label'))
		logger.error('Could not set version label', { exception })
	}
}

/**
 * Handle deleted event from Version.vue
 *
 * @param version The version to delete
 */
async function handleDelete(version: Version) {
	const index = versions.value.indexOf(version)
	versions.value.splice(index, 1)

	try {
		await deleteVersion(version)
	} catch {
		versions.value.push(version)
		showError(t('files_versions', 'Could not delete version'))
	}
}

/**
 * @param version - The version to open
 */
function openVersion(version: Version) {
	if (props.node === null) {
		return
	}

	// The newest version is the file itself, which opens as it normally would
	if (version.mtime === currentVersionMtime.value) {
		getViewer().open([props.node as IFile], props.node as IFile)
		return
	}

	// The sidebar resolves a file by its dav source and a version is not
	// one it can find there
	const versionNode = versionToNode(version, props.node)
	getViewer().open([versionNode], versionNode, { enableSidebar: false })
}

/**
 * @param version - The version to compare
 */
function compareVersion(version: Version) {
	getViewer().compare(props.node as IFile, versionToNode(version, props.node))
}
</script>

<style lang="scss">
.versions-tab__container {
	height: 100%;
}
</style>
