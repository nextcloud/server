/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const post = vi.hoisted(() => vi.fn())
vi.mock('@nextcloud/axios', () => ({
	default: { post },
	isAxiosError: (e: { response?: unknown }) => !!e?.response,
}))

const showSuccess = vi.hoisted(() => vi.fn())
vi.mock('@nextcloud/dialogs', () => ({ showSuccess }))

import PasswordSection from './PasswordSection.vue'

/**
 * Open the row and submit the given password in the current step
 *
 * @param wrapper The mounted section
 * @param value The password to type
 */
async function submitStep(wrapper: ReturnType<typeof mount>, value: string) {
	const input = wrapper.get('input[type="password"]')
	await input.setValue(value)
	await input.trigger('keydown', { key: 'Enter' })
	await flushPromises()
}

describe('PasswordSection', () => {
	beforeEach(() => {
		post.mockReset()
		showSuccess.mockReset()
	})

	it('stays on the current password step when it is wrong', async () => {
		post.mockRejectedValueOnce({ response: { status: 403 } })
		const wrapper = mount(PasswordSection, { attachTo: document.body })
		await wrapper.get('button').trigger('click')
		await flushPromises()

		await submitStep(wrapper, 'wrong')

		const input = wrapper.get('input[type="password"]').element as HTMLInputElement
		expect(input.validationMessage).toBe('Wrong password')
		expect(wrapper.text()).not.toContain('New password')
		expect(post).toHaveBeenCalledTimes(1)
		wrapper.unmount()
	})

	it('checks the current password, then sends both to change it', async () => {
		post
			.mockResolvedValueOnce({ data: {} })
			.mockResolvedValueOnce({ data: { status: 'success', data: { message: 'Saved' } } })
		const wrapper = mount(PasswordSection, { attachTo: document.body })
		await wrapper.get('button').trigger('click')
		await flushPromises()

		await submitStep(wrapper, 'old-secret')
		expect(post).toHaveBeenLastCalledWith(expect.stringContaining('/login/confirm'), { password: 'old-secret' })
		expect(wrapper.text()).toContain('New password')

		await submitStep(wrapper, 'new-secret')
		expect(post).toHaveBeenLastCalledWith(expect.stringContaining('/settings/personal/changepassword'), {
			oldpassword: 'old-secret',
			newpassword: 'new-secret',
		})
		expect(showSuccess).toHaveBeenCalledWith('Saved')
		expect(wrapper.find('input[type="password"]').exists()).toBe(false)
		wrapper.unmount()
	})

	it('shows a rejected new password in the field', async () => {
		post
			.mockResolvedValueOnce({ data: {} })
			.mockResolvedValueOnce({ data: { status: 'error', data: { message: 'Password is too short' } } })
		const wrapper = mount(PasswordSection, { attachTo: document.body })
		await wrapper.get('button').trigger('click')
		await flushPromises()

		await submitStep(wrapper, 'old-secret')
		await submitStep(wrapper, 'x')

		const input = wrapper.get('input[type="password"]').element as HTMLInputElement
		expect(input.validationMessage).toBe('Password is too short')
		expect(showSuccess).not.toHaveBeenCalled()
		wrapper.unmount()
	})

	it('shows a generic error when the current password check fails for another reason', async () => {
		post.mockRejectedValueOnce({ response: { status: 500 } })
		const wrapper = mount(PasswordSection, { attachTo: document.body })
		await wrapper.get('button').trigger('click')
		await flushPromises()

		await submitStep(wrapper, 'old-secret')

		const input = wrapper.get('input[type="password"]').element as HTMLInputElement
		expect(input.validationMessage).toBe('Unable to change personal password')
		expect(wrapper.text()).toContain('Current password')
		wrapper.unmount()
	})

	it('stays on the new password step when the change request fails', async () => {
		post
			.mockResolvedValueOnce({ data: {} })
			.mockRejectedValueOnce(new Error('Network Error'))
		const wrapper = mount(PasswordSection, { attachTo: document.body })
		await wrapper.get('button').trigger('click')
		await flushPromises()

		await submitStep(wrapper, 'old-secret')
		await submitStep(wrapper, 'new-secret')

		const input = wrapper.get('input[type="password"]').element as HTMLInputElement
		expect(input.validationMessage).toBe('Unable to change personal password')
		expect(wrapper.text()).toContain('New password')
		expect(showSuccess).not.toHaveBeenCalled()
		wrapper.unmount()
	})

	it('starts over at the current password after cancelling', async () => {
		post.mockResolvedValueOnce({ data: {} })
		const wrapper = mount(PasswordSection, { attachTo: document.body })
		await wrapper.get('button').trigger('click')
		await flushPromises()
		await submitStep(wrapper, 'old-secret')
		expect(wrapper.text()).toContain('New password')

		await wrapper.get('input[type="password"]').trigger('keydown', { key: 'Escape' })
		await flushPromises()
		expect(wrapper.find('input[type="password"]').exists()).toBe(false)

		await wrapper.get('button').trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('Current password')
		wrapper.unmount()
	})
})
