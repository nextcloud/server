/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { cleanup, render } from '@testing-library/vue'
import { beforeEach, describe, expect, it } from 'vitest'
import UpdaterAdmin from './UpdaterAdmin.vue'

const defaultUpdateInfo = Object.freeze({
	appsToUpgrade: [],
	incompatibleAppsList: [],
	isAppsOnlyUpgrade: false,
	oldTheme: null,
	productName: 'Nextcloud',
	version: '33.0.0',
})

describe('Updater admin page', () => {
	beforeEach(cleanup)
	beforeEach(() => {
		removeInitialState()
	})

	it('Shows the apps to update list when there are no incompatible apps', async () => {
		mockInitialState('core', 'updateInfo', {
			...defaultUpdateInfo,
			appsToUpgrade: [
				{ id: 'files', name: 'Files', version: '2.0.0', oldVersion: '1.0.0' },
			],
		})
		const component = render(UpdaterAdmin)

		await expect(component.findByText('These apps will be updated:')).resolves.not.toThrow()
		await expect(component.findByText(/Files \(files\) from 1\.0\.0 to 2\.0\.0/)).resolves.not.toThrow()
		expect(component.queryByText('These incompatible apps will be disabled:')).toBeNull()
	})

	it('Hides the apps to update list when there is nothing to update', async () => {
		mockInitialState('core', 'updateInfo', defaultUpdateInfo)
		const component = render(UpdaterAdmin)

		expect(component.queryByText('These apps will be updated:')).toBeNull()
		expect(component.queryByText('These incompatible apps will be disabled:')).toBeNull()
	})

	it('Shows both lists when there are incompatible apps and apps to update', async () => {
		mockInitialState('core', 'updateInfo', {
			...defaultUpdateInfo,
			appsToUpgrade: [
				{ id: 'files', name: 'Files', version: '2.0.0', oldVersion: '1.0.0' },
			],
			incompatibleAppsList: [
				{ id: 'oldapp', name: 'Old App' },
			],
		})
		const component = render(UpdaterAdmin)

		await expect(component.findByText('These apps will be updated:')).resolves.not.toThrow()
		await expect(component.findByText('These incompatible apps will be disabled:')).resolves.not.toThrow()
	})
})
