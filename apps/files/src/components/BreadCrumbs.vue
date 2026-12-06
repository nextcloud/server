<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcBreadcrumbs
		data-cy-files-content-breadcrumbs
		:aria-label="t('files', 'Current directory path')"
		class="files-list__breadcrumbs"
		:class="{ 'files-list__breadcrumbs--with-progress': wrapUploadProgressBar }">
		<!-- Current path sections -->
		<NcBreadcrumb
			v-for="(section, index) in sections"
			:key="section.dir"
			v-bind="section"
			v-model:open="isMenuOpen"
			dir="auto"
			:to="section.to"
			:forceIconText="index === 0 && !isNarrow"
			forceMenu
			:title="titleForSection(index, section)"
			:aria-description="ariaForSection(section)"
			@dragover="onDragOver($event, section.dir)"
			@drop="onDrop($event, section.dir)">
			<template v-if="index === 0" #icon>
				<NcIconSvgWrapper
					:size="20"
					:svg="viewIcon" />
			</template>
			<template v-if="index === sections.length - 1" #menu-icon>
				<NcIconSvgWrapper :path="isMenuOpen ? mdiChevronUp : mdiChevronDown" />
			</template>
			<template v-if="index === sections.length - 1" #default>
				<!-- Sharing button -->
				<NcActionButton v-if="canShare" closeAfterClick @click="openSharingSidebar">
					<template #icon>
						<NcIconSvgWrapper :path="mdiAccountPlus" />
					</template>
					{{ t('files', 'Share') }}
				</NcActionButton>

				<!-- Reload button -->
				<NcActionButton closeAfterClick @click="$emit('reload')">
					<template #icon>
						<NcIconSvgWrapper :path="mdiReload" />
					</template>
					{{ t('files', 'Reload content') }}
				</NcActionButton>
			</template>
		</NcBreadcrumb>

		<!-- Forward the actions slot -->
		<template #actions>
			<slot name="actions" />
		</template>
	</NcBreadcrumbs>
</template>

<script lang="ts">
import type { Node } from '@nextcloud/files'
import type { FileSource } from '../types.ts'

