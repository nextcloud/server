/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { SystemTag } from '../../helpers/systemTags.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import FileSystemTag from './FileSystemTag.vue'

/**
 * Create a user visible tag
 *
 * @param id - The tag id
 * @param displayName - The tag name
 */
function createTag(id: string, displayName: string): SystemTag {
	return { id, displayName, userVisible: true, userAssignable: true, canAssign: true }
}

// Both ids round to the same JavaScript number
const other = createTag('187654321098765440', 'Other')
const snowflake = createTag('187654321098765432', 'Snowflake')

vi.mock('../../helpers/systemTags.ts', () => ({
	fetchSystemTags: vi.fn(async () => [other, snowflake]),
}))

describe('FileSystemTag', () => {
	it('selects the stored tag by its exact id', async () => {
		const wrapper = mount(FileSystemTag, { props: { modelValue: snowflake.id } })
		await flushPromises()

		expect(wrapper.findComponent({ name: 'NcSelectTags' }).props('modelValue')).toEqual(snowflake)
	})

	it('stores the exact id of the selected tag', async () => {
		const wrapper = mount(FileSystemTag, { props: { modelValue: '' } })
		await flushPromises()

		wrapper.findComponent({ name: 'NcSelectTags' }).vm.$emit('update:modelValue', snowflake)
		wrapper.findComponent({ name: 'NcSelectTags' }).vm.$emit('update:modelValue', null)

		expect(wrapper.emitted('update:modelValue')).toEqual([[snowflake.id], ['']])
	})
})
