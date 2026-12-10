/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/password-confirmation', () => ({ confirmPassword: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn() }))

const service = vi.hoisted(() => ({
	startRegistration: vi.fn(),
	finishRegistration: vi.fn(),
}))
vi.mock('../../../service/WebAuthnRegistrationSerice.ts', () => service)

import WebAuthnAddDevice from './WebAuthnAddDevice.vue'

/**
 * Mount the row and answer the authenticator prompt
 */
async function startNaming() {
	const wrapper = mount(WebAuthnAddDevice, { attachTo: document.body })
	await wrapper.findAll('button')[0].trigger('click')
	await flushPromises()
	return wrapper
}

describe('WebAuthnAddDevice', () => {
	beforeEach(() => {
		service.startRegistration.mockReset().mockResolvedValue({ id: 'credential' })
		service.finishRegistration.mockReset()
	})

	it('asks for a name in place after the authenticator answered', async () => {
		const wrapper = await startNaming()

		const input = wrapper.get('input')
		expect(document.activeElement).toBe(input.element)
		wrapper.unmount()
	})

	it('saves the device with the typed name', async () => {
		service.finishRegistration.mockResolvedValue({ id: 7, name: 'YubiKey' })
		const wrapper = await startNaming()

		const input = wrapper.get('input')
		await input.setValue('YubiKey')
		await input.trigger('keydown', { key: 'Enter' })
		await flushPromises()

		expect(service.finishRegistration).toHaveBeenCalledWith('YubiKey', { id: 'credential' })
		expect(wrapper.emitted('added')).toEqual([[{ id: 7, name: 'YubiKey' }]])
		expect(wrapper.find('input').exists()).toBe(false)
		wrapper.unmount()
	})

	it('saves unnamed on Escape so the authenticator credential is not lost', async () => {
		service.finishRegistration.mockResolvedValue({ id: 8, name: '' })
		const wrapper = await startNaming()

		await wrapper.get('input').trigger('keydown', { key: 'Escape' })
		await flushPromises()

		expect(service.finishRegistration).toHaveBeenCalledWith('', { id: 'credential' })
		expect(wrapper.emitted('added')).toEqual([[{ id: 8, name: '' }]])
		expect(wrapper.find('input').exists()).toBe(false)
		expect(document.activeElement).toBe(wrapper.findAll('button')[0].element)
		wrapper.unmount()
	})

	it('keeps the name field open when saving fails', async () => {
		service.finishRegistration.mockRejectedValue(new Error('nope'))
		const wrapper = await startNaming()

		const input = wrapper.get('input')
		await input.setValue('YubiKey')
		await input.trigger('keydown', { key: 'Enter' })
		await flushPromises()

		expect((wrapper.get('input').element as HTMLInputElement).validationMessage)
			.toBe('Server error while trying to complete WebAuthn device registration')
		expect(wrapper.emitted('added')).toBeUndefined()
		wrapper.unmount()
	})
})
