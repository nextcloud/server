/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFolder, NewMenuEntry } from '@nextcloud/files'
import type * as Files from '@nextcloud/files'

import { Folder } from '@nextcloud/files'
import { flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { registerTemplateEntries } from './newFromTemplate.ts'

const mocks = vi.hoisted(() => ({
	entries: [] as NewMenuEntry[],
	openedParents: [] as IFolder[],
}))

vi.mock('@nextcloud/files', async (importOriginal) => ({
	...await importOriginal<typeof Files>(),
	addNewFileMenuEntry: (entry: NewMenuEntry) => mocks.entries.push(entry),
}))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: () => [{ app: 'test', label: 'Document', extension: '.md', iconSvgInline: '' }],
}))
vi.mock('@nextcloud/sharing/public', () => ({ isPublicShare: () => false }))
vi.mock('../utils/newNodeDialog.ts', () => ({
	newNodeName: async () => {
		await flushPromises()
		return 'document.md'
	},
}))
vi.mock('../views/TemplatePicker.vue', async () => {
	const { defineComponent } = await import('vue')
	return {
		__esModule: true,
		default: defineComponent({
			props: ['parent'],
			setup(props, { expose }) {
				expose({ open: () => mocks.openedParents.push(props.parent) })
				return () => null
			},
		}),
	}
})

describe('template menu', () => {
	it('uses the current parent when the picker is reused', async () => {
		registerTemplateEntries()
		const first = new Folder({ source: 'http://localhost/remote.php/dav/files/user/first', root: '/files/user', owner: 'user' })
		const second = new Folder({ source: 'http://localhost/remote.php/dav/files/user/second', root: '/files/user', owner: 'user' })
		await mocks.entries[0].handler(first, [])
		await mocks.entries[0].handler(second, [])
		expect(mocks.openedParents).toEqual([first, second])
	})
})
