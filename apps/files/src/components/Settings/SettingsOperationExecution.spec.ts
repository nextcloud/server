/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showError } from '@nextcloud/dialogs'
import { mount } from '@vue/test-utils'
import { beforeEach, expect, test, vi } from 'vitest'
import SettingsOperationExecution from './SettingsOperationExecution.vue'

const { put } = vi.hoisted(() => ({ put: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { put } }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn() }))
vi.mock(import('@nextcloud/l10n'), async (importOriginal) => ({
	...await importOriginal(),
	t: (_app: string, text: string) => text,
}))

function mountSettings() {
	return mount(SettingsOperationExecution, {
		global: { stubs: {
			NcSettingsSection: { template: '<section><slot /></section>' },
		} },
	})
}

const flush = () => new Promise<void>((resolve) => setImmediate(resolve))

beforeEach(() => {
	vi.resetAllMocks()
})

test('changes execution for the whole server through the admin OCS route', async () => {
	const wrapper = mountSettings()
	put.mockResolvedValue({ data: { ocs: { data: { mode: 'server' } } } })
	expect(wrapper.get<HTMLInputElement>('input[value="client"]').element.checked).toBe(true)

	await wrapper.get('input[value="server"]').trigger('input')
	await flush()

	expect(put).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('/api/v1/operation-execution/mode'), { mode: 'server' })
	expect(wrapper.get<HTMLInputElement>('input[value="server"]').element.checked).toBe(true)
	wrapper.unmount()
})

test('keeps the saved execution mode after an unsuccessful update', async () => {
	const wrapper = mountSettings()
	put.mockRejectedValue(new Error('offline'))
	await wrapper.get('input[value="server"]').trigger('input')
	await flush()

	expect(wrapper.get<HTMLInputElement>('input[value="client"]').element.checked).toBe(true)
	expect(wrapper.get<HTMLInputElement>('input[value="server"]').element.checked).toBe(false)
	expect(showError).toHaveBeenCalledOnce()
	wrapper.unmount()
})
