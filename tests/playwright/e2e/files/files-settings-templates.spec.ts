/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '../../support/fixtures/files-page.ts'

test.describe('files: Template folder settings', () => {
	// New users may get a template folder from the skeleton, so start without one
	test.beforeEach(async ({ page, user }) => {
		const response = await page.request.put('/ocs/v2.php/apps/files/api/v1/templates/path', {
			headers: {
				Accept: 'application/json',
				'OCS-APIRequest': 'true',
				Authorization: 'Basic ' + Buffer.from(`${user.userId}:${user.password}`).toString('base64'),
			},
			data: { templatePath: '' },
		})
		expect(response.ok()).toBe(true)
	})

	test('creates the template folder and opens it', async ({ page, filesListPage, filesNavigation }) => {
		await filesListPage.open()
		const dialog = await filesNavigation.openSettings()
		const folderButton = dialog.getByRole('button', { name: 'Personal template folder' })
		await expect(folderButton).toHaveAccessibleDescription('No folder selected')

		await dialog.getByRole('button', { name: /Create templates folder/ }).click()
		await expect(folderButton).toHaveAccessibleDescription('/Templates')
		await expect(dialog.getByRole('button', { name: /Create templates folder/ })).toHaveCount(0)

		await dialog.getByRole('button', { name: 'Open folder' }).click()
		await expect(dialog).toBeHidden()
		await expect.poll(() => new URL(page.url()).searchParams.get('dir')).toBe('/Templates')
		await expect(filesListPage.getBreadcrumbs()).toContainText('Templates')
	})
})
