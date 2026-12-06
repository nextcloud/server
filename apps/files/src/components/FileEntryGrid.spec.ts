/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { File, Folder, Permission } from '@nextcloud/files'
import { createTestingPinia } from '@pinia/testing'
import { shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { nextTick, toRaw } from 'vue'
import FileEntryGrid from './FileEntryGrid.vue'
import { router } from '../router/router.ts'
import { useActiveStore } from '../store/active.ts'
import { useSelectionStore } from '../store/selection.ts'
import { useUserConfigStore } from '../store/userconfig.ts'

// useFileListWidth builds its ResizeObserver while the module is evaluated, so
// the stub has to exist before the import chain runs. jsdom-testing-mocks sets
// its observer up from a hook, which is already too late here.
vi.hoisted(() => {
	globalThis.ResizeObserver = class {
		observe() {}
		unobserve() {}
		disconnect() {}
	}
})

vi.mock('@nextcloud/auth')

const source = new File({
	id: 42,
	source: 'http://nextcloud.local/remote.php/dav/files/test/Deep/Nested/report.pdf',
	root: '/files/test',
	owner: 'test',
	mime: 'application/pdf',
	permissions: Permission.READ,
})

const nestedFolder = new Folder({
	id: 41,
	source: 'http://nextcloud.local/remote.php/dav/files/test/Deep/Nested',
	root: '/files/test',
	owner: 'test',
	permissions: Permission.READ,
})

describe('FileEntryGrid.vue', () => {
	beforeEach(async () => {
		await router.replace({ name: 'filelist', params: { view: 'files' } })
	})

	// The grid entry hands its `activeFolder` to the file actions, so a stale copy
	// makes opening a file navigate to whichever folder was active when the entry
	// was first rendered rather than the one the file lives in.
	test('follows the active folder after navigating', async () => {
		const wrapper = shallowMount(FileEntryGrid, {
			props: { source, nodes: [source] },
			global: {
				mocks: { t: (_: string, text: string) => text },
				plugins: [router, createTestingPinia({ createSpy: vi.fn })],
			},
		})
		const activeStore = useActiveStore()

		expect(toRaw(wrapper.vm.activeFolder)).not.toBe(nestedFolder)

		activeStore.activeFolder = nestedFolder
		await nextTick()

		// the store hands out a reactive proxy of the folder, so compare the raw object
		expect(toRaw(wrapper.vm.activeFolder)).toBe(nestedFolder)
	})

	test('highlights the selection instead of the active row', async () => {
		await router.replace({ name: 'filelist', params: { view: 'files', fileid: '41' } })
		const pinia = createTestingPinia({ createSpy: vi.fn })
		const entries = [nestedFolder, source]
		const wrappers = entries.map((node) => shallowMount(FileEntryGrid, {
			props: { source: node, nodes: entries },
			global: { mocks: { t: (_: string, text: string) => text }, plugins: [router, pinia] },
		}))

		try {
			expect(wrappers[0]!.classes()).not.toContain('files-list__row--active')
			useSelectionStore(pinia).selected = [source.source]
			await nextTick()

			expect(wrappers[0]!.classes()).not.toContain('files-list__row--active')
			expect(wrappers[1]!.classes()).toContain('files-list__row--active')
			expect(wrappers[1]!.classes()).toContain('files-list__row--single-selection')

			useSelectionStore(pinia).selected = entries.map((node) => node.source)
			await nextTick()

			for (const wrapper of wrappers) {
				expect(wrapper.classes()).toContain('files-list__row--active')
				expect(wrapper.classes()).not.toContain('files-list__row--single-selection')
			}
		} finally {
			wrappers.forEach((wrapper) => wrapper.unmount())
		}
	})

	test('uses the configured mouse mode', () => {
		const pinia = createTestingPinia({ createSpy: vi.fn })
		const wrapper = shallowMount(FileEntryGrid, {
			props: { source, nodes: [source] },
			global: { mocks: { t: (_: string, text: string) => text }, plugins: [router, pinia] },
		})
		const config = useUserConfigStore(pinia)
		const selection = useSelectionStore(pinia)
		const open = vi.spyOn(wrapper.vm, 'execDefaultAction').mockImplementation(() => {})
		const click = new MouseEvent('click', { button: 0, detail: 1, shiftKey: true })
		Object.defineProperty(click, 'pointerType', { value: 'mouse' })

		try {
			config.userConfig.select_on_click = false
			wrapper.vm.onEntryClick(click)
			expect(open).toHaveBeenCalledOnce()
			expect(selection.selectEntry).not.toHaveBeenCalled()

			config.userConfig.select_on_click = true
			wrapper.vm.onEntryClick(click)
			expect(open).toHaveBeenCalledOnce()
			expect(selection.selectEntry).toHaveBeenCalledWith([source], source.source, { range: true, additive: false })
		} finally {
			wrapper.unmount()
		}
	})

	test('shows a busy indicator and rejects item selection for a running server operation', async () => {
		const pinia = createTestingPinia({ createSpy: vi.fn })
		const wrapper = shallowMount(FileEntryGrid, {
			props: { source, nodes: [source] },
			router,
			pinia,
		})
		const selection = useSelectionStore(pinia)
		useUserConfigStore(pinia).userConfig.select_on_click = true
		const click = new MouseEvent('click', { button: 0, detail: 1 })
		Object.defineProperty(click, 'pointerType', { value: 'mouse' })
		try {
			selection.serverBusy = new Set([source.source])
			await nextTick()
			expect(wrapper.classes()).toContain('files-list__row--loading')
			expect(wrapper.findComponent({ name: 'FileEntryCheckbox' }).props('isLoading')).toBe(true)
			wrapper.vm.onEntryClick(click)
			expect(selection.selectEntry).not.toHaveBeenCalled()

			selection.serverBusy = new Set()
			await nextTick()
			expect(wrapper.classes()).not.toContain('files-list__row--loading')
			wrapper.vm.onEntryClick(click)
			expect(selection.selectEntry).toHaveBeenCalledOnce()
		} finally {
			wrapper.unmount()
		}
	})

	test('allows read-only navigation into a busy folder in either mouse mode', async () => {
		const pinia = createTestingPinia({ createSpy: vi.fn })
		const open = vi.fn()
		const wrapper = shallowMount(FileEntryGrid, {
			props: { source: nestedFolder, nodes: [nestedFolder] },
			computed: { defaultFileAction: () => ({ id: 'open-folder', exec: open }) },
			router,
			pinia,
		})
		const selection = useSelectionStore(pinia)
		const config = useUserConfigStore(pinia)
		const click = new MouseEvent('click', { button: 0, detail: 1 })
		const doubleClick = new MouseEvent('dblclick', { button: 0, detail: 2 })
		Object.defineProperty(click, 'pointerType', { value: 'mouse' })
		Object.defineProperty(doubleClick, 'pointerType', { value: 'mouse' })

		try {
			selection.serverBusy = new Set([nestedFolder.source])
			await nextTick()
			config.userConfig.select_on_click = false
			wrapper.vm.onEntryClick(click)
			expect(open).toHaveBeenCalledOnce()

			config.userConfig.select_on_click = true
			wrapper.vm.onEntryClick(click)
			expect(selection.selectEntry).not.toHaveBeenCalled()
			expect(open).toHaveBeenCalledOnce()
			wrapper.vm.onEntryDoubleClick(doubleClick)
			expect(open).toHaveBeenCalledTimes(2)
		} finally {
			wrapper.unmount()
		}
	})

	test('opens the selected grid entry with Enter and leaves multiple selections alone', () => {
		const pinia = createTestingPinia({ createSpy: vi.fn })
		const wrapper = shallowMount(FileEntryGrid, {
			props: { source, nodes: [nestedFolder, source] },
			router,
			pinia,
		})
		const selection = useSelectionStore(pinia)
		const open = vi.spyOn(wrapper.vm, 'openDefaultAction').mockImplementation(() => {})
		const pressEnter = () => document.body.dispatchEvent(new KeyboardEvent('keydown', {
			key: 'Enter',
			bubbles: true,
			cancelable: true,
		}))

		try {
			selection.selected = [source.source]
			expect(pressEnter()).toBe(false)
			expect(open).toHaveBeenCalledOnce()

			selection.selected = [nestedFolder.source, source.source]
			pressEnter()
			expect(open).toHaveBeenCalledOnce()
		} finally {
			wrapper.unmount()
		}
	})
})
