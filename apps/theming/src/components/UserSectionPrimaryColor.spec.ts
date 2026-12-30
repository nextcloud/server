/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import NcColorPicker from '@nextcloud/vue/components/NcColorPicker'
import UserSectionPrimaryColor from './UserSectionPrimaryColor.vue'

const { axiosDelete, axiosPost } = vi.hoisted(() => ({
	axiosDelete: vi.fn(),
	axiosPost: vi.fn(),
}))

vi.mock('@nextcloud/axios', () => ({
	default: { delete: axiosDelete, post: axiosPost },
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: () => ({ primaryColor: '#ff0000', defaultPrimaryColor: '#0082c9' }),
}))

describe('UserSectionPrimaryColor', () => {
	beforeEach(() => {
		vi.useFakeTimers()
		axiosDelete.mockReset().mockResolvedValue({})
		axiosPost.mockReset().mockResolvedValue({})
	})

	afterEach(() => {
		vi.useRealTimers()
	})

	/**
	 * Click the reset button
	 *
	 * @param wrapper - The mounted component
	 */
	async function clickReset(wrapper: ReturnType<typeof mount>) {
		const button = wrapper.findAll('button').find((button) => button.text() === 'Reset primary color')!
		await button.trigger('click')
	}

	it('saves a picked color', async () => {
		const wrapper = mount(UserSectionPrimaryColor)

		wrapper.findComponent(NcColorPicker).vm.$emit('update:modelValue', '#00ff00')
		await vi.advanceTimersByTimeAsync(2000)

		expect(axiosPost).toHaveBeenCalledOnce()
		expect(axiosPost.mock.calls[0]![1]).toEqual({ configValue: '#00ff00' })
	})

	it('only deletes the preference on reset', async () => {
		const wrapper = mount(UserSectionPrimaryColor)

		await clickReset(wrapper)
		await vi.advanceTimersByTimeAsync(2000)

		expect(axiosDelete).toHaveBeenCalledOnce()
		expect(axiosPost).not.toHaveBeenCalled()
	})

	it('drops a pending color change on reset', async () => {
		const wrapper = mount(UserSectionPrimaryColor)

		wrapper.findComponent(NcColorPicker).vm.$emit('update:modelValue', '#00ff00')
		await vi.advanceTimersByTimeAsync(500)
		await clickReset(wrapper)
		await vi.advanceTimersByTimeAsync(2000)

		expect(axiosDelete).toHaveBeenCalledOnce()
		expect(axiosPost).not.toHaveBeenCalled()
	})
})
