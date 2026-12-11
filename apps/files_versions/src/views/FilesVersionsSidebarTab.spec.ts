/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

const versionsApi = vi.hoisted(() => ({
	fetchNode: vi.fn(async (node) => node),
	fetchVersions: vi.fn(async () => [{ mtime: 1, fileVersion: '1', label: '', basename: 'notes.md' }]),
	deleteVersion: vi.fn(),
	restoreVersion: vi.fn(),
	setVersionLabel: vi.fn(),
	versionToNode: vi.fn(),
}))

const viewer = vi.hoisted(() => ({
	canCompare: vi.fn(() => true),
	canView: vi.fn(() => true),
	getViewer: vi.fn(),
}))
vi.mock('@nextcloud/viewer', () => viewer)
const eventBus = vi.hoisted(() => ({ emit: vi.fn() }))
vi.mock('@nextcloud/event-bus', async (importOriginal) => ({ ...await importOriginal<object>(), ...eventBus }))
// On a phone there is no room for two versions side by side
vi.mock('@nextcloud/vue/composables/useIsMobile', async () => {
	const { ref } = await import('vue')
	return { useIsMobile: () => ref(false) }
})

vi.mock('../utils/versions.ts', () => versionsApi)

// The list renders its rows in a slot only once it has measured itself:
// render them all here, the entries are what is tested
vi.mock('../components/VirtualScrolling.vue', () => ({
	default: defineComponent({
		props: ['sections', 'headerHeight'],
		setup(props, { slots }) {
			return () => h('div', slots.default?.({ visibleSections: props.sections }))
		},
	}),
}))

vi.mock('../components/VersionEntry.vue', () => ({
	default: defineComponent({
		name: 'VersionEntry',
		props: ['canView', 'canCompare', 'loadPreview', 'version', 'node', 'isCurrent', 'isFirstVersion'],
		setup: () => () => h('li'),
	}),
}))

import FilesVersionsSidebarTab from './FilesVersionsSidebarTab.vue'

/**
 * Show the versions tab of a markdown file.
 */
async function mountTab() {
	const node = { id: 1, fileid: 1, mime: 'text/markdown', mtime: new Date(2000), basename: 'notes.md', attributes: { etag: 'abc' } }
	const wrapper = mount(FilesVersionsSidebarTab, { props: { active: true, node } as never })
	await flushPromises()
	return { wrapper, node }
}

beforeEach(() => vi.clearAllMocks())

describe('comparing two versions', () => {
	// It used to be offered for pictures only, until the viewer could say
	// which of its handlers compare: Text does, and is not a picture
	it('is offered where the viewer says it is worth it', async () => {
		viewer.canCompare.mockReturnValue(true)
		const { wrapper, node } = await mountTab()

		expect(viewer.canCompare).toHaveBeenCalledWith(node)
		expect(wrapper.findComponent({ name: 'VersionEntry' }).props('canCompare')).toBe(true)
	})

	it('is not offered where the viewer says it is not', async () => {
		viewer.canCompare.mockReturnValue(false)
		const { wrapper } = await mountTab()

		expect(wrapper.findComponent({ name: 'VersionEntry' }).props('canCompare')).toBe(false)
	})
})

describe('a file changed on the server after the file list was loaded', () => {
	it('updates the node, so the right version is shown as the current one', async () => {
		const currentNode = { id: 1, fileid: 1, mime: 'text/markdown', mtime: new Date(3000), basename: 'notes.md', attributes: { etag: 'def' } }
		versionsApi.fetchNode.mockResolvedValueOnce(currentNode)
		await mountTab()

		expect(eventBus.emit).toHaveBeenCalledWith('files:node:updated', currentNode)
	})

	it('shows the versions of the file as it is now', async () => {
		const currentNode = { id: 1, fileid: 1, mime: 'text/markdown', mtime: new Date(3000), basename: 'notes.md', attributes: { etag: 'def' } }
		const currentVersions = [{ mtime: 3000, fileVersion: '3000', label: '', basename: 'notes.md' }]
		versionsApi.fetchNode.mockResolvedValueOnce(currentNode)
		versionsApi.fetchVersions
			.mockResolvedValueOnce([{ mtime: 2000, fileVersion: '2000', label: '', basename: 'notes.md' }])
			.mockResolvedValueOnce(currentVersions)
		const { wrapper } = await mountTab()

		expect(versionsApi.fetchVersions).toHaveBeenLastCalledWith(currentNode)
		expect(wrapper.findAllComponents({ name: 'VersionEntry' }).map((entry) => entry.props('version'))).toEqual(currentVersions)
	})

	it('leaves a node alone that is up to date', async () => {
		await mountTab()

		expect(versionsApi.fetchNode).toHaveBeenCalled()
		expect(eventBus.emit).not.toHaveBeenCalled()
	})

	it('still shows the versions when the file cannot be checked', async () => {
		versionsApi.fetchNode.mockRejectedValueOnce(new Error('offline'))
		const { wrapper } = await mountTab()

		expect(eventBus.emit).not.toHaveBeenCalled()
		expect(wrapper.findComponent({ name: 'VersionEntry' }).exists()).toBe(true)
	})
})
