/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { TestingPinia } from '@pinia/testing'

import { createTestingPinia } from '@pinia/testing'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'

// `<script setup>` children are invisible to VTU stubs, so swap them via
// `vi.mock` (see dialogTestHelpers).
const { confirmPassword, showError } = vi.hoisted(() => ({ confirmPassword: vi.fn(), showError: vi.fn() }))

vi.mock('@nextcloud/password-confirmation', () => ({ confirmPassword }))
vi.mock('@nextcloud/dialogs', () => ({ showError, showSuccess: vi.fn() }))
vi.mock('@nextcloud/vue/components/NcDialog', async () => ({ default: (await import('./dialogTestHelpers.ts')).NcDialogStub }))
vi.mock('@nextcloud/vue/components/NcButton', async () => ({ default: (await import('./dialogTestHelpers.ts')).NcButtonStub }))
vi.mock('./UserFormFields.vue', async () => ({ default: (await import('./dialogTestHelpers.ts')).UserFormFieldsStub }))

// Decouple the dialog test from form-data diffing internals: always report a
// non-empty change set so save() proceeds past its early return. Other exports
// (used transitively by the form sub-components) are kept real.
vi.mock('../../../../components/Users/userFormUtils.ts', async (importActual) => ({
	...(await importActual()),
	userToFormData: () => ({
		username: 'bob',
		displayName: 'Bob',
		password: '',
		email: '',
		groups: [],
		subadminGroups: [],
		quota: { id: 'default' },
		language: { code: 'en' },
		manager: { id: '' },
		teams: [],
		reports: [],
	}),
	diffPayload: () => ({ displayName: 'Bobby' }),
}))

import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import EditUserDialog from './EditUserDialog.vue'
import { useUsersStore } from '../../store/users.ts'
import { NcDialogStub } from './dialogTestHelpers.ts'

let pinia: TestingPinia
let store: ReturnType<typeof useUsersStore>

function mountDialog() {
	return mount(EditUserDialog, {
		props: {
			user: { id: 'bob', backendCapabilities: { setPassword: true } },
			quotaOptions: [],
		},
		global: { plugins: [pinia] },
	})
}

describe('EditUserDialog loading feedback', () => {
	beforeEach(() => {
		pinia = createTestingPinia({
			createSpy: vi.fn,
			initialState: { 'settings-users': { groups: [], serverData: { languages: [], canChangePassword: true }, minPasswordLength: 8 } },
		})
		store = useUsersStore()
		vi.clearAllMocks()
		confirmPassword.mockResolvedValue(undefined)
	})

	it('does not dispatch a second save request while one is in flight', async () => {
		vi.mocked(store.editUserMultiField).mockReturnValue(new Promise<void>(() => {}))
		const wrapper = mountDialog()

		await wrapper.find('form').trigger('submit')
		await flushPromises()
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(store.editUserMultiField).toHaveBeenCalledOnce()
	})

	it('marks the form as busy and inert while saving', async () => {
		confirmPassword.mockReturnValue(new Promise(() => {}))
		const wrapper = mountDialog()

		await wrapper.find('form').trigger('submit')

		const form = wrapper.find('form')
		expect(form.attributes('aria-busy')).toBe('true')
		expect(form.attributes('inert')).toBeDefined()
	})

	it('shows a spinner and busy label on the submit button while saving', async () => {
		confirmPassword.mockReturnValue(new Promise(() => {}))
		const wrapper = mountDialog()

		await wrapper.find('form').trigger('submit')

		expect(wrapper.findComponent(NcLoadingIcon).exists()).toBe(true)
		expect(wrapper.find('[data-test="submit"]').text()).toContain('Saving')
	})

	it('sets aria-disabled (not disabled) on the submit button while saving', async () => {
		confirmPassword.mockReturnValue(new Promise(() => {}))
		const wrapper = mountDialog()
		const submit = wrapper.find('[data-test="submit"]')

		expect(submit.attributes('aria-disabled')).toBe('false')
		expect(submit.attributes('disabled')).toBeUndefined()

		await wrapper.find('form').trigger('submit')

		expect(submit.attributes('aria-disabled')).toBe('true')
		expect(submit.attributes('disabled')).toBeUndefined()
	})

	it('prevents closing the dialog while saving', async () => {
		confirmPassword.mockReturnValue(new Promise(() => {}))
		const wrapper = mountDialog()
		const dialog = wrapper.findComponent(NcDialogStub)

		expect(dialog.props('noClose')).toBe(false)

		await wrapper.find('form').trigger('submit')

		expect(dialog.props('noClose')).toBe(true)
	})

	it('stops quietly when the password dialog is cancelled', async () => {
		confirmPassword.mockRejectedValue(new Error('cancelled'))
		const wrapper = mountDialog()

		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(store.editUserMultiField).not.toHaveBeenCalled()
		expect(showError).not.toHaveBeenCalled()
		expect(wrapper.findComponent(NcDialogStub).props('noClose')).toBe(false)
	})
})

describe('EditUserDialog reports', () => {
	beforeEach(() => {
		pinia = createTestingPinia({
			createSpy: vi.fn,
			initialState: { 'settings-users': { groups: [], serverData: { languages: [], canChangePassword: true }, minPasswordLength: 8 } },
		})
		store = useUsersStore()
		vi.clearAllMocks()
	})

	function reportsConfig(wrapper: ReturnType<typeof mountDialog>) {
		return (wrapper.findComponent({ name: 'UserFormFields' }).vm.$attrs.fieldConfig as { reports: { disabled: boolean } }).reports
	}

	it('keeps the reports field disabled until the reports are loaded', async () => {
		let resolve: (reports: Array<{ id: string, displayname: string }>) => void = () => {}
		vi.mocked(store.fetchUserReports).mockReturnValue(new Promise((r) => {
			resolve = r
		}))
		const wrapper = mountDialog()
		await nextTick()
		expect(store.fetchUserReports).toHaveBeenCalledWith('bob')
		expect(reportsConfig(wrapper).disabled).toBe(true)

		resolve([{ id: 'carol', displayname: 'Carol' }])
		await flushPromises()
		expect(reportsConfig(wrapper).disabled).toBe(false)
	})

	it('keeps the reports field disabled when the reports failed to load', async () => {
		vi.mocked(store.fetchUserReports).mockRejectedValue(new Error('network'))
		const wrapper = mountDialog()
		await flushPromises()

		expect(reportsConfig(wrapper).disabled).toBe(true)
		expect(showError).toHaveBeenCalledOnce()
	})
})
