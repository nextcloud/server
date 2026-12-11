/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

const versionsApi = vi.hoisted(() => ({
	fetchVersions: vi.fn(),
	deleteVersion: vi.fn(),
	restoreVersion: vi.fn(),
	setVersionLabel: vi.fn(),
	versionToNode: vi.fn(),
}))
vi.mock('../utils/versions.ts', () => versionsApi)

const webdav = vi.hoisted(() => ({ fetchNode: vi.fn() }))
vi.mock('~/apps/files/src/services/WebdavClient.ts', () => webdav)

const eventBus = vi.hoisted(() => ({ emit: vi.fn() }))
vi.mock('@nextcloud/event-bus', async (importOriginal) => ({ ...await importOriginal<object>(), ...eventBus }))

const viewer = vi.hoisted(() => ({
	canCompare: vi.fn(() => true),
	canView: vi.fn(() => true),
	getViewer: vi.fn(),
}))
vi.mock('@nextcloud/viewer', () => viewer)
// On a phone there is no room for two versions side by side
vi.mock('@nextcloud/vue/composables/useIsMobile', async () => {
	const { ref } = await import('vue')
	return { useIsMobile: () => ref(false) }
})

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
 * Create a markdown file node as the files app holds it.
 *
 * @param data - What differs from the default node
 */
function createNode(data: Record<string, unknown> = {}) {
	return { id: 1, fileid: 1, path: '/notes.md', mime: 'text/markdown', mtime: new Date(2000), basename: 'notes.md', attributes: { etag: 'abc' }, ...data }
}

/**
 * Create a version of the markdown file.
 *
 * @param mtime - When the version was made
 */
function createVersion(mtime: number) {
	return { mtime, fileVersion: String(mtime), label: '', basename: 'notes.md' }
}

/**
 * Show the versions tab of a file.
 *
 * @param node - The node the tab is shown for
 */
async function mountTab(node = createNode()) {
	const wrapper = mount(FilesVersionsSidebarTab, { props: { active: true, node } as never })
	await flushPromises()
	return { wrapper, node }
}

/**
 * Get the mtime of every version shown, and whether it is shown as the current one.
 *
 * @param wrapper - The mounted tab
 */
function shownVersions(wrapper: Awaited<ReturnType<typeof mountTab>>['wrapper']) {
	return wrapper.findAllComponents({ name: 'VersionEntry' })
		.map((entry) => ({ mtime: entry.props('version').mtime, isCurrent: entry.props('isCurrent') }))
}

beforeEach(() => {
	vi.clearAllMocks()
	webdav.fetchNode.mockResolvedValue(createNode())
	versionsApi.fetchVersions.mockResolvedValue([createVersion(2000), createVersion(1000)])
})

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

describe('the current version', () => {
	it('is the one of the node when it is up to date', async () => {
		const { wrapper, node } = await mountTab()

		expect(versionsApi.fetchVersions).toHaveBeenCalledWith(node)
		expect(shownVersions(wrapper)).toEqual([{ mtime: 2000, isCurrent: true }, { mtime: 1000, isCurrent: false }])
		expect(eventBus.emit).not.toHaveBeenCalled()
	})

	it('is the one on the server when the file changed after the file list was loaded', async () => {
		const serverNode = createNode({ mtime: new Date(3000), attributes: { etag: 'def' } })
		webdav.fetchNode.mockResolvedValue(serverNode)
		versionsApi.fetchVersions.mockResolvedValue([createVersion(2000), createVersion(3000)])
		const { wrapper } = await mountTab()

		expect(versionsApi.fetchVersions).toHaveBeenCalledWith(serverNode)
		expect(shownVersions(wrapper)).toEqual([{ mtime: 3000, isCurrent: true }, { mtime: 2000, isCurrent: false }])
		expect(eventBus.emit).toHaveBeenCalledWith('files:node:updated', serverNode)
	})

	// The sharing views build their nodes from share data, with the share
	// time as mtime when it is newer and without an etag
	it('is the one on the server for a node of the sharing views, which is left as it is', async () => {
		const shareNode = createNode({ mtime: new Date(5000), attributes: { 'share-id': 7 } })
		const { wrapper } = await mountTab(shareNode)

		expect(shownVersions(wrapper)).toEqual([{ mtime: 2000, isCurrent: true }, { mtime: 1000, isCurrent: false }])
		expect(eventBus.emit).not.toHaveBeenCalled()
	})

	it('is the one of the node when the file cannot be checked', async () => {
		webdav.fetchNode.mockRejectedValue(new Error('offline'))
		const { wrapper, node } = await mountTab()

		expect(versionsApi.fetchVersions).toHaveBeenCalledWith(node)
		expect(shownVersions(wrapper)).toEqual([{ mtime: 2000, isCurrent: true }, { mtime: 1000, isCurrent: false }])
	})
})

it('shows the versions of the file shown last when the file changes quickly', async () => {
	let resolveFirst: (versions: unknown) => void = () => {}
	versionsApi.fetchVersions.mockReturnValueOnce(new Promise((resolve) => {
		resolveFirst = resolve
	}))
	const { wrapper } = await mountTab()

	const otherNode = createNode({ id: 2, fileid: 2, path: '/other.md', mtime: new Date(4000) })
	webdav.fetchNode.mockResolvedValue(otherNode)
	versionsApi.fetchVersions.mockResolvedValue([createVersion(4000)])
	await wrapper.setProps({ node: otherNode } as never)
	await flushPromises()
	resolveFirst([createVersion(2000)])
	await flushPromises()

	expect(shownVersions(wrapper)).toEqual([{ mtime: 4000, isCurrent: true }])
})
