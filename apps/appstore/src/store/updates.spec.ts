/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IAppstoreApp } from '../apps.d.ts'

import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import * as api from '../service/api.ts'
import { useAppsStore } from './apps.ts'
import { pinia } from './pinia.ts'
import { useUpdatesStore } from './updates.ts'

const axios = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', async (importActual) => ({
	...(await importActual<object>()),
	default: axios,
}))

vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn(),
}))

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => text,
}))

vi.mock('@nextcloud/router', () => ({
	generateUrl: (url: string) => url,
}))

vi.mock('@nextcloud/vue', () => ({
	spawnDialog: vi.fn(),
}))

vi.mock('@nextcloud/password-confirmation', () => ({
	confirmPassword: vi.fn(),
}))

vi.mock('../components/DaemonSelectionDialog/DaemonSelectionDialog.vue', () => ({ default: {} }))

vi.mock('../service/api.ts', () => ({
	getApps: vi.fn(),
	getCategories: vi.fn(),
	updateApps: vi.fn(),
}))

vi.mock('../service/rebuild-navigation.ts', () => ({
	rebuildNavigation: vi.fn(async () => {}),
}))

const testApp = {
	id: 'test_app',
	name: 'Test app',
	app_api: false,
	active: true,
	installed: true,
	removable: true,
	isCompatible: true,
	needsDownload: false,
	internal: false,
	shipped: false,
	update: '2.0.0',
	releases: [],
} as unknown as IAppstoreApp

describe('updateApp', () => {
	beforeEach(async () => {
		vi.resetAllMocks()
		setActivePinia(createPinia())

		vi.mocked(loadState).mockImplementation(<T>(app: string, key: string, fallback?: T): T => {
			if (key === 'appstoreUpdateCount') {
				return 1 as T
			}
			return fallback as T
		})
		vi.mocked(api.getApps).mockResolvedValue([testApp])
		vi.mocked(api.getCategories).mockResolvedValue([])
		vi.mocked(api.updateApps).mockResolvedValue([Promise.resolve()])

		testApp.update = '2.0.0'
		const appsStore = useAppsStore(pinia)
		await vi.waitFor(() => expect(appsStore.isLoadingApps).toBe(false))
	})

	test('waits for the update to finish before resolving', async () => {
		let resolveUpdate: () => void = () => {}
		const updateFinished = new Promise<void>((resolve) => {
			resolveUpdate = resolve
		})
		vi.mocked(api.updateApps).mockResolvedValue([updateFinished])

		const store = useUpdatesStore()
		const promise = store.updateApp('test_app')

		await Promise.resolve()
		expect(testApp.update).toBe('2.0.0')

		resolveUpdate()
		await promise

		expect(api.updateApps).toHaveBeenCalledWith(['test_app'])
		expect(testApp.update).toBeUndefined()
		expect(store.updateCount).toBe(0)
	})

	test('rejects when the app is not found', async () => {
		const store = useUpdatesStore()

		await expect(store.updateApp('missing_app')).rejects.toThrow('One or more apps not found')
		expect(api.updateApps).not.toHaveBeenCalled()
	})

	test('keeps the update when the update request fails', async () => {
		let rejectUpdate: (error: Error) => void = () => {}
		const updateFailed = new Promise<void>((_resolve, reject) => {
			rejectUpdate = reject
		})
		vi.mocked(api.updateApps).mockResolvedValue([updateFailed])

		const store = useUpdatesStore()
		const promise = store.updateApp('test_app')

		await Promise.resolve()
		rejectUpdate(new Error('update failed'))
		await promise

		expect(testApp.update).toBe('2.0.0')
		expect(store.updateCount).toBe(1)
		expect(showError).toHaveBeenCalled()
	})
})
