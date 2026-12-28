/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ISidebar } from '@nextcloud/files'
import type { Pinia } from 'pinia'
import type { renderFilesView } from './services/renderFilesView.ts'
import type Router from './services/RouterService.ts'
import type { SidebarSharedState } from './sidebar/sharedState.ts'

declare global {
	interface Window {
		/** private pinia instance to share it between entry points (needed with Webpack) */
		_nc_files_pinia: Pinia

		OCP: {
			Files: {
				/** The files router service to allow apps to interact with the files router instance */
				Router: Router
				renderFilesApp?: typeof renderFilesView
			}
		}

		OCA: Record<string, unknown> & {
			Files?: {
				/** private implementation of the sidebar to be proxied by `@nextcloud/files` */
				_sidebar?: () => Omit<ISidebar, 'available' | 'mount' | 'registerTab' | 'registerAction'>

				/** private implementation of rendering the sidebar, proxied by `@nextcloud/files` */
				_mountSidebar?: (target: HTMLElement) => void

				Sidebar?: {
					/** private sidebar state shared between the entry points (needed with Webpack) */
					_sharedState?: SidebarSharedState
				}
			}
		}
	}
}
