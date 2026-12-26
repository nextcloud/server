/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { login } from '@nextcloud/e2e-test-server/playwright'
import { installPasswordConfirmationHandler } from '../utils/password-confirmation.ts'
import { retryWithBackoff } from '../utils/retry.ts'
import { test as randomUserTest } from './random-user.ts'

/**
 * Extends the random-user fixture with a `page` logged in as that user.
 */
export const test = randomUserTest.extend({
	page: async ({ page, context, user }, use) => {
		await retryWithBackoff('Authenticating as random user', () => login(context.request, user))
		await installPasswordConfirmationHandler(page, user.password)
		await use(page)
	},
})
