/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { File, Permission } from '@nextcloud/files'
import { createTestingPinia } from '@pinia/testing'
import { shallowMount } from '@vue/test-utils'
import { describe, expect, test, vi } from 'vitest'
import { nextTick } from 'vue'
import FileEntryPreview from './FileEntryPreview.vue'

vi.mock('@nextcloud/auth')

function photo(id: number) {
	return new File({
		id,
		source: `http://nextcloud.local/remote.php/dav/files/test/photo-${id}.jpg`,
		root: '/files/test',
		owner: 'test',
		mime: 'image/jpeg',
		permissions: Permission.READ,
		attributes: { 'has-preview': true },
	})
}

function mountPreview() {
	return shallowMount(FileEntryPreview, {
		props: { source: photo(42) },
		global: {
			mocks: { t: (_: string, text: string) => text },
			plugins: [createTestingPinia({ createSpy: vi.fn })],
		},
	})
}

describe('FileEntryPreview.vue', () => {
	// Resetting cancels the pending request by clearing `src`, which makes the
	// browser fire `error`. That must not hide the preview, also when the event
	// arrives after the image element was already replaced for another file.
	test('keeps the preview when the error comes from a reset', async () => {
		const wrapper = mountPreview()
		const img = wrapper.find('img').element as HTMLImageElement

		wrapper.vm.reset()
		img.dispatchEvent(new Event('error'))
		await nextTick()

		expect(wrapper.find('img').exists()).toBe(true)
	})

	test('keeps the new preview when a recycled row switches to another file', async () => {
		const wrapper = mountPreview()
		const oldImg = wrapper.find('img').element as HTMLImageElement

		wrapper.vm.reset()
		await wrapper.setProps({ source: photo(43) })
		expect(wrapper.find('img').element).not.toBe(oldImg)
		oldImg.dispatchEvent(new Event('error'))
		await nextTick()

		expect(wrapper.find('img').exists()).toBe(true)
	})

	test('hides the preview when loading it fails', async () => {
		const wrapper = mountPreview()

		await wrapper.find('img').trigger('error')

		expect(wrapper.find('img').exists()).toBe(false)
	})
})
