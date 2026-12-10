/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IToken } from '../store/authtoken.ts'

import { createTestingPinia } from '@pinia/testing'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const dialogs = vi.hoisted(() => ({ showConfirmation: vi.fn(), showError: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => dialogs)
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (_app: string, key: string, fallback?: unknown) => (key === 'can_create_app_token' ? true : fallback),
}))

import AuthToken from './AuthToken.vue'
import AuthTokenSection from './AuthTokenSection.vue'
import AuthTokenSetupDialog from './AuthTokenSetupDialog.vue'
import { TokenType, useAuthTokenStore } from '../store/authtoken.ts'

const token: IToken = {
	id: 7,
	name: 'Thunderbird calendar',
	type: TokenType.PERMANENT_TOKEN,
	lastActivity: 1700000000,
	canDelete: true,
	canRename: true,
	scope: { filesystem: false },
}

function mountSection() {
	return mount(AuthTokenSection, {
		global: {
			stubs: {
				AuthToken: true,
				AuthTokenSetup: true,
				AuthTokenSetupDialog: true,
				NcSettingsSection: { template: '<div><slot /></div>' },
			},
			plugins: [createTestingPinia({
				createSpy: vi.fn,
				initialState: { 'auth-token': { tokens: [token] } },
			})],
		},
	})
}

describe('AuthTokenSection regenerate flow', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	it('does nothing when the confirmation is rejected', async () => {
		dialogs.showConfirmation.mockResolvedValueOnce(false)
		const wrapper = mountSection()

		wrapper.findComponent(AuthToken).vm.$emit('regenerate', 'Thunderbird calendar')
		await flushPromises()

		expect(useAuthTokenStore().regenerateToken).not.toHaveBeenCalled()
		expect(wrapper.findComponent(AuthTokenSetupDialog).exists()).toBe(false)
	})

	it('shows the new password once confirmed', async () => {
		dialogs.showConfirmation.mockResolvedValueOnce(true)
		const wrapper = mountSection()
		const response = { deviceToken: { ...token, id: 8 }, loginName: 'alice', token: 'new-secret' }
		vi.mocked(useAuthTokenStore().regenerateToken).mockResolvedValueOnce(response)

		wrapper.findComponent(AuthToken).vm.$emit('regenerate', 'Thunderbird calendar')
		await flushPromises()

		expect(dialogs.showConfirmation.mock.calls[0][0].text).toContain('"Thunderbird calendar"')
		expect(useAuthTokenStore().regenerateToken).toHaveBeenCalledWith(token)
		expect(wrapper.findComponent(AuthTokenSetupDialog).props('token')).toEqual(response)
	})

	it('shows the app password name unescaped in the confirmation', async () => {
		dialogs.showConfirmation.mockResolvedValueOnce(false)
		const wrapper = mountSection()

		wrapper.findComponent(AuthToken).vm.$emit('regenerate', 'Mail & Calendar')
		await flushPromises()

		expect(dialogs.showConfirmation.mock.calls[0][0].text).toContain('"Mail & Calendar"')
	})

	it('reports a failed regeneration', async () => {
		dialogs.showConfirmation.mockResolvedValueOnce(true)
		const wrapper = mountSection()
		vi.mocked(useAuthTokenStore().regenerateToken).mockRejectedValueOnce(new Error('Request failed'))

		wrapper.findComponent(AuthToken).vm.$emit('regenerate', 'Thunderbird calendar')
		await flushPromises()

		expect(dialogs.showError).toHaveBeenCalledTimes(1)
		expect(wrapper.findComponent(AuthTokenSetupDialog).exists()).toBe(false)
	})
})
