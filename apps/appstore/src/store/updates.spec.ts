/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Pinia } from 'pinia'
import type { IAppstoreApp, IAppstoreCategory } from '../apps.d.ts'

import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, test, vi } from 'vitest'

const state = vi.hoisted(() => ({
	pinia: undefined as Pinia | undefined,
	updateCount: 0,
}))

const api = vi.hoisted(() => ({
	getApps: vi.fn<() => Promise<IAppstoreApp[]>>(),
	getCategories: vi.fn<() => Promise<IAppstoreCategory[]>>(),
	updateApps: vi.fn<(appIds: string[]) => Promise<Promise<void>[]>>(),
}))
vi.mock('../service/api.ts', () => api)

const rebuildNavigation = vi.hoisted(() => vi.fn<() => Promise<void>>())
vi.mock('../service/rebuild-navigation.ts', () => ({ rebuildNavigation }))

const showError = vi.hoisted(() => vi.fn())
vi.mock('@nextcloud/dialogs', () => ({ showError }))

const loadState = vi.hoisted(() => vi.fn((_app: string, key: string, fallback?: unknown) => {
	if (key === 'appstoreUpdateCount') {
		return state.updateCount
	}
	if (key === 'appstoreBundles') {
		return []
	}
	return fallback
}))
vi.mock('@nextcloud/initial-state', () => ({ loadState }))

vi.mock('@nextcloud/vue', () => ({ spawnDialog: vi.fn() }))
vi.mock('../components/DaemonSelectionDialog/DaemonSelectionDialog.vue', () => ({ default: {} }))
vi.mock('./pinia.ts', () => ({
	get pinia() {
		return state.pinia
	},
}))

const { useAppsStore } = await import('./apps.ts')
const { useUpdatesStore } = await import('./updates.ts')

beforeEach(() => {
	vi.resetAllMocks()
	state.pinia = createPinia()
	state.updateCount = 0
	setActivePinia(state.pinia)

	loadState.mockImplementation((_app: string, key: string, fallback?: unknown) => {
		if (key === 'appstoreUpdateCount') {
			return state.updateCount
		}
		if (key === 'appstoreBundles') {
			return []
		}
		return fallback
	})
	api.getApps.mockResolvedValue([])
	api.getCategories.mockResolvedValue([])
	api.updateApps.mockResolvedValue([])
	rebuildNavigation.mockResolvedValue()
})

describe('updateApp', () => {
	test('awaits the app update before resolving', async () => {
		state.updateCount = 1
		api.getApps.mockResolvedValue([createApp('calendar', '2.0.0')])

		let resolveUpdate = () => {}
		api.updateApps.mockResolvedValue([
			new Promise<void>((resolve) => {
				resolveUpdate = resolve
			}),
		])

		const appsStore = useAppsStore()
		await vi.waitFor(() => expect(appsStore.getAppById('calendar')).not.toBeNull())

		const updatesStore = useUpdatesStore()
		let settled = false
		const updatePromise = updatesStore.updateApp('calendar').then(() => {
			settled = true
		})

		await vi.waitFor(() => expect(api.updateApps).toHaveBeenCalledWith(['calendar']))
		expect(settled).toBe(false)
		expect(appsStore.getAppById('calendar')?.update).toBe('2.0.0')
		expect(updatesStore.updateCount).toBe(1)

		resolveUpdate()
		await updatePromise

		expect(settled).toBe(true)
		expect(appsStore.getAppById('calendar')?.update).toBeUndefined()
		expect(updatesStore.updateCount).toBe(0)
		expect(rebuildNavigation).toHaveBeenCalledOnce()
	})

	test('rejects when the app is not found', async () => {
		const appsStore = useAppsStore()
		await vi.waitFor(() => expect(appsStore.isLoadingApps).toBe(false))

		const updatesStore = useUpdatesStore()

		await expect(updatesStore.updateApp('missing_app')).rejects.toThrow('One or more apps not found')
		expect(api.updateApps).not.toHaveBeenCalled()
	})
})

/**
 * Create the App Store data of an installed app
 *
 * @param id - The app ID
 * @param update - The available update version
 */
function createApp(id: string, update?: string): IAppstoreApp {
	return {
		id,
		name: id,
		summary: '',
		description: '',
		license: 'AGPL',
		author: [],
		level: 200,
		version: '1.0.0',
		category: 'tools',
		dependencies: {},
		app_api: false,
		internal: false,
		shipped: false,
		active: true,
		removable: true,
		installed: true,
		isCompatible: true,
		needsDownload: false,
		update,
	}
}
