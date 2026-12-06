/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFileAction, IFolder, INode, IView } from '@nextcloud/files'
import type { IUpload } from '@nextcloud/files/upload'

// Global definitions
export type Service = string
export type FileSource = string
export type ViewId = string

// Files store
export type FilesStore = {
	[source: FileSource]: INode
}

export type RootsStore = {
	[service: Service]: IFolder
}

export type FilesState = {
	files: FilesStore
	roots: RootsStore
}

export interface RootOptions {
	root: IFolder
	service: Service
}

// Paths store
export type PathConfig = {
	[path: string]: FileSource
}

export type ServicesState = {
	[service: Service]: PathConfig
}

export type PathsStore = {
	paths: ServicesState
}

export interface PathOptions {
	service: Service
	path: string
	source: FileSource
}

// User config store
export interface UserConfig {
	[key: string]: boolean | string | undefined

	crop_image_previews: boolean
	default_view: 'files' | 'personal'
	folder_tree: boolean
	grid_view: boolean
	operation_auto_open: boolean
	operation_auto_open_default: boolean
	show_dialog_deletion_default: boolean
	trash_available: boolean
	operations_beta: boolean
	operations_beta_default: boolean
	select_on_click: boolean
	select_on_click_default: boolean
	sort_favorites_first: boolean
	sort_folders_first: boolean

	show_files_extensions: boolean
	show_hidden: boolean
	show_mime_column: boolean
	show_dialog_deletion: boolean
	show_dialog_file_extension: boolean
}

export interface UserConfigStore {
	userConfig: UserConfig
}

export interface SelectionStore {
	selected: FileSource[]
	lastSelection: FileSource[]
	anchor: FileSource | null
}

// Actions menu store
export type GlobalActions = 'global'
export interface ActionsMenuStore {
	opened: GlobalActions | string | null
}

// View config store
export interface ViewConfig {
	[key: string]: string | boolean
}
export interface ViewConfigs {
	[viewId: ViewId]: ViewConfig
}
export interface ViewConfigStore {
	viewConfig: ViewConfigs
}

// Renaming store
export interface RenamingStore {
	renamingNode?: INode
	newName: string
}

// Uploader store
export interface UploaderStore {
	queue: IUpload[]
}

// Drag and drop store
export interface DragAndDropStore {
	dragging: FileSource[]
}

// Active node store
export interface ActiveStore {
	activeAction: IFileAction | null
	activeFolder: IFolder | null
	activeNode: INode | null
	activeView: IView | null
}

/**
 * Search scope for the in-files-search
 */
export type SearchScope = 'filter' | 'globally'

export interface TemplateFile {
	app: string
	label: string
	extension: string
	iconClass?: string
	iconSvgInline?: string
	mimetypes: string[]
	ratio?: number
	templates?: Record<string, unknown>[]
}

export type Capabilities = {
	files: {
		bigfilechunking: boolean
		blacklisted_files: string[]
		forbidden_filename_basenames: string[]
		forbidden_filename_characters: string[]
		forbidden_filename_extensions: string[]
		forbidden_filenames: string[]
		undelete: boolean
		version_deletion: boolean
		version_labeling: boolean
		versioning: boolean
	}
}
