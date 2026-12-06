/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createTestingPinia } from '@pinia/testing'
import { mount } from '@vue/test-utils'
import { expect, test, vi } from 'vitest'
import FilesAppSettingsGeneral from './FilesAppSettingsGeneral.vue'
import { useUserConfigStore } from '../../store/userconfig.ts'

vi.mock(import('@nextcloud/l10n'), async (importOriginal) => ({
	...await importOriginal(),
	t: (_app: string, text: string) => text,
}))
vi.mock('@nextcloud/vue/components/NcAppSettingsSection', () => ({
	default: {
		template: '<section><slot /></section>',
	},
}))

test('shows the server mode alongside a different personal choice', () => {
	const pinia = createTestingPinia({ createSpy: vi.fn })
	const store = useUserConfigStore(pinia)
	store.userConfig.select_on_click = true
	store.userConfig.select_on_click_default = false

	const wrapper = mount(FilesAppSettingsGeneral, { global: { plugins: [pinia] } })

	expect(wrapper.text()).toContain('Server default: Single click opens')
	expect(wrapper.find<HTMLInputElement>('input[type="radio"][value="select"]').element.checked).toBe(true)
})

test('shows the operation server default and only updates the personal view', async () => {
	const pinia = createTestingPinia({ createSpy: vi.fn })
	const store = useUserConfigStore(pinia)
	store.userConfig.operations_beta = false
	store.userConfig.operations_beta_default = true

	const wrapper = mount(FilesAppSettingsGeneral, { global: { plugins: [pinia] } })
	await new Promise<void>((resolve) => setImmediate(resolve))

	expect(wrapper.text()).toContain('Server default: New operation display (beta)')
	expect(wrapper.find<HTMLInputElement>('input[value="classic"]').element.checked).toBe(true)
	await wrapper.find('input[value="beta"]').trigger('input')
	expect(store.update).toHaveBeenCalledExactlyOnceWith('operations_beta', true)
	wrapper.unmount()
})
