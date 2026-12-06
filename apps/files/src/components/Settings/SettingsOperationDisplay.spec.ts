/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { beforeEach, expect, test, vi } from 'vitest'
import SettingsOperationDisplay from './SettingsOperationDisplay.vue'

const { post, put } = vi.hoisted(() => ({ post: vi.fn(), put: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { post, put } }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock(import('@nextcloud/l10n'), async (importOriginal) => ({
	...await importOriginal(),
	t: (_app: string, text: string) => text,
}))

const flushPromises = () => new Promise<void>((resolve) => setImmediate(resolve))

function mountSettings() {
	return mount(SettingsOperationDisplay, {
		global: { stubs: {
			NcSettingsSection: { template: '<section><slot /></section>' },
			NcButton: { template: '<button @click="$emit(\'click\')"><slot /></button>' },
			NcDialog: { name: 'NcDialog', props: ['buttons'], template: '<div><slot /></div>' },
		} },
	})
}

beforeEach(() => {
	vi.resetAllMocks()
	put.mockResolvedValue({})
	post.mockResolvedValue({ data: { ocs: { data: { enabled: true } } } })
})

test('saving the default operation display preserves the personal choice', async () => {
	const wrapper = mountSettings()
	expect(wrapper.find<HTMLInputElement>('input[value="classic"]').element.checked).toBe(true)

	await wrapper.find('input[value="beta"]').trigger('input')
	await flushPromises()

	expect(put).toHaveBeenCalledWith(expect.stringContaining('/api/v1/operation-display/default'), { enabled: true })
	expect(wrapper.find<HTMLInputElement>('input[value="beta"]').element.checked).toBe(true)
	expect(post).not.toHaveBeenCalled()
	wrapper.unmount()
})

test('requires confirmation to apply the operation display to all users', async () => {
	const wrapper = mountSettings()
	await wrapper.find('button').trigger('click')
	wrapper.findComponent({ name: 'NcDialog' }).vm.$emit('update:open', false)
	await flushPromises()
	expect(post).not.toHaveBeenCalled()

	await wrapper.find('button').trigger('click')
	wrapper.findComponent({ name: 'NcDialog' }).props('buttons')[1].callback()
	await flushPromises()

	expect(post).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('/api/v1/operation-display/apply-default'))
	wrapper.unmount()
})
