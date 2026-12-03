/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IDeployDaemon, IExAppStatus } from '../apps.d.ts'

import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, test, vi } from 'vitest'

const axios = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', async (importActual) => ({
	...(await importActual<object>()),
	default: axios,
}))

const showError = vi.hoisted(() => vi.fn())
vi.mock('@nextcloud/dialogs', () => ({ showError }))

const spawnDialog = vi.hoisted(() => vi.fn())
vi.mock('@nextcloud/vue', () => ({ spawnDialog }))
vi.mock('../components/DaemonSelectionDialog/DaemonSelectionDialog.vue', () => ({ default: {} }))

const confirmPassword = vi.hoisted(() => vi.fn())
vi.mock('@nextcloud/password-confirmation', () => ({ confirmPassword }))

const { useExAppsStore } = await import('./exApps.ts')

const harpDaemon = daemon('harp', 'docker-install')
const secondDaemon = daemon('second', 'docker-install')
const manualDaemon = daemon('manual', 'manual-install')

const deployedStatus: IExAppStatus = { type: '', action: '', deploy: 100, init: 100 }

let daemons: IDeployDaemon[]

beforeEach(() => {
	vi.resetAllMocks()
	setActivePinia(createPinia())

	daemons = [harpDaemon]
	axios.get.mockImplementation(async (url: string) => {
		if (url.endsWith('/apps/app_api/daemons')) {
			return { data: { daemons, default_daemon_config: 'harp' } }
		}
		if (url.endsWith('/apps/app_api/apps/list')) {
			return { data: { apps: [exApp()] } }
		}
		if (url.includes('/apps/app_api/apps/status/')) {
			return { data: deployedStatus }
		}
		return { data: {} }
	})
	axios.post.mockResolvedValue({ data: {} })
})

describe('installing an ExApp', () => {
	test('uses the only Docker daemon without asking', async () => {
		daemons = [manualDaemon, harpDaemon]
		const store = useExAppsStore()
		await store.initialize()

		await store.enableApp('test_app')

		expect(spawnDialog).not.toHaveBeenCalled()
		expect(axios.post).toHaveBeenCalledWith('/index.php/apps/app_api/apps/enable/test_app/harp', { deployOptions: undefined })
		expect(store.getById('test_app')!.daemon).toEqual(harpDaemon)
	})

	test('asks for the daemon when several can be used', async () => {
		daemons = [harpDaemon, secondDaemon]
		spawnDialog.mockResolvedValue(secondDaemon)
		const store = useExAppsStore()
		await store.initialize()

		await store.enableApp('test_app')

		expect(spawnDialog).toHaveBeenCalledOnce()
		expect(axios.post).toHaveBeenCalledWith('/index.php/apps/app_api/apps/enable/test_app/second', { deployOptions: undefined })
		expect(store.getById('test_app')!.daemon).toEqual(secondDaemon)
	})
})

describe('uninstalling an ExApp', () => {
	test('keeps the update counter when the app has no update', async () => {
		const store = useExAppsStore()
		await store.initialize()
		store.updateCount = 1

		await store.uninstallApp('test_app')

		expect(store.updateCount).toBe(1)
		expect(store.getById('test_app')!.installed).toBe(false)
	})

	test('decrements the update counter when the app has an update', async () => {
		const store = useExAppsStore()
		await store.initialize()
		store.updateCount = 1
		store.getById('test_app')!.update = '2.0.0'

		await store.uninstallApp('test_app')

		expect(store.updateCount).toBe(0)
		expect(store.getById('test_app')!.update).toBeUndefined()
	})
})

/**
 * Create a deploy daemon
 *
 * @param name - The daemon name
 * @param acceptsDeployId - The deploy type of the daemon
 */
function daemon(name: string, acceptsDeployId: string): IDeployDaemon {
	return {
		id: 1,
		name,
		display_name: name,
		accepts_deploy_id: acceptsDeployId,
		protocol: 'http',
		host: 'localhost',
		exAppsCount: 0,
		deploy_config: {
			computeDevice: { id: 'cpu', label: 'CPU' },
			net: 'host',
			nextcloud_url: 'http://nextcloud.local',
		},
	}
}

/**
 * Create the App Store data of an ExApp that is not installed yet
 */
function exApp() {
	return {
		id: 'test_app',
		name: 'Test app',
		app_api: true,
		active: false,
		installed: false,
		needsDownload: true,
		removable: false,
		isCompatible: true,
		daemon: null,
		status: {},
		releases: [],
	}
}
