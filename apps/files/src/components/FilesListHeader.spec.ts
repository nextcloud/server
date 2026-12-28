/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFolder } from '@nextcloud/files'

import { Folder, View } from '@nextcloud/files'
import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import FilesListHeader from './FilesListHeader.vue'

describe('FilesListHeader', () => {
	it('retains the regular Files header initialization', async () => {
		const header = { id: 'test', order: 1, enabled: () => false, render: vi.fn(), updated: vi.fn() }
		const view = new View({ id: 'test', name: 'Test', icon: '<svg></svg>', getContents: vi.fn() })
		const folder = new Folder({ source: 'http://localhost/remote.php/dav/files/user/', root: '/files/user', owner: 'user' })
		const wrapper = mount(FilesListHeader, { props: { header, currentFolder: folder, currentView: view } })
		await flushPromises()
		expect(header.render).toHaveBeenCalledOnce()
		wrapper.unmount()
	})

	it('renders an initially enabled embedded header', async () => {
		const header = { id: 'test', order: 1, enabled: () => true, render: vi.fn(), updated: vi.fn() }
		const view = new View({ id: 'test', name: 'Test', icon: '<svg></svg>', getContents: vi.fn() })
		const folder = new Folder({ source: 'http://localhost/remote.php/dav/files/user/', root: '/files/user', owner: 'user' })
		const wrapper = mount(FilesListHeader, { props: { header, currentFolder: folder, currentView: view, deferRender: true } })
		await flushPromises()
		expect(header.render).toHaveBeenCalledOnce()
		wrapper.unmount()
	})

	it('defers an embedded header until it is enabled and renders it only once', async () => {
		const header = {
			id: 'test',
			order: 1,
			enabled: (folder: IFolder) => folder.path === '/enabled',
			render: vi.fn(),
			updated: vi.fn(),
		}
		const view = new View({ id: 'test', name: 'Test', icon: '<svg></svg>', getContents: vi.fn() })
		const folder = (path: string) => new Folder({ source: `http://localhost/remote.php/dav/files/user${path}`, root: '/files/user', owner: 'user' })
		const wrapper = mount(FilesListHeader, { props: { header, currentFolder: folder('/disabled'), currentView: view, deferRender: true } })
		await flushPromises()
		expect(header.render).not.toHaveBeenCalled()

		await wrapper.setProps({ currentFolder: folder('/enabled') })
		await flushPromises()
		expect(header.render).toHaveBeenCalledOnce()

		await wrapper.setProps({ currentFolder: folder('/disabled') })
		await wrapper.setProps({ currentFolder: folder('/enabled') })
		await flushPromises()
		expect(header.render).toHaveBeenCalledOnce()
		expect(header.updated).toHaveBeenCalled()
		wrapper.unmount()
	})
})
