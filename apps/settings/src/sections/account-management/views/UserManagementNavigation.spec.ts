/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createTestingPinia } from '@pinia/testing'
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import UserManagementNavigation from './UserManagementNavigation.vue'

vi.mock('vue-router', async (importActual) => ({
	...(await importActual<object>()),
	useRoute: () => ({ params: {} }),
}))

const RouterLinkStub = defineComponent({
	setup(_, { slots }) {
		return () => slots.default?.({ href: '#', navigate: () => {}, isActive: false, isExactActive: false })
	},
})

/**
 * Mount the navigation and return the text of the "All accounts" counter
 *
 * @param userCount The overall user count sent by the server
 * @param isAdmin Whether the current account is an admin
 */
function getAllAccountsCounter(userCount: number, isAdmin: boolean) {
	const wrapper = mount(UserManagementNavigation, {
		global: {
			stubs: {
				AppNavigationGroupList: true,
				UserSettingsDialog: true,
				RouterLink: RouterLinkStub,
			},
			plugins: [createTestingPinia({
				createSpy: vi.fn,
				initialState: {
					'settings-users': {
						userCount,
						serverData: { isAdmin, isDelegatedAdmin: false },
						searchQuery: '',
					},
				},
			})],
		},
	})
	return wrapper.find('#everyone .counter-bubble__counter').text()
}

describe('UserManagementNavigation', () => {
	it('shows the exact user count below the subadmin limit', () => {
		expect(getAllAccountsCounter(998, false)).toBe('998')
	})

	it('marks the user count of subadmins as a lower bound once the server stops counting', () => {
		expect(getAllAccountsCounter(999, false)).toBe('999+')
	})

	it('shows the full user count to admins', () => {
		expect(getAllAccountsCounter(5241, true)).toBe('5.2K')
	})
})
