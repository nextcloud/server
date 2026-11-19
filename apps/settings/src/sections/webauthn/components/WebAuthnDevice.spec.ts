/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import WebAuthnDevice from './WebAuthnDevice.vue'

// Renders the `buttons` prop as real buttons, so the callbacks run on click
const NcDialogStub = {
	props: ['buttons', 'name'],
	emits: ['update:open'],
	template: '<div role="dialog" :aria-label="name"><button v-for="(button, index) in buttons" :key="index" @click="button.callback?.(); $emit(\'update:open\', false)">{{ button.label }}</button></div>',
}

const NcActionButtonStub = {
	emits: ['click'],
	template: '<button @click="$emit(\'click\')"><slot /></button>',
}

/**
 * @param name The device name
 */
function mountDevice(name: string | null = 'YubiKey') {
	return mount(WebAuthnDevice, {
		props: { name },
		global: {
			stubs: {
				NcActions: { template: '<div><slot /></div>' },
				NcActionButton: NcActionButtonStub,
				NcDialog: NcDialogStub,
			},
		},
	})
}

/**
 * @param wrapper The mounted device
 * @param label The button text
 */
function findButton(wrapper: ReturnType<typeof mountDevice>, label: string) {
	return wrapper.findAll('button').find((button) => button.text() === label)!
}

describe('WebAuthnDevice', () => {
	it('asks for confirmation before deleting', async () => {
		const wrapper = mountDevice()

		await findButton(wrapper, 'Delete').trigger('click')
		expect(wrapper.emitted('delete')).toBeUndefined()
		expect(wrapper.get('[role="dialog"]').attributes('aria-label')).toBe('Delete YubiKey?')

		await wrapper.get('[role="dialog"]').findAll('button').find((button) => button.text() === 'Delete')!.trigger('click')
		expect(wrapper.emitted('delete')).toHaveLength(1)
		expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
	})

	it('keeps the device when the confirmation is cancelled', async () => {
		const wrapper = mountDevice()

		await findButton(wrapper, 'Delete').trigger('click')
		await findButton(wrapper, 'Cancel').trigger('click')

		expect(wrapper.emitted('delete')).toBeUndefined()
		expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
	})

	it('names unnamed devices in the confirmation', async () => {
		const wrapper = mountDevice(null)

		await findButton(wrapper, 'Delete').trigger('click')

		expect(wrapper.get('[role="dialog"]').attributes('aria-label')).toBe('Delete Unnamed device?')
	})
})
