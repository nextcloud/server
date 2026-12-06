/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { beforeEach, expect, test, vi } from 'vitest'
import SettingsClickBehavior from './SettingsClickBehavior.vue'

const { post, put } = vi.hoisted(() => ({ post: vi.fn(), put: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { post, put } }))
vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
	showSuccess: vi.fn(),
}))
vi.mock(import('@nextcloud/l10n'), async (importOriginal) => ({
	...await importOriginal(),
	t: (_app: string, text: string) => text,
}))

const flushPromises = () => new Promise<void>((resolve) => setImmediate(resolve))

function mountSettings() {
	return mount(SettingsClickBehavior, {
		global: { stubs: {
			NcSettingsSection: { template: '<section><slot /></section>' },
			NcButton: { template: '<button @click="$emit(\'click\')"><slot /></button>' },
			NcDialog: { name: 'NcDialog', props: ['buttons'], template: '<div><slot /></div>' },
		} },
	})
}

beforeEach(() => {
	vi.resetAllMocks()
	post.mockResolvedValue({ data: { ocs: { data: { selectOnClick: true } } } })
	put.mockResolvedValue({})
})

test('saving the server default never resets personal choices', async () => {
	const wrapper = mountSettings()
	const control = wrapper.find<HTMLInputElement>('input[type="radio"][value="select"]')
	await control.trigger('input')
	await flushPromises()

	expect(put).toHaveBeenCalledWith(expect.stringContaining('/api/v1/click-settings/default'), { selectOnClick: true })
	expect(wrapper.find<HTMLInputElement>('input[type="radio"][value="select"]').element.checked).toBe(true)
	expect(post).not.toHaveBeenCalled()
})

test('all users are switched only after confirmation', async () => {
	const wrapper = mountSettings()
	await wrapper.find('button').trigger('click')
	wrapper.findComponent({ name: 'NcDialog' }).props('buttons')[0].callback()
	await flushPromises()
	expect(post).not.toHaveBeenCalled()

	await wrapper.find('button').trigger('click')
	wrapper.findComponent({ name: 'NcDialog' }).vm.$emit('update:open', false)
	await flushPromises()
	expect(post).not.toHaveBeenCalled()

	await wrapper.find('button').trigger('click')
	wrapper.findComponent({ name: 'NcDialog' }).props('buttons')[1].callback()
	await flushPromises()
	expect(post).toHaveBeenCalledTimes(1)
	expect(post).toHaveBeenCalledWith(expect.stringContaining('/api/v1/click-settings/apply-default'))
})
