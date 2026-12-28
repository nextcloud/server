<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppContent :pageHeading="pageHeading" data-cy-files-content>
		<div class="files-list__header" :class="{ 'files-list__header--public': isPublic }">
			<!-- Uploader -->
			<Teleport :disabled="!isNarrow" to="body">
				<NcUploadPicker
					v-if="canUpload && !isQuotaExceeded && currentFolder"
					:actions="newFileMenuActions"
					directory
					:iconOnly="isNarrow"
					class="files-list__header-upload-button"
					:class="{ 'files-list__header-upload-button--narrow': isNarrow }"
					:content="getContent"
					:destination="currentFolder"
					:disabled="showingCachedContents"
					multiple
					variant="primary"
					data-cy-upload-picker
					@finished="fetchContent"
					@upload:finished="onUploadFinished" />
			</Teleport>

			<!-- Current folder breadcrumbs -->
			<BreadCrumbs :path="directory" @reload="fetchContent" />

			<!-- Loading indicator -->
			<NcLoadingIcon
				v-if="isRefreshing"
				class="files-list__refresh-icon"
				:name="t('files', 'File list is reloading')" />

			<!-- File list actions (global actions like restore all files from trashbin) -->
			<NcActions
				class="files-list__header-actions"
				:inline="1"
				variant="tertiary"
				forceName>
				<NcActionButton
					v-for="action in enabledFileListActions"
					:key="action.id"
					:disabled="!!loadingAction"
					:data-cy-files-list-action="action.id"
					closeAfterClick
					@click="execFileListAction(action)">
					<template #icon>
						<NcLoadingIcon v-if="loadingAction === action.id" :size="18" />
						<NcIconSvgWrapper
							v-else-if="action.iconSvgInline !== undefined && currentView"
							:svg="action.iconSvgInline(currentView /* TODO: FIXME */)" />
					</template>
					{{ actionDisplayName(action) }}
				</NcActionButton>
			</NcActions>

			<!-- Filters thats can be applied to the file list -->
			<FileListFilters />

			<!-- Grid view toggle -->
			<NcButton
				v-if="enableGridView"
				:aria-label="gridViewButtonLabel"
				:title="gridViewButtonLabel"
				class="files-list__header-grid-button"
				variant="tertiary"
				@click="toggleGridView">
				<template #icon>
					<ListViewIcon v-if="userConfig.grid_view" />
					<ViewGridIcon v-else />
				</template>
			</NcButton>
		</div>

		<!-- Drag and drop notice -->
		<DragAndDropNotice v-if="!loading && canUpload && currentFolder" :currentFolder />

		<!--
			Initial current view loading0. This should never happen,
			views are supposed to be registered far earlier in the lifecycle.
			In case the URL is bad or a view is missing, we show a loading icon.
		-->
		<NcLoadingIcon
			v-if="!currentView"
			class="files-list__loading-icon"
			:size="38"
			:name="t('files', 'Loading current folder')" />

		<!-- File list - always mounted -->
		<FilesListVirtual
			v-else
			ref="filesListVirtual"
			:navigating="navigating"
			:currentFolder
			:currentView
			:nodes="dirContentsSorted"
			:summary="summary">
			<template #empty>
				<!-- Initial loading -->
				<NcLoadingIcon
					v-if="loading && !isRefreshing"
					class="files-list__loading-icon"
					:size="38"
					:name="t('files', 'Loading current folder')" />

				<!-- Empty due to error -->
				<NcEmptyContent v-else-if="error" :name="error" data-cy-files-content-error>
					<template #action>
						<NcButton variant="secondary" @click="fetchContent">
							<template #icon>
								<IconReload :size="20" />
							</template>
							{{ t('files', 'Retry') }}
						</NcButton>
					</template>
					<template #icon>
						<IconAlertCircleOutline />
					</template>
				</NcEmptyContent>

				<!-- Custom empty view -->
				<div v-else-if="currentView?.emptyView" class="files-list__empty-view-wrapper">
					<div ref="customEmptyView" />
				</div>

				<!-- Default empty directory view -->
				<NcEmptyContent
					v-else
					:name="currentView?.emptyTitle || t('files', 'No files in here')"
					:description="currentView?.emptyCaption || t('files', 'Upload some content or sync with your devices!')"
					data-cy-files-content-empty>
					<template v-if="directory !== '/'" #action>
						<!-- Uploader -->
						<NcUploadPicker
							v-if="canUpload && !isQuotaExceeded"
							:actions="newFileMenuActions"
							directory
							class="files-list__header-upload-button"
							:content="getContent"
							:destination="currentFolder"
							:disabled="showingCachedContents"
							multiple
							data-cy-upload-picker />
						<NcButton v-else :to="toPreviousDir" variant="primary">
							{{ t('files', 'Go back') }}
						</NcButton>
					</template>
					<template #icon>
						<NcIconSvgWrapper :svg="currentView?.icon" />
					</template>
				</NcEmptyContent>
			</template>
		</FilesListVirtual>
	</NcAppContent>
