/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ActivityCard } from '../composables/useOperationCards.ts'

import { shallowMount } from '@vue/test-utils'
import { expect, test } from 'vitest'
import FileActivityRow from './FileActivityRow.vue'

const folder: ActivityCard = {
	id: 'one',
	name: 'album',
	icon: 'M0 0',
	reversible: true,
	label: 'Upload',
	active: false,
	createdAt: 0,
	upload: true,
	total: 3,
	done: 3,
	issues: 1,
	entries: [
		{ path: 'album/z.png', status: 'failed', error: 'storage offline' },
		{ path: 'album', folder: true, status: 'finished' },
		{ path: 'album/a.png', status: 'finished' },
	],
}

test('opens the upload tree, preserves each failure and folds a directory', async () => {
	const wrapper = shallowMount(FileActivityRow, { props: { card: folder } })
	await wrapper.get('.activity-row__summary').trigger('click')
	expect(wrapper.findAll('.activity-row__item bdi').map((w) => w.text())).toEqual(['album', 'a.png', 'z.png'])
	expect(wrapper.get('.activity-row__reason').text()).toBe('File operation failed')
	expect(wrapper.text()).not.toContain('storage offline')
	await wrapper.get('.activity-row__item button').trigger('click')
	expect(wrapper.findAll('.activity-row__item')).toHaveLength(1)
	wrapper.unmount()
})
