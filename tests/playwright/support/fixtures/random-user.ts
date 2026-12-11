/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext } from '@playwright/test'

import { User } from '@nextcloud/e2e-test-server'
import { test as baseTest } from '@playwright/test'
import { retryWithBackoff } from '../utils/retry.ts'

const ADMIN_OCS_HEADERS = {
	Accept: 'application/json',
	'OCS-APIRequest': 'true',
	Authorization: 'Basic ' + Buffer.from('admin:admin').toString('base64'),
}

/**
 * Create or delete a user through the provisioning API. This is a lot faster
 * than occ, which boots a new Nextcloud process for every call.
 *
 * @param request - Request context, admin credentials are added
 * @param method - `post` to create the user, `delete` to delete it
 * @param user - The user
 */
async function provisionUser(request: APIRequestContext, method: 'post' | 'delete', user: User): Promise<void> {
	const response = method === 'post'
		? await request.post('/ocs/v2.php/cloud/users', { headers: ADMIN_OCS_HEADERS, form: { userid: user.userId, password: user.password } })
		: await request.delete(`/ocs/v2.php/cloud/users/${user.userId}`, { headers: ADMIN_OCS_HEADERS })
	// OCS returns HTTP 200 even on failure; the real status lives in ocs.meta
	const meta = (await response.json()).ocs?.meta
	if (meta?.statuscode !== 200) {
		throw new Error(`${method} of user ${user.userId} failed: ${meta?.statuscode} ${meta?.message}`)
	}
}

/**
 * Extends the base test with a freshly-created random `user`.
 * The user is deleted in teardown regardless of test outcome.
 */
export const test = baseTest.extend<{ user: User }>({
	user: async ({ request }, use) => {
		const user = User.createRandom()
		await retryWithBackoff('Creating a random user', () => provisionUser(request, 'post', user))
		await use(user)
		await provisionUser(request, 'delete', user).catch(() => {})
	},
})
