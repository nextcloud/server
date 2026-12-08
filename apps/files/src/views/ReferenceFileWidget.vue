<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div v-if="!accessible" class="widget-file widget-file--no-access">
		<span class="widget-file__image widget-file__image--icon">
			<FolderIcon v-if="isFolder" :size="88" />
			<FileIcon v-else :size="88" />
		</span>
		<span class="widget-file__details">
			<p class="widget-file__title">
				{{ t('files', 'File cannot be accessed') }}
			</p>
			<p class="widget-file__description">
				{{ t('files', 'The file could not be found or you do not have permissions to view it. Ask the sender to share it.') }}
			</p>
		</span>
	</div>

	<!-- Live preview where the viewer can show the file, read-only, with a menu
	     to open it in the viewer. <nc-viewer-file> is a custom element, not a Vue
	     component: as a plain tag, Vue would try to resolve it and warn, as our
	     build has no `isCustomElement` for it. `:is` with a string renders the
	     element without, and `.prop` hands it the file as a DOM property -->
	<component
		:is="viewerFileTag"
		v-else-if="interactive && viewable && !failedViewer"
		:file.prop="node"
		class="widget-file widget-file--interactive"
		@errored="failedViewer = true" />

	<!-- The file is accessible -->
	<a
		v-else
		class="widget-file widget-file--link"
		:href="richObject.link"
		target="_blank"
		@click="navigate">
		<span class="widget-file__image" :class="filePreviewClass" :style="filePreviewStyle">
			<template v-if="!previewUrl">
				<FolderIcon v-if="isFolder" :size="88" fillColor="var(--color-primary-element)" />
				<FileIcon v-else :size="88" />
			</template>
		</span>
		<span class="widget-file__details">
			<p class="widget-file__title">{{ richObject.name }}</p>
			<p class="widget-file__description">{{ fileSize }}<br>{{ fileMtime }}</p>
			<p v-if="filePath" class="widget-file__link">{{ filePath }}</p>
		</span>
	</a>
</template>

<script lang="ts">
import type { Node } from '@nextcloud/files'
import type { PropType } from 'vue'

import { getCurrentUser } from '@nextcloud/auth'
import { getFilePickerBuilder } from '@nextcloud/dialogs'
import { File, Permission } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { generateRemoteUrl, generateUrl, getBaseUrl } from '@nextcloud/router'
import { canView, getViewer } from '@nextcloud/viewer'
import path from 'path'
import { defineComponent } from 'vue'
import FileIcon from 'vue-material-design-icons/File.vue'
import FolderIcon from 'vue-material-design-icons/Folder.vue'
import { generateFileUrl } from '../utils/generateUrl.ts'
import { logger } from '../utils/logger.ts'

// see lib/private/Collaboration/Reference/File/FileReferenceProvider.php
type FileResource = {
	id: number
	name: string
	size: number
	path: string
	link: string
	mimetype: string
	mtime: number // as unix timestamp
	'preview-available': boolean
	permissions?: number
	'hide-download'?: 'yes' | 'no'
	'can-download'?: 'yes' | 'no'
}

// see apps/files_sharing/lib/Reference/PublicShareReferenceProvider.php
type PublicFileResource = {
	id: string // share token, the file id is not exposed publicly
	name: string
	size: string
	path: string // share token
	link: string
	mimetype: string
	mtime: string // as unix timestamp
	'preview-available': 'yes' | 'no'
	'is-public-link': 'yes'
}

type Ressource = FileResource | PublicFileResource