import { mdiAccountPlus, mdiChevronDown, mdiChevronUp, mdiReload } from '@mdi/js'
import HomeSvg from '@mdi/svg/svg/home.svg?raw'
import { getCapabilities } from '@nextcloud/capabilities'
import { showError } from '@nextcloud/dialogs'
import { getSidebar, Permission } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { isPublicShare } from '@nextcloud/sharing/public'
import { basename } from 'path'
import { computed, defineComponent, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcBreadcrumb from '@nextcloud/vue/components/NcBreadcrumb'
import NcBreadcrumbs from '@nextcloud/vue/components/NcBreadcrumbs'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { useFileListWidth } from '../composables/useFileListWidth.ts'
import { useViews } from '../composables/useViews.ts'
import { onDropExternalFiles, onDropInternalFiles, readDroppedFiles } from '../services/DropService.ts'
import { defaultGetContents } from '../services/Files.ts'
import { useActiveStore } from '../store/active.ts'
import { useDragAndDropStore } from '../store/dragging.ts'
import { useFilesStore } from '../store/files.ts'
import { usePathsStore } from '../store/paths.ts'
import { useSelectionStore } from '../store/selection.ts'
import { useUploaderStore } from '../store/uploader.ts'
import { logger } from '../utils/logger.ts'

export default defineComponent({
	name: 'BreadCrumbs',

	components: {
		NcActionButton,
		NcBreadcrumbs,
		NcBreadcrumb,
		NcIconSvgWrapper,
	},

	props: {
		path: {
			type: String,
			default: '/',
		},

		hideUploadProgress: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['reload'],

	setup() {
		const activeStore = useActiveStore()
		const filesStore = useFilesStore()
		const pathsStore = usePathsStore()
		const draggingStore = useDragAndDropStore()
		const selectionStore = useSelectionStore()
		const uploaderStore = useUploaderStore()

		const { isNarrow } = useFileListWidth()
		const views = useViews()

		const isMenuOpen = ref(false)
		watch(() => activeStore.activeFolder, () => {
			isMenuOpen.value = false
		})

		const isSharingEnabled = (getCapabilities() as { files_sharing?: boolean })?.files_sharing !== undefined
		const isPublic = isPublicShare()
		const canShare = computed(() => {
			return isSharingEnabled
				&& !isPublic
				&& activeStore.activeFolder
				&& (activeStore.activeFolder.permissions & Permission.SHARE) !== 0
		})

		return {
			activeStore,
			draggingStore,
			filesStore,
			pathsStore,
			selectionStore,
			uploaderStore,

			canShare,
			isMenuOpen,
			isNarrow,
			views,
			openSharingSidebar,

			mdiAccountPlus,
			mdiChevronDown,
			mdiChevronUp,
			mdiReload,
		}

		/**
		 * Open the sharing sidebar for the current folder
		 */
		function openSharingSidebar() {
			getSidebar().open(activeStore.activeFolder!, 'sharing')
		}
	},

	computed: {
		dirs(): string[] {
			const cumulativePath = (acc: string) => (value: string) => (acc += `${value}/`)
			// Generate a cumulative path for each path segment: ['/', '/foo', '/foo/bar', ...] etc
			const paths: string[] = this.path.split('/').filter(Boolean).map(cumulativePath('/'))
			// Strip away trailing slash
			return ['/', ...paths.map((path: string) => path.replace(/^(.+)\/$/, '$1'))]
		},

		sections() {
			return this.dirs.map((dir: string, index: number) => {
				const source = this.getFileSourceFromPath(dir)
				const node: Node | undefined = source ? this.getNodeFromSource(source) : undefined
				return {
					dir,
					exact: true,
					name: this.getDirDisplayName(dir),
					to: this.getTo(dir, node),
					// disable drop on current directory
					disableDrop: index === this.dirs.length - 1,
				}
			})
		},

		isUploadInProgress(): boolean {
			return this.uploaderStore.queue.length !== 0
		},

		// Hide breadcrumbs if an upload is ongoing
		wrapUploadProgressBar(): boolean {
			// if an upload is ongoing, and on small screens / mobile, then
			// show the progress bar for the upload below breadcrumbs
			return !this.hideUploadProgress && this.isUploadInProgress && this.isNarrow
		},

		// used to show the views icon for the first breadcrumb
		viewIcon(): string {
			return this.activeStore.activeView?.icon ?? HomeSvg
		},

		selectedFiles() {
			return this.selectionStore.selected as FileSource[]
		},

		draggingFiles() {
			return this.draggingStore.dragging as FileSource[]
		},
	},

	methods: {
		getNodeFromSource(source: FileSource): Node | undefined {
			return this.filesStore.getNode(source)
		},

		getFileSourceFromPath(path: string): FileSource | null {
			return (this.activeStore.activeView && this.pathsStore.getPath(this.activeStore.activeView.id, path)) ?? null
		},

		getDirDisplayName(path: string): string {
			if (path === '/') {
				return this.activeStore.activeView?.name || t('files', 'Home')
			}

			const source = this.getFileSourceFromPath(path)
			const node = source ? this.getNodeFromSource(source) : undefined
			return node?.displayname || basename(path)
		},

		getTo(dir: string, node?: Node): Record<string, unknown> {
			if (dir === '/') {
				return {
					...this.$route,
					params: { view: this.activeStore.activeView?.id },
					query: {},
				}
			}
			if (node === undefined) {
				const view = this.views.find((view) => view.params?.dir === dir)
				return {
					...this.$route,
					params: { fileid: view?.params?.fileid ?? '' },
					query: { dir },
				}
			}
			return {
				...this.$route,
				params: { fileid: String(node.fileid) },
				query: { dir: node.path },
			}
		},

		onDragOver(event: DragEvent, path: string) {
			if (!event.dataTransfer) {
				return
			}

			// Cannot drop on the current directory
			if (path === this.dirs[this.dirs.length - 1]) {
				event.dataTransfer.dropEffect = 'none'
				return
			}

			// Handle copy/move drag and drop
			if (event.ctrlKey) {
				event.dataTransfer.dropEffect = 'copy'
			} else {
				event.dataTransfer.dropEffect = 'move'
			}
		},

		async onDrop(event: DragEvent, path: string) {
			// skip if native drop like text drag and drop from files names
			if (!this.draggingFiles && !event.dataTransfer?.items?.length) {
				return
			}

			// Do not stop propagation, so the main content
			// drop event can be triggered too and clear the
			// dragover state on the DragAndDropNotice component.
			event.preventDefault()

			// Caching the selection
			const selection = this.draggingFiles
			const view = this.activeStore.activeView
			const items = [...event.dataTransfer?.items || []] as DataTransferItem[]

			// We need to process the dataTransfer ASAP before the
			// browser clears it. This is why we cache the items too.
			const fileTree = await readDroppedFiles(items)
			if (!fileTree) {
				return
			}

			const isExternalDrop = fileTree.contents.length > 0 || Boolean(fileTree.unreadableEntries?.length)
			const controller = new AbortController()
			const contents = isExternalDrop
				? await view?.getContents(path, { signal: controller.signal })
				: await defaultGetContents(path, { signal: controller.signal })
			const folder = contents?.folder
			if (!folder) {
				showError(this.t('files', 'Target folder does not exist any more'))
				return
			}

			const canDrop = (folder.permissions & Permission.CREATE) !== 0
			const isCopy = event.ctrlKey

			// If another button is pressed, cancel it. This
			// allows cancelling the drag with the right click.
			if (!canDrop || event.button !== 0) {
				return
			}

			logger.debug('Dropped', { event, folder, selection, fileTree })

			// Check whether we're uploading files
			if (isExternalDrop) {
				await onDropExternalFiles(fileTree, folder, contents.contents)
				return
			}

			// Else we're moving/copying files
			const nodes = selection.map((source) => this.filesStore.getNode(source)) as Node[]
			const results = await onDropInternalFiles(nodes, folder, contents.contents, isCopy)

			const completed = new Set(selection.filter((_, index) => results[index] === true))
			if (this.selectedFiles.some((source) => completed.has(source))) {
				this.selectionStore.set(this.selectedFiles.filter((source) => !completed.has(source)))
				this.selectionStore.setAnchor(null)
			}
		},

		titleForSection(index, section) {
			if (section?.to?.query?.dir === this.$route.query.dir) {
				return t('files', 'Reload current directory')
			} else if (index === 0) {
				return t('files', 'Go to the "{dir}" directory', section)
			}
		},

		ariaForSection(section) {
			if (section?.to?.query?.dir === this.$route.query.dir) {
				return t('files', 'Reload current directory')
			}
		},

		t,
	},
})
</script>

<style lang="scss" scoped>
.files-list__breadcrumbs {
	// Take as much space as possible
	flex: 1 1 100% !important;
	width: 100%;
	height: 100%;
	margin: 0;
	min-width: 0;

	:deep() {
		a {
			cursor: pointer !important;
		}
	}

	&--with-progress {
		flex-direction: column !important;
		align-items: flex-start !important;
	}
}
</style>