</template>

<script lang="ts">
import type { ContentsWithRoot, IFileListAction, IFolder, INode, IView, Node } from '@nextcloud/files'
import type { IUpload } from '@nextcloud/files/upload'
import type { ComponentPublicInstance } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import type { UserConfig } from '../types.ts'

import { showError, showSuccess, showWarning } from '@nextcloud/dialogs'
import { emit, subscribe, unsubscribe } from '@nextcloud/event-bus'
import { FileType, Permission, sortNodes } from '@nextcloud/files'
import { UploadStatus } from '@nextcloud/files/upload'
import { loadState } from '@nextcloud/initial-state'
import { translate as t } from '@nextcloud/l10n'
import { basename, dirname, join } from '@nextcloud/paths'
import { ShareType } from '@nextcloud/sharing'
import { useThrottleFn } from '@vueuse/core'
import { normalize, relative } from 'path'
import { computed, defineComponent, nextTick, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcUploadPicker from '@nextcloud/vue/components/NcUploadPicker'
import IconAlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import ListViewIcon from 'vue-material-design-icons/FormatListBulletedSquare.vue'
import IconReload from 'vue-material-design-icons/Reload.vue'
import ViewGridIcon from 'vue-material-design-icons/ViewGridOutline.vue'
import BreadCrumbs from '../components/BreadCrumbs.vue'
import DragAndDropNotice from '../components/DragAndDropNotice.vue'
import FileListFilters from '../components/FileListFilter/FileListFilters.vue'
import FilesListVirtual from '../components/FilesListVirtual.vue'
import { useFilesSorting } from '../composables/filesSorting.ts'
import { useEnabledFileListActions } from '../composables/useFileListActions.ts'
import { useFileListWidth } from '../composables/useFileListWidth.ts'
import { useNewFileMenuActions } from '../composables/useNewFileMenuActions.ts'
import { useRouteParameters } from '../composables/useRouteParameters.ts'
import { getClipboardImages, shouldIgnoreClipboardPaste, uploadClipboardImages } from '../services/ClipboardUploadService.ts'
import { canShowCachedListing, deleteCachedListing, getCachedListing, getCachedOnlySources, setCachedListing } from '../services/FolderCache.ts'
import { fetchNode } from '../services/WebdavClient.ts'
import { useActiveStore } from '../store/active.ts'
import { useFilesStore } from '../store/files.ts'
import { useFiltersStore } from '../store/filters.ts'
import { usePathsStore } from '../store/paths.ts'
import { useSelectionStore } from '../store/selection.ts'
import { useSidebarStore } from '../store/sidebar.ts'
import { useUploaderStore } from '../store/uploader.ts'
import { useUserConfigStore } from '../store/userconfig.ts'
import { useViewConfigStore } from '../store/viewConfig.ts'
import { humanizeWebDAVError } from '../utils/davUtils.ts'
import { defaultView } from '../utils/filesViews.ts'
import { getSummaryFor } from '../utils/fileUtils.ts'
import { logger } from '../utils/logger.ts'

export default defineComponent({
	name: 'FilesList',

	components: {
		BreadCrumbs,
		DragAndDropNotice,
		FileListFilters,
		FilesListVirtual,
		ListViewIcon,
		NcAppContent,
		NcActions,
		NcActionButton,
		NcButton,
		NcEmptyContent,
		NcIconSvgWrapper,
		NcLoadingIcon,
		NcUploadPicker,
		ViewGridIcon,
		IconAlertCircleOutline,
		IconReload,
	},

	props: {
		isPublic: {
			type: Boolean,
			default: false,
		},
	},

	setup() {
		const sidebar = useSidebarStore()
		const activeStore = useActiveStore()
		const filesStore = useFilesStore()
		const filtersStore = useFiltersStore()
		const pathsStore = usePathsStore()
		const selectionStore = useSelectionStore()
		const uploaderStore = useUploaderStore()
		const userConfigStore = useUserConfigStore()
		const viewConfigStore = useViewConfigStore()

		const { isNarrow } = useFileListWidth()
		const { directory, fileId } = useRouteParameters()

		const enableGridView = (loadState('core', 'config', [])['enable_non-accessible_features'] ?? true)

		const currentView = computed(() => activeStore.activeView)
		const currentFolder = computed(() => activeStore.activeFolder)
		const dirContents = computed<INode[]>(() => {
			const sources = (currentFolder.value as { _children?: string[] })?._children ?? []
			return sources.map(filesStore.getNode)
				.filter(Boolean) as INode[]
		})

		const enabledFileListActions = useEnabledFileListActions(
			currentFolder,
			dirContents,
			currentView,
		)

		const newFileMenuActions = useNewFileMenuActions(currentFolder, dirContents)

		// wait until the current folder is set up to notifiy the list is initialized
		const stopWatching = watch(currentFolder, () => {
			if (currentFolder.value.fileid !== undefined && currentFolder.value.fileid! > 0) {
				nextTick(async () => emit('files:list:initialized'))
				stopWatching()
			}
		}, { immediate: true })

		return {
			currentFolder,
			currentView,
			dirContents,
			directory,
			enabledFileListActions,
			fileId,
			isNarrow,
			newFileMenuActions,

			sidebar,
			activeStore,
			filesStore,
			filtersStore,
			pathsStore,
			selectionStore,
			uploaderStore,
			userConfigStore,
			viewConfigStore,

			...useFilesSorting(),

			// non reactive data
			enableGridView,
			ShareType,
			t,
		}
	},

	data() {
		return {
			initialized: false,

			loading: true,
			loadingAction: null as string | null,
			navigating: false,
			error: null as string | null,
			// The listing on screen comes from the folder cache, the server did not answer yet.
			// Uploads and new files check for conflicts against it, so they wait for the fresh one.
			showingCachedContents: false,
			controller: new AbortController(),
			promise: null as Promise<ContentsWithRoot> | null,

			dirContentsFiltered: [] as INode[],
		}
	},

	computed: {
		/**
		 * Get a callback function for the uploader to fetch directory contents for conflict resolution
		 */
		getContent() {
			const view = this.currentView!
			return async (path?: string) => {
				// as the path is allowed to be undefined we need to normalize the path ('//' to '/')
				const normalizedPath = normalize(`${this.currentFolder?.path ?? ''}/${path ?? ''}`)
				// Try cache first
				const nodes = this.filesStore.getNodesByPath(view.id, normalizedPath)
				if (nodes.length > 0) {
					return nodes
				}
				// If not found in the files store (cache)
				// use the current view to fetch the content for the requested path
				const controller = new AbortController()
				return (await view.getContents(normalizedPath, { signal: controller.signal })).contents
			}
		},

		userConfig(): UserConfig {
			return this.userConfigStore.userConfig
		},

		pageHeading(): string {
			const title = this.currentView?.name ?? t('files', 'Files')

			if (this.currentFolder === undefined || this.directory === '/') {
				return title
			}
			return `${this.currentFolder.displayname} - ${title}`
		},

		/**
		 * The current directory contents.
		 */
		dirContentsSorted(): INode[] {
			if (!this.currentView) {
				return []
			}

			const customColumn = (this.currentView?.columns || [])
				.find((column) => column.id === this.sortingMode)

			// Custom column must provide their own sorting methods
			if (customColumn?.sort && typeof customColumn.sort === 'function') {
				const results = [...this.dirContentsFiltered].sort(customColumn.sort)
				return this.isAscSorting ? results : results.reverse()
			}

			const nodes = sortNodes(this.dirContentsFiltered, {
				sortFavoritesFirst: this.userConfig.sort_favorites_first,
				sortFoldersFirst: this.userConfig.sort_folders_first,
				sortingMode: this.sortingMode,
				sortingOrder: this.isAscSorting ? 'asc' : 'desc',
			})

			// TODO upstream this
			if (this.currentView.id === 'files') {
				nodes.sort((a, b) => {
					const aa = relative(a.source, this.currentFolder!.source) === '..'
					const bb = relative(b.source, this.currentFolder!.source) === '..'
					if (aa && bb) {
						return 0
					} else if (aa) {
						return -1
					}
					return 1
				})
			}

			return nodes
		},

		/**
		 * The current directory is empty.
		 */
		isEmptyDir(): boolean {
			return this.dirContents.length === 0
		},

		/**
		 * We are refreshing the current directory.
		 * But we already have a cached version of it
		 * that is not empty.
		 */
		isRefreshing(): boolean {
			return this.currentFolder !== undefined
				&& !this.isEmptyDir
				&& this.loading
		},

		/**
		 * Route to the previous directory.
		 */
		toPreviousDir(): RouteLocationRaw {
			const dir = this.directory.split('/').slice(0, -1).join('/') || '/'
			return { ...this.$route, query: { dir } }
		},

		gridViewButtonLabel() {
			return this.userConfig.grid_view
				? t('files', 'Switch to list view')
				: t('files', 'Switch to grid view')
		},

		/**
		 * Check if the current folder has create permissions
		 */
		canUpload() {
			return this.currentFolder && (this.currentFolder.permissions & Permission.CREATE) !== 0
		},

		isQuotaExceeded() {
			return this.currentFolder?.attributes?.['quota-available-bytes'] === 0
		},

		cantUploadLabel() {
			if (this.isQuotaExceeded) {
				return t('files', 'You have used your space quota and cannot upload files anymore.')
			} else if (!this.canUpload) {
				return t('files', 'You do not have permission to upload or create files here.')
			}
			return null
		},

		showCustomEmptyView() {
			return !this.loading && this.isEmptyDir && this.currentView?.emptyView !== undefined
		},

		/**
		 * Using the filtered content if filters are active
		 */
		summary() {
			const hidden = this.dirContents.length - this.dirContentsFiltered.length
			return getSummaryFor(this.dirContentsFiltered, hidden)
		},

		debouncedFetchContent() {
			return useThrottleFn(this.fetchContent, 800, true)
		},
	},

	watch: {
		/**
		 * Handle rendering the custom empty view
		 *
		 * @param show The current state if the custom empty view should be rendered
		 */
		showCustomEmptyView(show: boolean) {
			if (show) {
				this.$nextTick(() => {
					const el = this.$refs.customEmptyView as HTMLDivElement
					// We can cast here because "showCustomEmptyView" assets that current view is set
					this.currentView!.emptyView!(el)
				})
			}
		},

		currentView(newView, oldView) {
			if (newView?.id === oldView?.id) {
				return
			}

			logger.debug('View changed', { newView, oldView })
			this.navigating = true
			this.selectionStore.reset()
			this.fetchContent()
		},

		directory(newDir, oldDir) {
			logger.debug('Directory changed', { newDir, oldDir })
			// TODO: preserve selection on browsing?
			this.selectionStore.reset()
			this.sidebar.close()
			this.fetchContent()

			// Scroll to top, force virtual scroller to re-render
			const filesListVirtual = this.$refs?.filesListVirtual as ComponentPublicInstance<typeof FilesListVirtual> | undefined
			if (filesListVirtual?.$el) {
				filesListVirtual.$el.scrollTop = 0
			}
		},

		dirContents(contents) {
			logger.debug('Directory contents changed', { view: this.currentView, folder: this.currentFolder, contents })
			emit('files:list:updated', { view: this.currentView, folder: this.currentFolder, contents })
			// Also refresh the filtered content
			this.filterDirContent()
		},
	},

	async mounted() {
		document.addEventListener('paste', this.onClipboardPaste)
		subscribe('files:node:updated', this.onUpdatedNode)

		// reload on settings change
		subscribe('files:config:updated', this.fetchContent)

		// filter content if filter were changed
		subscribe('files:filters:changed', this.filterDirContent)

		subscribe('files:search:updated', this.onUpdateSearch)

		// Finally, fetch the current directory contents
		await this.fetchContent()
		if (this.fileId) {
			// If we have a fileId, let's check if the file exists
			const node = this.dirContents.find((node) => node.fileid?.toString() === this.fileId?.toString())
			// If the file isn't in the current directory nor if
			// the current directory is the file, we show an error
			if (!node && this.currentFolder?.fileid?.toString() !== this.fileId.toString()) {
				showError(t('files', 'The file could not be found'))
			}
		}
	},

	unmounted() {
		unsubscribe('files:node:updated', this.onUpdatedNode)
		unsubscribe('files:config:updated', this.fetchContent)
		unsubscribe('files:filters:changed', this.filterDirContent)
		unsubscribe('files:search:updated', this.onUpdateSearch)
		document.removeEventListener('paste', this.onClipboardPaste)
	},

	methods: {
		onUpdateSearch({ query, scope }) {
			if (query && scope !== 'filter') {
				this.debouncedFetchContent()
			}
		},

		async fetchContent() {
			this.loading = true
			this.error = null
			this.showingCachedContents = false
			const dir = this.directory
			const currentView = this.currentView

			if (!currentView) {
				logger.debug('The current view does not exists or is not ready.', { currentView })

				// If we still haven't a valid view, let's wait for the page to load
				// then try again. Else redirect to the default view
				window.addEventListener('DOMContentLoaded', () => {
					if (!this.currentView) {
						logger.warn('No current view after DOMContentLoaded, redirecting to the default view')
						window.OCP.Files.Router.goToRoute(null, { view: defaultView()! })
					}
				}, { once: true })
				return
			}

			logger.debug('Fetching contents for directory', { dir, currentView })

			// If we have a cancellable promise ongoing, cancel it
			if (this.promise) {
				this.controller.abort()
				logger.debug('Cancelled previous ongoing fetch')
			}

			// Fetch the current dir contents
			this.controller = new AbortController()
			const promise = currentView.getContents(dir, { signal: this.controller.signal })
			this.promise = promise

			// Show the last known listing until the server answers,
			// only when opening a folder that is not loaded yet
			let settled = false
			let cachedSources: string[] = []
			if (this.filesStore.getDirectoryByPath(currentView.id, dir)?._children === undefined) {
				getCachedListing(currentView.id, dir).then((listing) => {
					if (listing && !settled && this.promise === promise && canShowCachedListing(listing, this.fileId)) {
						logger.debug('Showing cached contents', { dir, listing })
						// Nodes already in the store are listed elsewhere too (e.g. favorites), keep them
						cachedSources = listing.contents
							.filter((node) => this.filesStore.getNode(node.source) === undefined)
							.map((node) => node.source)
						this.setContents(currentView, dir, listing.folder, listing.contents)
						this.showingCachedContents = true
						// The cached rows replace the loading skeleton
						this.navigating = false
					}
				})
			}

			try {
				const { folder, contents } = await promise
				settled = true
				logger.debug('Fetched contents', { dir, folder, contents })
				this.dropCachedOnlyNodes(currentView.id, cachedSources, contents)
				this.setContents(currentView, dir, folder, contents)
				setCachedListing(currentView.id, dir, folder, contents)
			} catch (error) {
				settled = true
				logger.error('Error while fetching content', { error })
				this.error = humanizeWebDAVError(error)
				if ((error as { status?: number }).status === 404) {
					deleteCachedListing(currentView.id, dir)
				}
				// Do not keep showing cached contents as if they were current
				if (this.showingCachedContents && this.activeStore.activeFolder) {
					this.dropCachedOnlyNodes(currentView.id, cachedSources, [])
					this.activeStore.activeFolder._children = []
				}
			} finally {
				if (this.promise === promise) {
					this.showingCachedContents = false
				}
				this.loading = false
				this.navigating = false
			}
		},

		/**
		 * Remove the nodes that only the cached listing added to the stores
		 *
		 * @param service - The files view id
		 * @param cachedSources - The sources the cached listing added
		 * @param contents - The fresh contents of the folder
		 */
		dropCachedOnlyNodes(service: string, cachedSources: string[], contents: INode[]) {
			const gone = this.filesStore.getNodes(getCachedOnlySources(cachedSources, contents))
			for (const node of gone) {
				if (node.type === FileType.Folder) {
					this.pathsStore.deletePath(service, node.path)
				}
			}
			this.filesStore.deleteNodes(gone)
		},

		/**
		 * Put a folder listing in the stores and make it the active folder
		 *
		 * @param currentView - The view the listing belongs to
		 * @param dir - The folder path within the view
		 * @param folder - The folder
		 * @param contents - The folder contents
		 */
		setContents(currentView: IView, dir: string, folder: IFolder, contents: INode[]) {
			// Update store
			this.filesStore.updateNodes(contents)

			// Define current directory children
			// TODO: make it more official
			folder._children = contents.map((node) => node.source)

			// If we're in the root dir, define the root
			if (dir === '/') {
				this.filesStore.setRoot({ service: currentView.id, root: folder })
			} else {
				// Otherwise, add the folder to the store
				if (folder.fileid) {
					this.filesStore.updateNodes([folder])
					this.pathsStore.addPath({ service: currentView.id, source: folder.source, path: dir })
				} else {
					// If we're here, the view API messed up
					logger.fatal('Invalid root folder returned', { dir, folder, currentView })
				}
			}

			// Update paths store
			const folders = contents.filter((node) => node.type === 'folder')
			folders.forEach((node) => {
				this.pathsStore.addPath({ service: currentView.id, source: node.source, path: join(dir, node.basename) })
			})

			this.activeStore.activeFolder = folder
		},

		/**
		 * An upload of the upload manager has finished - successfully, failed or cancelled.
		 *
		 * @param upload - The upload that finished
		 */
		onUploadFinished(upload: IUpload) {
			if (upload.status === UploadStatus.FAILED) {
				logger.error('Upload failed', { upload })
				showError(t('files', 'Could not upload "{name}"', { name: basename(upload.source) }))
				return
			}

			// Cancelled uploads are user initiated and do not add any content
			if (upload.status !== UploadStatus.FINISHED) {
				return
			}

			// Let's only refresh the current Folder
			// Navigating to a different folder will refresh it anyway
			if (dirname(upload.source) === this.currentFolder!.source) {
				this.fetchUploadedNode(upload)
			}
		},

		/**
		 * Fetch the uploaded node and add it to the current folder
		 *
		 * @param upload - The finished upload
		 */
		async fetchUploadedNode(upload: IUpload) {
			if (upload.source.endsWith('/')) {
				return
			}

			if ((this.currentFolder!.permissions & Permission.READ) === 0) {
				return
			}

			try {
				const node = await fetchNode(join(this.currentFolder!.path, basename(upload.source)))
				emit('files:node:created', node)
			} catch (error) {
				logger.error('Could not fetch uploaded node', { error, upload })
			}
		},

		/**
		 * Refreshes the current folder on update.
		 *
		 * @param node is the file/folder being updated.
		 */
		onUpdatedNode(node?: Node) {
			if (node?.fileid === this.currentFolder?.fileid) {
				this.fetchContent()
			}
		},

		toggleGridView() {
			this.userConfigStore.update('grid_view', !this.userConfig.grid_view)
		},

		filterDirContent() {
			let nodes: INode[] = this.dirContents
			for (const filter of this.filtersStore.sortedFilters) {
				nodes = filter.filter(nodes)
			}
			this.dirContentsFiltered = nodes
		},

		actionDisplayName(action: IFileListAction): string {
			let displayName = action.id
			try {
				displayName = action.displayName(this.currentView!)
			} catch (error) {
				logger.error('Error while getting action display name', { action, error })
			}
			return displayName
		},

		async execFileListAction(action: IFileListAction) {
			this.loadingAction = action.id

			const displayName = this.actionDisplayName(action)
			try {
				const success = await action.exec({
					view: this.currentView,
					folder: this.currentFolder,
					contents: this.dirContents,
				})
				// If the action returns null, we stay silent
				if (success === null || success === undefined) {
					return
				}

				if (success) {
					showSuccess(t('files', '{displayName}: done', { displayName }))
					return
				}
				showError(t('files', '{displayName}: failed', { displayName }))
			} catch (error) {
				logger.error('Error while executing action', { action, error })
				showError(t('files', '{displayName}: failed', { displayName }))
			} finally {
				this.loadingAction = null
			}
		},

		/**
		 * Upload pasted clipboard images into the current folder.
		 *
		 * @param event - The clipboard paste event
		 */
		async onClipboardPaste(event: ClipboardEvent) {
			if (!this.currentFolder
				|| !this.currentView
				|| this.error
				|| shouldIgnoreClipboardPaste(event)) {
				return
			}

			if (getClipboardImages(event).length === 0) {
				showWarning(t('files', 'We could not find an image in your clipboard'))
				return
			}

			const expectedSource = this.directory === '/'
				? this.filesStore.getRoot(this.currentView.id)?.source
				: this.pathsStore.getPath(this.currentView.id, this.directory)

			if (!expectedSource || expectedSource !== this.currentFolder.source) {
				return
			}

			if (this.cantUploadLabel) {
				event.preventDefault()
				showError(this.cantUploadLabel)
				return
			}

			// Capture the destination and view before uploading.
			const folder = this.currentFolder
			const source = folder.source
			const view = this.currentView
			const directory = this.directory

			await uploadClipboardImages(event, {
				folder,
				getContents: async (path) => {
					const controller = new AbortController()

					const result = await view.getContents(
						join(directory, path),
						{ signal: controller.signal },
					)

					if (!path && result.folder.source !== source) {
						throw new Error('Clipboard upload destination changed')
					}

					return result.contents
				},
			})
		},
	},
})
</script>

<style scoped lang="scss">
:global(.toast-loading-icon) {
	// Reduce start margin (it was made for text but this is an icon)
	margin-inline-start: -4px;
	// 16px icon + 5px on both sides
	min-width: 26px;
}

.app-content {
	// Virtual list needs to be full height and is scrollable
	display: flex;
	overflow: hidden;
	flex-direction: column;
	max-height: 100%;
	position: relative !important;
}

.files-list {
	&__header {
		display: flex;
		gap: var(--default-grid-baseline);
		align-items: center;
		// Do not grow or shrink (vertically)
		flex: 0 0;
		max-width: 100%;
		// Align with the navigation toggle icon
		margin-block: var(--app-navigation-padding, 4px);
		margin-inline: calc(var(--default-clickable-area) + 2 * var(--app-navigation-padding, 4px)) var(--app-navigation-padding, 4px);

		&--public {
			// There is no navigation toggle on public shares
			margin-inline: var(--app-navigation-padding, 4px);
		}

		>* {
			// Do not grow or shrink (horizontally)
			// Only the breadcrumbs shrinks
			flex: 0 0;
		}

		&-actions {
			min-width: fit-content !important;
		}
	}

	&__header-upload-button--narrow {
		// this is teleported to body on narrow screens
		position: fixed;
		inset-block-end: calc(1.5 * var(--default-grid-baseline));
		inset-inline-end: calc(1.5 * var(--default-grid-baseline));
	}

	&__before {
		display: flex;
		flex-direction: column;
		gap: calc(var(--default-grid-baseline) * 2);
		margin-inline: calc(var(--default-clickable-area) + 2 * var(--app-navigation-padding));
	}

	&__empty-view-wrapper {
		display: flex;
		height: 100%;
	}

	&__refresh-icon {
		flex: 0 0 var(--default-clickable-area);
		width: var(--default-clickable-area);
		height: var(--default-clickable-area);
	}

	&__loading-icon {
		margin: auto;
	}
}
</style>
