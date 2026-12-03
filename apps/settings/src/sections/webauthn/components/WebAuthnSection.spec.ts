/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@simplewebauthn/browser', () => ({ browserSupportsWebAuthn: () => true }))

const confirmPassword = vi.hoisted(() => vi.fn())
vi.mock('@nextcloud/password-confirmation', () => ({ confirmPassword }))

const removeRegistration = vi.hoisted(() => vi.fn())
vi.mock('../../../service/WebAuthnRegistrationSerice.ts', () => ({ removeRegistration }))

import WebAuthnSection from './WebAuthnSection.vue'

// Name of the row that last received focus
const focused = vi.hoisted(() => ({ name: '' }))

const WebAuthnDeviceStub = {
	props: ['name'],
	emits: ['delete'],
	methods: {
		focus() {
			focused.name = this.name
		},
	},
	template: '<button @click="$emit(\'delete\')">{{ name }}</button>',
}

const WebAuthnAddDeviceStub = {
	emits: ['added'],
	methods: {
		focus() {
			focused.name = 'add'
		},
	},
	template: '<button>Add passkey or security key</button>',
}

// Renders the `buttons` prop as real buttons, so the callbacks run on click
const NcDialogStub = {
	props: ['buttons', 'name'],
	emits: ['update:open'],
	template: '<div role="dialog" :aria-label="name"><button v-for="(button, index) in buttons" :key="index" @click="button.callback?.(); $emit(\'update:open\', false)">{{ button.label }}</button></div>',
}

/**
 * @param props Props for the section
 */
function mountSection(props: Record<string, unknown> = {}) {
	return mount(WebAuthnSection, {
		props: {
			initialDevices: [
				{ id: 1, name: 'Key 10' },
				{ id: 2, name: 'Key 2' },
				{ id: 3, name: 'Laptop' },
			],
			isHttps: true,
			...props,
		},
		global: {
			stubs: {
				WebAuthnDevice: WebAuthnDeviceStub,
				WebAuthnAddDevice: WebAuthnAddDeviceStub,
				NcDialog: NcDialogStub,
			},
		},
	})
}

type Wrapper = ReturnType<typeof mountSection>

/**
 * @param wrapper The mounted section
 */
function deviceNames(wrapper: Wrapper) {
	return wrapper.findAllComponents(WebAuthnDeviceStub).map((row) => row.props('name'))
}

/**
 * Pick Delete on a row and answer the confirmation
 *
 * @param wrapper The mounted section
 * @param index The row to delete
 * @param answer The confirmation button to click
 */
async function deleteRow(wrapper: Wrapper, index: number, answer = 'Delete') {
	await wrapper.findAllComponents(WebAuthnDeviceStub)[index].trigger('click')
	await wrapper.get('[role="dialog"]').findAll('button').find((button) => button.text() === answer)!.trigger('click')
	await flushPromises()
}

describe('WebAuthnSection', () => {
	beforeEach(() => {
		confirmPassword.mockReset().mockResolvedValue(undefined)
		removeRegistration.mockReset().mockResolvedValue(undefined)
		focused.name = ''
	})

	it('lists the devices in natural name order', () => {
		const wrapper = mountSection()
		expect(deviceNames(wrapper)).toEqual(['Key 2', 'Key 10', 'Laptop'])
	})

	it('names unnamed devices', async () => {
		const wrapper = mountSection({ initialDevices: [{ id: 1, name: null }] })
		expect(deviceNames(wrapper)).toEqual(['Unnamed device'])

		await wrapper.getComponent(WebAuthnDeviceStub).trigger('click')
		expect(wrapper.get('[role="dialog"]').attributes('aria-label')).toBe('Delete Unnamed device?')
	})

	it('warns and hides the add row on an insecure connection', () => {
		const wrapper = mountSection({ isHttps: false, isLocalhost: false })
		expect(wrapper.text()).toContain('Passwordless authentication requires a secure connection.')
		expect(wrapper.findComponent(WebAuthnAddDeviceStub).exists()).toBe(false)
		expect(deviceNames(wrapper)).toHaveLength(3)
	})

	it('shows a device the add row registered', async () => {
		const wrapper = mountSection()
		wrapper.findComponent(WebAuthnAddDeviceStub).vm.$emit('added', { id: 4, name: 'Phone' })
		await flushPromises()
		expect(deviceNames(wrapper)).toEqual(['Key 2', 'Key 10', 'Laptop', 'Phone'])
	})

	it('asks for confirmation before deleting', async () => {
		const wrapper = mountSection()
		await wrapper.findAllComponents(WebAuthnDeviceStub)[0].trigger('click')

		expect(wrapper.get('[role="dialog"]').attributes('aria-label')).toBe('Delete Key 2?')
		expect(removeRegistration).not.toHaveBeenCalled()
	})

	it('keeps the device and refocuses its row when the confirmation is cancelled', async () => {
		const wrapper = mountSection()
		await deleteRow(wrapper, 0, 'Cancel')

		expect(removeRegistration).not.toHaveBeenCalled()
		expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
		expect(deviceNames(wrapper)).toEqual(['Key 2', 'Key 10', 'Laptop'])
		expect(focused.name).toBe('Key 2')
	})

	it('removes a deleted device and focuses the row that took its place', async () => {
		const wrapper = mountSection()
		await deleteRow(wrapper, 0)

		expect(confirmPassword).toHaveBeenCalled()
		expect(removeRegistration).toHaveBeenCalledWith(2)
		expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
		expect(deviceNames(wrapper)).toEqual(['Key 10', 'Laptop'])
		expect(focused.name).toBe('Key 10')
	})

	it('focuses the add row after deleting the last device', async () => {
		const wrapper = mountSection({ initialDevices: [{ id: 1, name: 'Key' }] })
		await deleteRow(wrapper, 0)

		expect(deviceNames(wrapper)).toEqual([])
		expect(focused.name).toBe('add')
	})

	it('keeps the device when the server refuses to delete it', async () => {
		removeRegistration.mockRejectedValueOnce(new Error('Network Error'))
		const wrapper = mountSection()
		await deleteRow(wrapper, 0)

		expect(deviceNames(wrapper)).toEqual(['Key 2', 'Key 10', 'Laptop'])
	})
})
