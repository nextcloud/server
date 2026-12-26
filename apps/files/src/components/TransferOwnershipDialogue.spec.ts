/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { enableAutoUnmount, flushPromises, shallowMount } from '@vue/test-utils'
import { AxiosError, AxiosHeaders } from 'axios'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import TransferOwnershipDialogue from './TransferOwnershipDialogue.vue'

vi.mock('@nextcloud/axios', async (importOriginal) => ({
	...(await importOriginal<object>()),
	default: { get: vi.fn(), post: vi.fn() },
}))
vi.mock('@nextcloud/capabilities', () => ({
	getCapabilities: () => ({ files_sharing: { sharee: { minSearchStringLength: 1 } } }),
}))
vi.mock('@nextcloud/dialogs', () => {
	const builder = {
		allowDirectories: () => builder,
		setMultiSelect: () => builder,
		setButtonFactory: () => builder,
		build: () => ({ pickNodes: vi.fn() }),
	}
	return {
		FilePickerClosed: class extends Error {},
		getFilePickerBuilder: () => builder,
		showError: vi.fn(),
		showSuccess: vi.fn(),
	}
})

enableAutoUnmount(afterEach)

/**
 * Let the transfer request fail with an OCS response with the given status and message
 *
 * @param status - The HTTP status code
 * @param message - The message of the OCS response
 */
function rejectTransfer(status: number, message: string) {
	const headers = new AxiosHeaders()
	vi.mocked(axios.post).mockRejectedValueOnce(new AxiosError('Request failed', undefined, { headers }, undefined, {
		status,
		statusText: '',
		headers,
		config: { headers },
		data: { ocs: { meta: { status: 'failure', statuscode: status, message }, data: [] } },
	}))
}

describe('TransferOwnershipDialogue', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	test('shows the reason why the transfer is forbidden', async () => {
		rejectTransfer(403, 'Sharing is only allowed with group members')

		const wrapper = shallowMount(TransferOwnershipDialogue)
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(showError).toHaveBeenCalledExactlyOnceWith('Sharing is only allowed with group members')
	})

	test('shows that the node is not owned without a reason', async () => {
		rejectTransfer(403, '')

		const wrapper = shallowMount(TransferOwnershipDialogue)
		await wrapper.find('form').trigger('submit')
		await flushPromises()

		expect(showError).toHaveBeenCalledExactlyOnceWith('Cannot transfer ownership of a file or folder you do not own')
	})
})
