/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IToken } from '../store/authtoken.ts'

import { createTestingPinia } from '@pinia/testing'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const dialogs = vi.hoisted(() => ({ showError: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => dialogs)
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (_app: string, key: string, fallback?: unknown) => (key === 'can_create_app_token' ? true : fallback),
}))

import NcDialog from '@nextcloud/vue/components/NcDialog'
import AuthToken from './AuthToken.vue'
import AuthTokenRegenerateDialog from './AuthTokenRegenerateDialog.vue'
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
				AuthTokenRegenerateDialog: true,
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

	it('asks before regenerating', async () => {
		const wrapper = mountSection()

		wrapper.findComponent(AuthToken).vm.$emit('regenerate', 'Thunderbird calendar')
		await flushPromises()

		expect(wrapper.findComponent(AuthTokenRegenerateDialog).props('label')).toBe('Thunderbird calendar')
		expect(useAuthTokenStore().regenerateToken).not.toHaveBeenCalled()
	})

	it('does nothing when the dialog is closed', async () => {
		const wrapper = mountSection()

		wrapper.findComponent(AuthToken).vm.$emit('regenerate', 'Thunderbird calendar')
		await flushPromises()
		wrapper.findComponent(AuthTokenRegenerateDialog).vm.$emit('update:open', false)
		await flushPromises()

		expect(wrapper.findComponent(AuthTokenRegenerateDialog).exists()).toBe(false)
		expect(useAuthTokenStore().regenerateToken).not.toHaveBeenCalled()
	})

	it('regenerates with the chosen lifetime and shows the new password', async () => {
		const wrapper = mountSection()
		const response = { deviceToken: { ...token, id: 8 }, loginName: 'alice', token: 'new-secret' }
		vi.mocked(useAuthTokenStore().regenerateToken).mockResolvedValueOnce(response)

		wrapper.findComponent(AuthToken).vm.$emit('regenerate', 'Thunderbird calendar')
		await flushPromises()
		wrapper.findComponent(AuthTokenRegenerateDialog).vm.$emit('confirm', 90)
		await flushPromises()

		expect(useAuthTokenStore().regenerateToken).toHaveBeenCalledWith(token, 90)
		expect(wrapper.findComponent(AuthTokenSetupDialog).props('token')).toEqual(response)
	})

	it('reports a failed regeneration', async () => {
		const wrapper = mountSection()
		vi.mocked(useAuthTokenStore().regenerateToken).mockRejectedValueOnce(new Error('Request failed'))

		wrapper.findComponent(AuthToken).vm.$emit('regenerate', 'Thunderbird calendar')
		await flushPromises()
		wrapper.findComponent(AuthTokenRegenerateDialog).vm.$emit('confirm', null)
		await flushPromises()

		expect(dialogs.showError).toHaveBeenCalledTimes(1)
		expect(wrapper.findComponent(AuthTokenSetupDialog).exists()).toBe(false)
	})
})

describe('AuthTokenRegenerateDialog', () => {
	function mountDialog(label: string, maxExpires: number | null = null) {
		return mount(AuthTokenRegenerateDialog, {
			props: { open: true, label, maxExpires },
			global: { stubs: { NcDialog: { props: ['buttons'], template: '<div><slot /></div>' } } },
		})
	}

	function clickRegenerate(wrapper: ReturnType<typeof mountDialog>) {
		const buttons = wrapper.findComponent(NcDialog).props('buttons') as { label: string, callback: () => void }[]
		buttons.find(({ label }) => label === 'Regenerate')!.callback()
	}

	it('shows the app password name unescaped', () => {
		const wrapper = mountDialog('Mail & Calendar')

		expect(wrapper.text()).toContain('"Mail & Calendar" gets a new password')
	})

	it('confirms with the picked lifetime', async () => {
		const wrapper = mountDialog('CI')

		clickRegenerate(wrapper)

		expect(wrapper.emitted('confirm')).toEqual([[null]])
		expect(wrapper.emitted('update:open')).toEqual([[false]])
	})

	it('keeps roughly the lifetime the old password had left', () => {
		const wrapper = mountDialog('CI', Math.floor(Date.now() / 1000) + 25 * 24 * 60 * 60)

		clickRegenerate(wrapper)

		expect(wrapper.emitted('confirm')).toEqual([[30]])
	})
})
