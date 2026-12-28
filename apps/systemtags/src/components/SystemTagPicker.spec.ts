/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { VueWrapper } from '@vue/test-utils'
import type { INode } from '@nextcloud/files'
import type { TagWithId } from '../types.ts'

import { showError } from '@nextcloud/dialogs'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fetchTags, updateTag } from '../services/api.ts'
import SystemTagPicker from './SystemTagPicker.vue'

const mocks = vi.hoisted(() => ({
	getCurrentUser: vi.fn(() => ({ uid: 'admin', isAdmin: true })),
	loadState: vi.fn(() => false),
}))

vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: mocks.getCurrentUser,
}))

vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
}))

vi.mock('@nextcloud/initial-state', () => ({
	loadState: mocks.loadState,
}))

vi.mock('@nextcloud/event-bus', () => ({
	emit: vi.fn(),
}))

vi.mock('../services/api.ts', () => ({
	createTag: vi.fn(),
	fetchTag: vi.fn(),
	fetchTags: vi.fn(),
	getTagObjects: vi.fn(),
	setTagObjects: vi.fn(),
	updateTag: vi.fn(),
}))

const tags: TagWithId[] = [{
	id: '1',
	displayName: 'tag 1',
	userVisible: true,
	userAssignable: true,
	canAssign: true,
	etag: 'abc',
	color: 'ff0000',
}]

const nodes = [{ attributes: {} } as unknown as INode]

describe('SystemTagPicker color picker', () => {
	let component: VueWrapper

	beforeEach(() => {
		vi.clearAllMocks()
		tags[0].color = 'ff0000'
		vi.mocked(fetchTags).mockResolvedValue(tags)
		mocks.loadState.mockReturnValue(false)
	})

	afterEach(() => {
		component?.unmount()
		vi.useRealTimers()
	})

	async function mountPicker(isAdmin: boolean) {
		mocks.getCurrentUser.mockReturnValue({ uid: isAdmin ? 'admin' : 'bob', isAdmin })
		// NcDialog must render slots; shallowMount would otherwise hide the tag list.
		component = shallowMount(SystemTagPicker, {
			props: { nodes },
			global: {
				stubs: {
					NcDialog: {
						name: 'NcDialog',
						template: '<div><slot /><slot name="actions" /></div>',
					},
				},
			},
		})
		await flushPromises()
		return component
	}

	it('hides the color picker from non-admin users', async () => {
		await mountPicker(false)

		expect(component.findComponent({ name: 'NcColorPicker' }).exists()).toBe(false)
	})

	it('shows the color picker to admins', async () => {
		await mountPicker(true)

		expect(component.findComponent({ name: 'NcColorPicker' }).exists()).toBe(true)
	})

	it('restores the old color and shows an error when the update fails', async () => {
		vi.mocked(updateTag).mockRejectedValue(new Error('Failed to update tag'))
		await mountPicker(true)

		const picker = component.findComponent({ name: 'NcColorPicker' })
		expect(picker.exists()).toBe(true)

		vi.useFakeTimers()
		picker.vm.$emit('submit', '#00ff00')
		expect(tags[0].color).toBe('00ff00')

		await vi.advanceTimersByTimeAsync(500)
		await flushPromises()

		expect(updateTag).toHaveBeenCalledTimes(1)
		expect(tags[0].color).toBe('ff0000')
		expect(showError).toHaveBeenCalledWith('Failed to update tag')
	})

	it('keeps the new color when the update succeeds', async () => {
		vi.mocked(updateTag).mockResolvedValue(undefined)
		await mountPicker(true)

		const picker = component.findComponent({ name: 'NcColorPicker' })

		vi.useFakeTimers()
		picker.vm.$emit('submit', '#00ff00')

		await vi.advanceTimersByTimeAsync(500)
		await flushPromises()

		expect(updateTag).toHaveBeenCalledTimes(1)
		expect(tags[0].color).toBe('00ff00')
		expect(showError).not.toHaveBeenCalled()
	})
})
