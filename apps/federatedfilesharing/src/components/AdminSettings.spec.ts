/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { cleanup, fireEvent, render } from '@testing-library/vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import AdminSettings from './AdminSettings.vue'

const initialState = vi.hoisted(() => ({ values: {} as Record<string, unknown> }))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: (app: string, key: string) => initialState.values[key] ?? false,
}))
vi.mock('@nextcloud/password-confirmation', () => ({ confirmPassword: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({
	default: { post: vi.fn(async () => ({ data: { ocs: { meta: { status: 'ok' } } } })) },
}))

const label = 'Allow federated shares to be reshared with a third server'
const help = "Example: Alice shares a file or folder with Bob on another server, and Bob reshares it with Carol on a third server. When this is off on Bob's server, Bob can't share anything he received from another server with other servers. When it's off on Alice's server, her server refuses Bob's requests to reshare what she shared, but Bob's server can still share items inside a shared folder."
const url = expect.stringContaining('/apps/provisioning_api/api/v1/config/apps/files_sharing/federated_third_party_sharing_enabled')

describe('Federated admin settings: third-party sharing', () => {
	beforeEach(() => vi.clearAllMocks())
	afterEach(cleanup)

	it.each([
		[true, 'no'],
		[false, 'yes'],
	])('shows the stored value %s and saves "%s" when toggled', async (stored, saved) => {
		initialState.values = { thirdPartySharingEnabled: stored, sharingFederatedDocUrl: '' }
		const component = render(AdminSettings)
		const input = component.getByRole('switch', { name: label }) as HTMLInputElement
		expect(input.checked).toBe(stored)
		expect(document.getElementById(input.getAttribute('aria-describedby')!)!.textContent!.trim())
			.toBe(help)

		await fireEvent.click(input)

		await vi.waitFor(() => expect(axios.post).toHaveBeenCalledWith(url, { value: saved }))
		expect(input.checked).toBe(!stored)
	})
})
