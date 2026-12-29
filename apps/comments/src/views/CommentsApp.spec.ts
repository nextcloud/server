/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type * as Auth from '@nextcloud/auth'
import type * as VueUseComponents from '@vueuse/components'

import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import CommentsApp from './CommentsApp.vue'

const getComments = vi.hoisted(() => vi.fn())

vi.mock('@nextcloud/auth', async (importOriginal) => ({
	...await importOriginal<typeof Auth>(),
	getCurrentUser: () => ({ uid: 'admin', displayName: 'Admin' }),
}))
vi.mock('@vueuse/components', async (importOriginal) => ({
	...await importOriginal<typeof VueUseComponents>(),
	vElementVisibility: {},
}))
vi.mock('../services/GetComments.ts', () => ({
	DEFAULT_LIMIT: 20,
	getComments,
}))

/**
 * Mount the comments of a file
 */
function mountCommentsApp() {
	return shallowMount(CommentsApp, {
		props: { resourceId: 42 },
	})
}

describe('CommentsApp loading', () => {
	beforeEach(() => {
		getComments.mockReset()
	})

	it('does not show an error when a pending request is replaced by a new one', async () => {
		getComments.mockImplementationOnce((_data, { signal }: { signal: AbortSignal }) => new Promise((_resolve, reject) => {
			signal.addEventListener('abort', () => reject(signal.reason))
		}))
		getComments.mockResolvedValueOnce({ data: [] })
		const wrapper = mountCommentsApp()

		await wrapper.vm.update(42)
		await flushPromises()

		expect(getComments).toHaveBeenCalledTimes(2)
		expect(wrapper.find('.comments__error').exists()).toBe(false)
		expect(wrapper.find('.comments__empty').exists()).toBe(true)
	})

	it('shows an error when the comments could not be loaded', async () => {
		getComments.mockRejectedValue(new Error('Network error'))
		const wrapper = mountCommentsApp()
		await flushPromises()

		expect(wrapper.find('.comments__error').exists()).toBe(true)
	})
})
