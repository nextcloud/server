import { beforeEach, describe, expect, test, vi } from 'vitest'

const mocks = vi.hoisted(() => ({
	apiUpdateApps: vi.fn(),
	getAppById: vi.fn(),
}))

vi.mock('./apps.ts', () => ({
	useAppsStore: () => ({
		getAppById: mocks.getAppById,
	}),
}))

vi.mock('./exApps.ts', () => ({
	useExAppsStore: () => ({
		updateCount: 0,
		updateApp: vi.fn(),
	}),
}))

vi.mock('../service/api.ts', () => ({
	updateApps: mocks.apiUpdateApps,
}))

vi.mock('../service/rebuild-navigation.ts', () => ({
	rebuildNavigation: vi.fn(),
}))

vi.mock('../utils/logger.ts', () => ({
	default: { error: vi.fn() },
}))

vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: vi.fn(() => 0),
}))

vi.mock('@nextcloud/l10n', () => ({
	t: vi.fn((_app, message) => message),
}))

import type { IAppstoreApp } from '../apps.d.ts'

import { createPinia, setActivePinia } from 'pinia'
import { useUpdatesStore } from './updates.ts'

describe('updateApp', () => {
	beforeEach(() => {
		vi.resetAllMocks()
		setActivePinia(createPinia())
	})

	test('waits for the update operation to finish', async () => {
		const app = {
			id: 'test_app',
			name: 'Test app',
			app_api: false,
			update: '2.0.0',
		} as IAppstoreApp

		mocks.getAppById.mockReturnValue(app)

		let finishUpdate!: (value: Promise<void>[]) => void

		mocks.apiUpdateApps.mockReturnValue(new Promise<Promise<void>[]>((resolve) => {
			finishUpdate = resolve
		}))

		const store = useUpdatesStore()

		let finished = false
		const updatePromise = store.updateApp('test_app').then(() => {
			finished = true
		})

		expect(mocks.apiUpdateApps).toHaveBeenCalledOnce()

		// Allow the wrapper's promise callbacks to run.
		await Promise.resolve()
		await Promise.resolve()

		// updateApp must not finish while the API is still pending.
		expect(finished).toBe(false)

		finishUpdate([])

		await updatePromise

		expect(finished).toBe(true)
	})
})
