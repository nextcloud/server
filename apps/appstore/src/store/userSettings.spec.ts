/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type * as VueRouter from 'vue-router'
import type { Router } from 'vue-router'

import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'

let router: Router
vi.mock('vue-router', async (importOriginal) => ({
	...await importOriginal<typeof VueRouter>(),
	useRouter: () => router,
	useRoute: () => router.currentRoute.value,
}))

const { useUserSettingsStore } = await import('./userSettings.ts')

const component = { template: '<div />' }

/**
 * Create a fresh store, as on a new page load
 */
function createStore() {
	setActivePinia(createPinia())
	return useUserSettingsStore()
}

describe('userSettings store', () => {
	beforeEach(async () => {
		window.localStorage.clear()
		router = createRouter({
			history: createMemoryHistory(),
			routes: [
				{ path: '/manage/:category', name: 'apps-manage', component },
				{ path: '/category/:category', name: 'apps-category', component },
			],
		})
		await router.push('/category/featured')
	})

	it('shows the grid when browsing and the list for installed apps by default', async () => {
		const store = createStore()
		expect(store.isGridView).toBe(true)

		await router.push('/manage/enabled')
		expect(store.isGridView).toBe(false)
	})

	it('remembers the view separately for browsing and installed apps', async () => {
		const store = createStore()
		store.isGridView = false

		await router.push('/manage/enabled')
		expect(store.isGridView).toBe(false)
		store.isGridView = true

		await router.push('/category/office')
		expect(store.isGridView).toBe(false)
	})

	it('keeps the view and grid size after a reload', async () => {
		const store = createStore()
		store.isGridView = false
		store.defaultGridSize = 'l'
		await router.push('/manage/disabled')
		store.isGridView = true
		await new Promise((resolve) => setTimeout(resolve))

		const reloaded = createStore()
		expect(reloaded.isGridView).toBe(true)
		expect(reloaded.defaultGridSize).toBe('l')
		await router.push('/category/games')
		expect(reloaded.isGridView).toBe(false)
	})
})
