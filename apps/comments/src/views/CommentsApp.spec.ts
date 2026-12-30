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
const markCommentsAsRead = vi.hoisted(() => vi.fn())
const visibility = vi.hoisted(() => ({} as { onChange?: (isVisible: boolean) => Promise<void> }))

vi.mock('@nextcloud/auth', async (importOriginal) => ({
	...await importOriginal<typeof Auth>(),
	getCurrentUser: () => ({ uid: 'admin', displayName: 'Admin' }),
}))
vi.mock('@vueuse/components', async (importOriginal) => ({
	...await importOriginal<typeof VueUseComponents>(),
	vElementVisibility: {
		mounted(_el: HTMLElement, binding: { value: (isVisible: boolean) => Promise<void> }) {
			visibility.onChange = binding.value
		},
	},
}))
vi.mock('../services/GetComments.ts', () => ({
	DEFAULT_LIMIT: 20,
	getComments,
}))
vi.mock('../services/ReadComments.ts', () => ({
	markCommentsAsRead,
}))

/**
 * Mount the comments of a file, with the visibility of the tab left to the test
 */
function mountCommentsApp() {
	return shallowMount(CommentsApp, {
		props: { resourceId: 42 },
	})
}

describe('CommentsApp read marker', () => {
	beforeEach(() => {
		getComments.mockReset()
		markCommentsAsRead.mockReset()
	})

	it('marks the comments as read once the tab is visible and the comments are loaded', async () => {
		getComments.mockResolvedValue({ data: [] })
		mountCommentsApp()
		await flushPromises()

		await visibility.onChange!(true)

		expect(markCommentsAsRead).toHaveBeenCalledExactlyOnceWith('files', 42, expect.any(Date))
	})

	it('waits for the comments to be loaded when the tab is visible first', async () => {
		let resolveComments: (value: { data: [] }) => void = () => {}
		getComments.mockReturnValue(new Promise((resolve) => {
			resolveComments = resolve
		}))
		mountCommentsApp()

		await visibility.onChange!(true)
		expect(markCommentsAsRead).not.toHaveBeenCalled()

		resolveComments({ data: [] })
		await flushPromises()
		expect(markCommentsAsRead).toHaveBeenCalledExactlyOnceWith('files', 42, expect.any(Date))
	})

	it('does not mark the comments as read while the tab is hidden', async () => {
		getComments.mockResolvedValue({ data: [] })
		mountCommentsApp()
		await flushPromises()

		await visibility.onChange!(false)

		expect(markCommentsAsRead).not.toHaveBeenCalled()
	})

	it('does not mark the comments as read when they could not be loaded', async () => {
		getComments.mockRejectedValue(new Error('Network error'))
		mountCommentsApp()
		await flushPromises()

		await visibility.onChange!(true)

		expect(markCommentsAsRead).not.toHaveBeenCalled()
	})
})

describe('CommentsApp loading', () => {
	beforeEach(() => {
		getComments.mockReset()
		markCommentsAsRead.mockReset()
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
