/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getNavigation } from '@nextcloud/files'
import { createApp, defineAsyncComponent } from 'vue'
import { createMemoryHistory } from 'vue-router'
import { createFilesRouter } from '../router/router.ts'
import { mountSidebar, unmountSidebar } from '../sidebar/mount.ts'
import { pinia } from '../store/index.ts'
import { useSidebarStore } from '../store/sidebar.ts'
import { logger } from '../utils/logger.ts'
import RouterService from './RouterService.ts'

let activeRouterService: RouterService | undefined

/** Handle returned by `renderFilesView()` to tear down the embedded instance. */
export interface RenderedFilesView {
	/** Unmount the file list and free the DOM node it was rendered into. */
	destroy: () => void
}

export interface RenderFilesViewOptions {
	/** The directory to open initially, defaults to `rootDir` */
	dir?: string
	/** The directory the breadcrumbs start with, e.g. a folder the view is scoped to */
	rootDir?: string
	/** Element to render the Files sidebar into, it should take part in the layout of `NcContent` */
	sidebarEl?: HTMLElement
}

/**
 * Render only the Files file list (breadcrumbs, toolbar, file list) into a
 * foreign DOM element, activating the given Files navigation view.
 *
 * This never renders `NcContent` or `NcAppContent` - those belong to the
 * Files app's own page chrome (see `FilesApp.vue`) and are skipped here so
 * the file list can be embedded as a widget inside another app's page.
 *
 * The host page must dispatch `OCP\Files\Events\LoadFilesApp` server-side
 * beforehand so the Files app's scripts and initial state are loaded, and
 * the target view must already be registered via `getNavigation().register()`.
 *
 * Exposed as `OCP.Files.renderFilesApp()`.
 * Only one embedded Files view can be active at a time.
 *
 * @param el the element to mount the file list into
 * @param viewId the id of the Files navigation view to display
 * @param options additional rendering options
 */
export function renderFilesView(el: HTMLElement, viewId: string, options: RenderFilesViewOptions = {}): RenderedFilesView {
	if (activeRouterService) {
		throw new Error('Only one embedded Files view can be active at a time')
	}

	const router = createFilesRouter(createMemoryHistory())
	router.beforeEach((to) => {
		const root = options.rootDir
		const dir = to.query.dir ?? '/'
		if (root && (typeof dir !== 'string' || dir.split('/').includes('..') || (dir !== root && !dir.startsWith(root === '/' ? root : `${root}/`)))) {
			return { name: 'filelist', params: { view: viewId, fileid: '' }, query: { dir: root }, replace: true }
		}
		if (to.name === 'filelist' && to.params.view !== viewId) {
			return { name: 'filelist', params: { ...to.params, view: viewId }, query: to.query, hash: to.hash, replace: true }
		}
	})
	const previousRouterService = window.OCP.Files.Router
	const routerService = new RouterService(router)
	let navigationReady: Promise<unknown>
	// Lazy-loaded like in the router, so its CSS is applied after the shared component styles
	const FilesList = defineAsyncComponent(async () => {
		await navigationReady
		return (await import('../views/FilesList.vue')).default
	})
	const app = createApp(FilesList, { embedded: true, rootDir: options.rootDir })
	app.use(pinia)
	app.use(router)
	window.OCP.Files.Router = routerService
	activeRouterService = routerService
	let mounted = false
	let renderedSidebar = false
	try {
		getNavigation().setActive(viewId)
		const dir = options.dir ?? options.rootDir
		const query = dir ? { dir } : {}
		navigationReady = router.push({ name: 'filelist', params: { view: viewId }, query }).catch((error) => {
			logger.error('Could not navigate to the embedded Files view', { error })
			throw error
		})
		app.mount(el)
		mounted = true
		renderedSidebar = options.sidebarEl !== undefined && mountSidebar(options.sidebarEl)
	} catch (error) {
		if (mounted) {
			app.unmount()
		}
		window.OCP.Files.Router = previousRouterService
		activeRouterService = undefined
		throw error
	}

	return {
		destroy: () => {
			if (activeRouterService !== routerService) {
				return
			}

			if (renderedSidebar) {
				useSidebarStore(pinia).close()
				unmountSidebar()
			}
			app.unmount()
			if (window.OCP.Files.Router === routerService) {
				window.OCP.Files.Router = previousRouterService
			}
			activeRouterService = undefined
		},
	}
}