export default defineComponent({
	name: 'ReferenceFileWidget',
	components: {
		FolderIcon,
		FileIcon,
	},

	props: {
		richObject: {
			type: Object as PropType<Ressource>,
			required: true,
		},

		accessible: {
			type: Boolean,
			default: true,
		},

		interactive: {
			type: Boolean,
			default: true,
		},
	},

	data() {
		return {
			// The element @nextcloud/viewer defines to show a file anywhere
			viewerFileTag: 'nc-viewer-file',
			previewUrl: null as string | null,
			failedViewer: false,
		}
	},

	computed: {
		/**
		 * The file, as the viewer takes it. The server resolved the reference
		 * for this user: the path is in their folder, a file shared with them
		 * included. Public share links are read through their public WebDAV
		 * endpoint instead, which also works without a user. None for a guest
		 * or folder.
		 */
		node(): File | null {
			if (this.isFolder) {
				return null
			}

			const resource = this.richObject
			if ('is-public-link' in resource) {
				return new File({
					id: resource.id,
					source: `${getBaseUrl()}/public.php/dav/files/${resource.path}`,
					root: `/files/${resource.path}`,
					displayname: resource.name,
					mime: resource.mimetype,
					size: Number(resource.size),
					mtime: new Date(Number(resource.mtime) * 1000),
					owner: null,
					permissions: Permission.READ,
					attributes: {
						hasPreview: this.hasPreview,
					},
				})
			}

			const uid = getCurrentUser()?.uid
			if (!uid) {
				return null
			}
			return new File({
				id: resource.id,
				source: generateRemoteUrl(`dav/files/${uid}/${resource.path}`).replace(/\/\/$/, '/'),
				root: `/files/${uid}`,
				displayname: resource.name,
				mime: resource.mimetype,
				size: resource.size,
				mtime: new Date(resource.mtime * 1000),
				// Not known here, and not needed to show it
				owner: null,
				// Readable at least, or this widget would say it is not accessible
				permissions: resource.permissions ?? Permission.READ,
				attributes: {
					hasPreview: resource['preview-available'],
					// What a share allows, which the viewer reads as DAV gives it:
					// no download offered, and the preview asked for by hand
					'hide-download': resource['hide-download'] === 'yes',
					...(resource['can-download'] === 'no'
						? { 'share-attributes': JSON.stringify([{ scope: 'permissions', key: 'download', value: false }]) }
						: {}),
				},
			})
		},

		/** Whether the viewer has something to show the file with */
		viewable(): boolean {
			return this.node !== null && canView(this.node)
		},

		fileSize() {
			return window.OC.Util.humanFileSize(this.richObject.size)
		},

		fileMtime() {
			return window.OC.Util.relativeModifiedDate(Number(this.richObject.mtime) * 1000)
		},

		filePath() {
			// Public links use the share token as path, there is no meaningful directory
			return this.isPublicLink ? '' : path.dirname(this.richObject.path)
		},

		filePreviewStyle() {
			if (this.previewUrl) {
				return {
					backgroundImage: 'url(' + this.previewUrl + ')',
				}
			}
			return {}
		},

		filePreviewClass() {
			if (this.previewUrl) {
				return 'widget-file__image--preview'
			}
			return 'widget-file__image--icon'
		},

		isFolder() {
			return this.richObject.mimetype === 'httpd/unix-directory'
		},

		isPublicLink() {
			return 'is-public-link' in this.richObject
		},

		hasPreview() {
			const previewAvailable = this.richObject['preview-available']
			return previewAvailable === true || previewAvailable === 'yes'
		},
	},

	mounted() {
		if (this.hasPreview) {
			const previewUrl = this.isPublicLink
				? generateUrl('/apps/files_sharing/publicpreview/{token}?x=250&y=250&a=1&mimeFallback=true', {
						token: this.richObject.path,
					})
				: generateUrl('/core/preview?fileId={fileId}&x=250&y=250', {
						fileId: this.richObject.id,
					})
			const img = new Image()
			img.onload = () => {
				this.previewUrl = previewUrl
			}
			img.onerror = (error) => {
				logger.error('could not load recommendation preview', { error })
			}
			img.src = previewUrl
		}
	},

	methods: {
		navigate(event) {
			if (this.isPublicLink) {
				return
			}

			if (this.isFolder) {
				event.stopPropagation()
				event.preventDefault()
				this.openFilePicker()
			} else if (this.viewable) {
				event.stopPropagation()
				event.preventDefault()
				getViewer().open([this.node!], this.node!)
			}
		},

		openFilePicker() {
			const picker = getFilePickerBuilder(t('settings', 'Your files'))
				.allowDirectories(true)
				.setMultiSelect(false)
				.addButton({
					id: 'open',
					label: this.t('settings', 'Open in files'),
					callback([node]: Node[]) {
						if (node) {
							window.open(generateFileUrl(node.fileid!))
						}
					},
					variant: 'primary',
				})
				.disableNavigation()
				.startAt(this.richObject.path)
				.build()
			picker.pick()
		},
	},
})
</script>

<style lang="scss" scoped>
.widget-file {
	display: flex;
	flex-grow: 1;
	color: var(--color-main-text) !important;
	text-decoration: none !important;
	padding: 0 !important;

	&__image {
		width: 30%;
		min-width: 160px;
		max-width: 320px;
		background-position: center;
		background-size: cover;
		background-repeat: no-repeat;

		&--icon {
			min-width: 88px;
			max-width: 88px;
			padding: 12px;
			padding-inline-end: 0;
			display: flex;
			align-items: center;
			justify-content: center;
		}
	}

	&__title {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
		font-weight: bold;
	}

	&__details {
		padding: 12px;
		flex-grow: 1;
		display: flex;
		flex-direction: column;

		p {
			margin: 0;
			padding: 0;
		}
	}

	&__description {
		overflow: hidden;
		text-overflow: ellipsis;
		display: -webkit-box;
		-webkit-line-clamp: 3;
		line-clamp: 3;
		-webkit-box-orient: vertical;
	}

	// No preview, standard link to ressource
	&--link {
		color: var(--color-text-maxcontrast);
	}

	&--interactive {
		position: relative;
		height: 400px;
		max-height: 50vh;
		margin: 0;
	}
}
</style>
