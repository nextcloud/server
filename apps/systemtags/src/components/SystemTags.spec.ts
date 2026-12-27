/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import SystemTags from './SystemTags.vue'

const showError = vi.fn()
const loadState = vi.fn()
const createTagForFile = vi.fn()

vi.mock('@nextcloud/dialogs', () => ({ showError: (...args: unknown[]) => showError(...args) }))
vi.mock('@nextcloud/event-bus', () => ({ emit: vi.fn(), subscribe: vi.fn() }))
vi.mock('@nextcloud/files', () => ({ getSidebar: () => ({ node: { path: '/file.txt' } }) }))
vi.mock('@nextcloud/initial-state', () => ({ loadState: (...args: unknown[]) => loadState(...args) }))
vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => ({ default: { template: '<span />' } }))
vi.mock('@nextcloud/vue/components/NcSelectTags', () => ({
	default: {
		name: 'NcSelectTags',
		props: ['loading', 'modelValue', 'options'],
		emits: ['option:created'],
		template: '<div />',
	},
}))
vi.mock('../logger.ts', () => ({ default: { error: vi.fn() } }))
vi.mock('../services/api.ts', () => ({
	fetchLastUsedTagIds: vi.fn().mockResolvedValue([]),
	fetchTags: vi.fn().mockResolvedValue([]),
}))
vi.mock('../services/davClient.ts', () => ({ fetchNode: vi.fn().mockResolvedValue(null) }))
vi.mock('../services/files.ts', () => ({
	createTagForFile: (...args: unknown[]) => createTagForFile(...args),
	deleteTagForFile: vi.fn(),
	fetchTagsForFile: vi.fn().mockResolvedValue([]),
	setTagForFile: vi.fn(),
}))

const newTag = {
	displayName: 'new tag',
	userVisible: true,
	userAssignable: true,
	canAssign: true,
}

async function mountAndCreate() {
	const component = mount(SystemTags, { props: { fileId: 1 } })
	await flushPromises()
	const select = component.findComponent({ name: 'NcSelectTags' })
	await select.vm.$emit('option:created', newTag)
	await flushPromises()
	return { component, select }
}

describe('SystemTags', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	it('shows the admin-only message and clears loading when creation is restricted', async () => {
		createTagForFile.mockRejectedValue(new Error('forbidden'))
		loadState.mockImplementation((app: string, _key: string, fallback: unknown) => app === 'systemtags' ? true : fallback)

		const { select } = await mountAndCreate()

		expect(loadState).toHaveBeenCalledWith('systemtags', 'restrictSystemTagsCreationToAdmin', false)
		expect(showError).toHaveBeenCalledWith('System admin disabled tag creation. You can only use existing ones.')
		expect(select.props('loading')).toBe(false)
	})

	it('shows the generic message and clears loading when creation is not restricted', async () => {
		createTagForFile.mockRejectedValue(new Error('server error'))
		loadState.mockReturnValue(false)

		const { select } = await mountAndCreate()

		expect(showError).toHaveBeenCalledWith('Failed to create tag')
		expect(select.props('loading')).toBe(false)
	})

	it('creates and selects the tag when creation is allowed', async () => {
		createTagForFile.mockResolvedValue('42')

		const { select } = await mountAndCreate()

		expect(showError).not.toHaveBeenCalled()
		expect(select.props('modelValue')).toEqual([{ ...newTag, id: '42' }])
		expect(select.props('loading')).toBe(false)
	})
})
