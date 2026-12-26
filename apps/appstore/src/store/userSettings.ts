/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { LocationQuery } from 'vue-router'
import type { AppSortOrder } from '../utils/sortApps.ts'

import { getBuilder } from '@nextcloud/browser-storage'
import { defineStore } from 'pinia'
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { APP_SORT_ORDERS } from '../utils/sortApps.ts'

const storage = getBuilder('appstore')
	.clearOnLogout()
	.persist()
	.build()

export const useUserSettingsStore = defineStore('userSettings', () => {
	const router = useRouter()

	const defaultGridSize = ref(storage.getItem('gridSize') ?? '')

	/**
	 * Grid view is remembered separately for installed apps and for browsing the app store.
	 * Browsing shows the grid by default, installed apps show the list.
	 */
	const gridViews = ref({
		installed: storage.getItem('gridView:installed') === 'true',
		browse: storage.getItem('gridView:browse') !== 'false',
	})
	const gridViewGroup = computed(() => router.currentRoute.value.name === 'apps-manage' ? 'installed' : 'browse')
	const isGridView = computed({
		get: () => gridViews.value[gridViewGroup.value],
		set: (enabled: boolean) => {
			gridViews.value[gridViewGroup.value] = enabled
		},
	})

	watch(gridViews, ({ installed, browse }) => {
		storage.setItem('gridView:installed', String(installed))
		storage.setItem('gridView:browse', String(browse))
	}, { deep: true })
	watch(defaultGridSize, (size) => storage.setItem('gridSize', size))

	const showIncompatible = ref(true)
	const sortOrder = ref<AppSortOrder>('relevance')

	const gridSizePx = computed(() => {
		if (defaultGridSize.value === 'm') {
			return '468px'
		} else if (defaultGridSize.value === 'l') {
			return '512px'
		}
		return '320px'
	})

	/**
	 * Get the query parameters for the current settings
	 */
	function getQuery() {
		const route = useRoute() ?? {}
		return {
			...route.query,
			compatible: showIncompatible.value ? undefined : null,
			sort: sortOrder.value === 'relevance' ? undefined : sortOrder.value,
		}
	}

	router.afterEach((to) => {
		updateFromQuery(to.query)
	})

	return {
		defaultGridSize,
		gridSizePx,

		isGridView,
		showIncompatible,
		sortOrder,

		getQuery,
	}

	/**
	 * Initializes the store with the current query parameters
	 *
	 * @param query The query parameters to initialize the store with
	 */
	function updateFromQuery(query: LocationQuery) {
		showIncompatible.value = !('compatible' in query)
		const sort = [query.sort].flat()[0] as AppSortOrder
		sortOrder.value = APP_SORT_ORDERS.includes(sort) ? sort : 'relevance'
	}
})
