/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { login } from '@nextcloud/e2e-test-server/playwright'
import { expect, request } from '@playwright/test'
import { test } from '../../support/fixtures/personal-settings-page.ts'
import { getToast } from '../../support/utils/toast.ts'

const newPassword = 'Another-Passw0rd-for-e2e!'

test.describe('Settings: Change password', () => {
	test.beforeEach(async ({ passwordPage }) => {
		await passwordPage.open()
	})

	test('changes the password', async ({ page, passwordPage, user, baseURL }) => {
		await passwordPage.changePassword(user.password, newPassword)

		await expect(getToast(page, 'Saved')).toBeVisible()
		await expect(passwordPage.editButton()).toBeFocused()

		const context = await request.newContext({ baseURL })
		await expect(login(context, user)).rejects.toThrow()
		await login(context, { ...user, password: newPassword })
		await context.dispose()
	})

	test('rejects a wrong current password', async ({ passwordPage }) => {
		await passwordPage.enterCurrentPassword('not-my-password')

		await expect(passwordPage.currentPasswordInput()).toHaveJSProperty('validationMessage', 'Wrong password')
		await expect(passwordPage.newPasswordInput()).toHaveCount(0)
	})
})
