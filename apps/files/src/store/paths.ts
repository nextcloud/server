/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFolder, INode } from '@nextcloud/files'
import type { FileSource, PathOptions, PathsStore, ServicesState } from '../types.ts'

import { subscribe } from '@nextcloud/event-bus'
import { FileType } from '@nextcloud/files'
import { dirname, join } from '@nextcloud/paths'
import { defineStore } from 'pinia'
import { logger } from '../utils/logger.ts'
import { useFilesStore } from './files.ts'

type CachedFolder = IFolder & { _children?: string[] }

/**
 *
 * @param args Arguments forwarded to Pinia stores
 */
export function usePathsStore(...args) {
	const files = useFilesStore(...args)

	const store = defineStore('paths', {
		state: () => ({
			paths: {} as ServicesState,
		} as PathsStore),

		getters: {
			getPath: (state) => {
				return (service: string, path: string): FileSource | undefined => {
					if (!state.paths[service]) {
						return undefined
					}
					return state.paths[service][path]
				}
			},
		},

		actions: {
			addPath(payload: PathOptions) {
				// If it doesn't exists, init the service state
				if (!this.paths[payload.service]) {
					this.paths[payload.service] = {}
				}

				// Now we can set the provided path
				this.paths[payload.service][payload.path] = payload.source
			},

			onCreatedNode(node: INode) {
				if (!node.fileid) {
					logger.error('Node has no fileid', { node })
					return
				}
				this.addNodeToParentChildren(node)
			},

			onDeletedNode(node: INode) {
				this.removeNodeFromCache(node.source, node.type === FileType.Folder)
			},

			onMovedNode({ node, oldSource }: { node: INode, oldSource: string }) {
				this.removeNodeFromCache(oldSource, node.type === FileType.Folder)
				this.addNodeToParentChildren(node)
			},

			removeNodeFromCache(source: string, isFolder: boolean) {
				const prefix = source.replace(/\/$/, '') + '/'
				const matches = (candidate: string) => candidate === source || (isFolder && candidate.startsWith(prefix))
				for (const paths of Object.values(this.paths)) {
					for (const [path, knownSource] of Object.entries(paths)) {
						if (matches(knownSource)) {
							delete paths[path]
						}
					}
				}
				const folders = [...Object.values(files.roots), files.getNode(dirname(source))] as (CachedFolder | undefined)[]
				for (const folder of folders) {
					if (folder?._children?.some(matches)) {
						folder._children = folder._children.filter((child) => !matches(child))
					}
				}
			},

			addNodeToParentChildren(node: INode) {
				const parentSource = dirname(node.source)
				// Search and other virtual roots have no file ID, even when their source matches the DAV root.
				const roots = Object.entries(files.roots).filter(([, root]) => root.source === parentSource && root.fileid)
				const parents = roots.map(([, root]) => root as CachedFolder)
				const existingParent = files.getNode(parentSource) as CachedFolder | undefined
				if (existingParent?._children) {
					parents.push(existingParent)
				}
				for (const parent of parents) {
					parent._children = [...new Set(parent._children ?? []).add(node.source)]
				}

				if (node.type === FileType.Folder) {
					for (const [service] of roots) {
						this.addPath({ service, path: join('/', node.basename), source: node.source })
					}
					for (const [service, paths] of Object.entries(this.paths)) {
						for (const [path, source] of Object.entries(paths)) {
							if (source === parentSource) {
								this.addPath({ service, path: join(path, node.basename), source: node.source })
							}
						}
					}
				}
			},
		},
	})

	const pathsStore = store(...args)
	// Make sure we only register the listeners once
	if (!pathsStore._initialized) {
		subscribe('files:node:created', pathsStore.onCreatedNode)
		subscribe('files:node:deleted', pathsStore.onDeletedNode)
		subscribe('files:node:moved', pathsStore.onMovedNode)

		pathsStore._initialized = true
	}

	return pathsStore
}
