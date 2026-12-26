/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type * as Router from '@nextcloud/router'
import type { PropType } from 'vue'

import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import AdminSettingsMailServer from './AdminSettingsMailServer.vue'

type Mode = 'enabled' | 'disabled' | 'custom'

const flushPromises = () => new Promise((resolve) => setTimeout(resolve))

const mocks = vi.hoisted(() => ({
	mode: 'enabled',
	post: vi.fn(),
	confirmPassword: vi.fn(),
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: (app: string, key: string) => {
		if (app === 'core' && key === 'capabilities') {
			return {}
		}
		if (key === 'settingsAdminMail') {
			return {
				configIsReadonly: false,
				docUrl: '',
				smtpModeOptions: [{ label: 'SMTP', id: 'smtp' }],
				smtpEncryptionOptions: [{ label: 'None / STARTTLS', id: '' }],
				smtpSendmailModeOptions: [{ label: 'smtp', id: 'smtp' }],
			}
		}
		if (key === 'settingsAdminMailConfig') {
			return {
				mail_domain: 'example.com',
				mail_from_address: 'noreply',
				mail_smtpmode: 'smtp',
				mail_smtpsecure: '',
				mail_smtphost: 'smtp.example.com',
				mail_smtpport: '25',
				mail_smtpauth: false,
				mail_smtpname: '',
				mail_smtppassword: '********',
				mail_sendmailmode: 'smtp',
				mail_verification_mode: mocks.mode,
			}
		}
		throw new Error(`Unexpected initial state: ${key}`)
	},
}))
vi.mock('@nextcloud/axios', () => ({
	default: { post: mocks.post },
	isAxiosError: () => false,
}))
vi.mock('@nextcloud/password-confirmation', () => ({ confirmPassword: mocks.confirmPassword }))
vi.mock('@nextcloud/router', async (importOriginal) => ({
	...await importOriginal<typeof Router>(),
	generateUrl: (url: string) => url,
}))
vi.mock('@nextcloud/vue/components/NcSelect', async () => {
	const { defineComponent } = await import('vue')
	return {
		default: defineComponent({
			name: 'NcSelect',
			props: {
				value: { type: Object as PropType<{ id: string }>, default: undefined },
				options: { type: Array as PropType<{ id: string, label: string }[]>, required: true },
				inputLabel: { type: String, default: '' },
				disabled: { type: Boolean, default: false },
			},
			render(h) {
				return h('select', {
					attrs: { 'aria-label': this.inputLabel, disabled: this.disabled },
					domProps: { value: this.value?.id },
					on: {
						change: (event: Event) => this.$emit('input', this.options.find((option) => option.id === (event.target as HTMLSelectElement).value)),
					},
				}, this.options.map((option) => h('option', { key: option.id, domProps: { value: option.id } }, option.label)))
			},
		}),
	}
})

function mountMail(mode: Mode) {
	mocks.mode = mode
	return mount(AdminSettingsMailServer)
}

