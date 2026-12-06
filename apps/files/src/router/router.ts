/*
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode } from '@nextcloud/files'

import { subscribe } from '@nextcloud/event-bus'
import { generateUrl } from '@nextcloud/router'
import { createRouter, createWebHistory, isNavigationFailure, NavigationFailureType, stringifyQuery } from 'vue-router'
import { useFilesStore } from '../store/files.ts'
import { pinia } from '../store/index.ts'
import { usePathsStore } from '../store/paths.ts'
import { defaultView } from '../utils/filesViews.ts'
import { logger } from '../utils/logger.ts'

const FilesListComponent = () => import('../views/FilesList.vue')

/**
 * Stringify the query the way Nextcloud URLs have always looked: spaces as
 * "%20" rather than "+". A literal "+" is already encoded as "%2B" by then, so
 * this cannot corrupt a file name.
 *
 * @param query - The query to stringify
 */
function stringifyNextcloudQuery(query: Parameters<typeof stringifyQuery>[0]): string {
	return stringifyQuery(query).replace(/\+/g, '%20')
}

export const router = createRouter({
	// if index.php is in the url AND we got this far, then it's working:
	// let's keep using index.php in the url
	history: createWebHistory(generateUrl('/apps/files')),
	linkActiveClass: 'active',
	stringifyQuery: stringifyNextcloudQuery,
	routes: [
		{
			path: '/',
			// Pretending we're using the default view
			redirect: { name: 'filelist', params: { view: defaultView() } },
		},
		{
			path: '/:view/:fileid(\\d+)?',
			name: 'filelist',
			props: true,
			component: FilesListComponent,
		},
	],
})

// Handle aborted navigation (NavigationGuards) gracefully
router.onError((error) => {
	if (isNavigationFailure(error, NavigationFailureType.aborted)) {
		logger.debug('Navigation was aborted', { error })
	} else {
		throw error
	}
})

subscribe('files:node:deleted', (node: INode) => {
	const { Router } = window.OCP.Files
	if (Router.params.fileid === String(node.fileid)) {
		const params = { ...Router.params }
		const { getPath } = usePathsStore(pinia)
		const { getNode } = useFilesStore(pinia)
		const source = getPath(Router.params.view, node.dirname)
		const parentFolder = getNode(source!)
		if (source && parentFolder) {
			params.fileid = String(parentFolder.fileid)
		} else {
			delete params.fileid
		}

		const query = { ...Router.query }
		delete query.opendetails
		delete query.openfile

		Router.goToRoute(null, params, query, true)
	}
})