describe('mail certificate verification', () => {
	beforeEach(() => {
		mocks.post.mockReset().mockResolvedValue({})
		mocks.confirmPassword.mockReset().mockResolvedValue(undefined)
	})

	it.each<Mode>(['enabled', 'disabled', 'custom'])('preserves %s verification on an unrelated save', async (mode) => {
		const wrapper = await mountMail(mode)
		await wrapper.get('input[name="mail_smtphost"]').setValue('new.example.com')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(mocks.post).toHaveBeenCalledOnce()
		expect(mocks.post.mock.calls[0][0]).toBe('/settings/admin/mailsettings')
		expect(mocks.post.mock.calls[0][1]).toHaveProperty('mail_smtphost', 'new.example.com')
		expect(mocks.post.mock.calls[0][1]).not.toHaveProperty('mail_noverify')
		expect(mocks.post.mock.calls[0][1]).not.toHaveProperty('mail_verification_mode')
		wrapper.destroy()
	})

	it('retries a verification change after a failed save', async () => {
		mocks.post.mockRejectedValueOnce(new Error('Save failed'))
		const wrapper = await mountMail('custom')
		await wrapper.get('select[aria-label="Certificate verification"]').setValue('disabled')
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(mocks.post.mock.calls[1][1]).toHaveProperty('mail_noverify', true)
		wrapper.destroy()
	})

	it.each([
		['custom', 'disabled', true],
		['custom', 'enabled', false],
		['enabled', 'disabled', true],
		['disabled', 'enabled', false],
	] as const)('sends an explicit change from %s to %s', async (initial, selected, noverify) => {
		const wrapper = await mountMail(initial)
		await wrapper.get('select[aria-label="Certificate verification"]').setValue(selected)
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(mocks.post.mock.calls[0][1]).toHaveProperty('mail_noverify', noverify)
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(mocks.post.mock.calls[1][1]).not.toHaveProperty('mail_noverify')
		wrapper.destroy()
	})

	it('keeps certificate selection unavailable while a save is in flight', async () => {
		let resolveSave!: () => void
		mocks.post.mockReturnValueOnce(new Promise<void>((resolve) => {
			resolveSave = resolve
		}))
		const wrapper = await mountMail('custom')
		const select = wrapper.get('select[aria-label="Certificate verification"]')
		expect((select.element as HTMLSelectElement).value).toBe('custom')
		await select.setValue('disabled')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect((select.element as HTMLSelectElement).disabled).toBe(true)
		resolveSave()
		await flushPromises()
		expect((select.element as HTMLSelectElement).disabled).toBe(false)
		expect(select.find('option[value="custom"]').exists()).toBe(false)
		wrapper.destroy()
	})

	it('prevents overlapping actions while password confirmation is pending', async () => {
		let resolveConfirmation!: () => void
		mocks.confirmPassword.mockReturnValueOnce(new Promise<void>((resolve) => {
			resolveConfirmation = resolve
		}))
		const wrapper = await mountMail('custom')
		const select = wrapper.get('select[aria-label="Certificate verification"]')
		const buttons = wrapper.findAll('button').wrappers
		const testButton = buttons.find((button) => button.text().includes('Send test email'))!
		const saveButton = buttons.find((button) => button.text().includes('Save settings'))!

		await wrapper.find('form').trigger('submit')
		expect((select.element as HTMLSelectElement).disabled).toBe(true)
		expect((testButton.element as HTMLButtonElement).disabled).toBe(true)
		expect((saveButton.element as HTMLButtonElement).disabled).toBe(true)
		await wrapper.find('form').trigger('submit')
		await testButton.trigger('click')
		expect(mocks.confirmPassword).toHaveBeenCalledOnce()
		expect(mocks.post).not.toHaveBeenCalled()

		resolveConfirmation()
		await flushPromises()
		expect(mocks.post).toHaveBeenCalledOnce()
		expect((select.element as HTMLSelectElement).disabled).toBe(false)
		wrapper.destroy()
	})

	it('unlocks the form when password confirmation is canceled', async () => {
		mocks.confirmPassword.mockRejectedValueOnce(new Error('Confirmation canceled'))
		const wrapper = await mountMail('custom')
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(mocks.post).not.toHaveBeenCalled()
		expect((wrapper.get('select[aria-label="Certificate verification"]').element as HTMLSelectElement).disabled).toBe(false)
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(mocks.post).toHaveBeenCalledOnce()
		wrapper.destroy()
	})

	it.each(['save', 'test'] as const)('prevents overlapping operations during %s', async (operation) => {
		let resolveRequest!: () => void
		mocks.post.mockReturnValueOnce(new Promise<void>((resolve) => {
			resolveRequest = resolve
		}))
		const wrapper = await mountMail('enabled')
		const buttons = wrapper.findAll('button').wrappers
		const testButton = buttons.find((button) => button.text().includes('Send test email'))!
		const saveButton = buttons.find((button) => button.text().includes('Save settings'))!

		if (operation === 'save') {
			await wrapper.find('form').trigger('submit')
		} else {
			await testButton.trigger('click')
		}
		await flushPromises()

		expect((testButton.element as HTMLButtonElement).disabled).toBe(true)
		expect((saveButton.element as HTMLButtonElement).disabled).toBe(true)
		await wrapper.find('form').trigger('submit')
		expect(mocks.post).toHaveBeenCalledOnce()

		resolveRequest()
		await flushPromises()
		expect((testButton.element as HTMLButtonElement).disabled).toBe(false)
		expect((saveButton.element as HTMLButtonElement).disabled).toBe(false)
		wrapper.destroy()
	})
})
