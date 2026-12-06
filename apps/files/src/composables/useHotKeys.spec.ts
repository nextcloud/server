/*
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { View } from '@nextcloud/files'
import type * as vueRouter from 'vue-router'
import type { RouteLocation } from 'vue-router'

import axios from '@nextcloud/axios'
import { File, Folder, Permission, registerFileAction } from '@nextcloud/files'
import { enableAutoUnmount, mount } from '@vue/test-utils'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import { action as deleteAction } from '../actions/deleteAction.ts'
import { useActiveStore } from '../store/active.ts'
import { useFilesStore } from '../store/files.ts'
import { pinia } from '../store/index.ts'
import { useSelectionStore } from '../store/selection.ts'
import { useUserConfigStore } from '../store/userconfig.ts'
import { filesPreviewStateKey } from '../utils/fileUtils.ts'
import { useHotKeys } from './useHotKeys.ts'

// this is the mocked current route
const route = vi.hoisted(() => ({
	name: 'test',
	params: {
		fileId: 123,
	},
	query: {
		openfile: 'false',
		dir: '/parent/dir',
	},
}))

// mocked router
const router = vi.hoisted(() => ({
	push: vi.fn<(route: RouteLocation) => void>(),
	back: vi.fn(),
}))

vi.mock('../actions/sidebarAction.ts', { spy: true })
vi.mock('../actions/deleteAction.ts', { spy: true })
vi.mock('../actions/favoriteAction.ts', { spy: true })
vi.mock('../actions/renameAction.ts', { spy: true })

vi.mock('vue-router', async (importOriginal) => ({
	...await importOriginal<typeof vueRouter>(),
	useRoute: vi.fn(() => route),
	useRouter: vi.fn(() => router),
}))

let file: File
let folder: Folder
const view = {
	id: 'files',
	name: 'Files',
} as View

const TestComponent = defineComponent({
	name: 'test',
	setup() {
		useHotKeys()
	},
	template: '<div />',
})

beforeAll(() => {
	// @ts-expect-error mocking for tests
	window.OCP ??= {}
	// @ts-expect-error mocking for tests
	window.OCP.Files ??= {}
	// @ts-expect-error mocking for tests
	window.OCP.Files.Router ??= {
		...router,
		goToRoute: vi.fn(),
	}
	registerFileAction(deleteAction)
})

describe('HotKeysService testing', () => {
	const activeStore = useActiveStore(pinia)

	let initialState: HTMLInputElement

	enableAutoUnmount(afterEach)

	afterEach(() => {
		document.body.removeChild(initialState)
	})

	beforeEach(() => {
		// Make sure the router is reset before each test
		router.push.mockClear()

		// Make sure the action spies are reset before each test
		// (mocks are not cleared automatically with the vitest version used here)
		vi.mocked(deleteAction.exec).mockClear().mockResolvedValue(null)
		vi.mocked(deleteAction.execBatch!).mockClear()
		useSelectionStore(pinia).reset()
		vi.mocked(deleteAction.enabled!).mockClear()

		// Make sure the file is reset before each test
		file = new File({
			id: 2,
			source: 'https://cloud.domain.com/remote.php/dav/files/admin/archive.zip',
			root: '/files/admin',
			owner: 'admin',
			mime: 'application/zip',
			permissions: Permission.ALL,
		})

		const root = new Folder({
			id: 1,
			source: 'https://cloud.domain.com/remote.php/dav/files/admin/',
			root: '/files/admin',
			owner: 'admin',
			permissions: Permission.CREATE,
		})

		const files = useFilesStore(pinia)
		files.setRoot({ service: 'files', root })
		folder = new Folder({
			id: 3,
			source: 'https://cloud.domain.com/remote.php/dav/files/admin/archive',
			root: '/files/admin',
			owner: 'admin',
			permissions: Permission.ALL,
		})
		files.updateNodes([file, folder])

		// Setting the view first as it reset the active node
		activeStore.activeView = view
		activeStore.isFolderNavigating = false
		activeStore.activeNode = folder
		activeStore.activeFolder = root

		// @ts-expect-error mocking for tests
		window.OCA = { Files: { _sidebar: () => ({ open() {} }) } }
		initialState = document.createElement('input')
		initialState.setAttribute('type', 'hidden')
		initialState.setAttribute('id', 'initial-state-files_trashbin-config')
		initialState.setAttribute('value', btoa(JSON.stringify({
			allow_delete: true,
		})))
		document.body.appendChild(initialState)

		mount(TestComponent)
	})

	it('does not delete a checked item while its folder is still visible during navigation', () => {
		useSelectionStore(pinia).set([file.source])
		activeStore.isFolderNavigating = true

		window.document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete', bubbles: true }))

		expect(deleteAction.exec).not.toHaveBeenCalled()
		expect(deleteAction.enabled).not.toHaveBeenCalled()
	})

	it('uses the visibly selected ZIP instead of the active folder', () => {
		useSelectionStore(pinia).set([file.source])

		dispatchEvent({ key: 'Delete' })

		expect(deleteAction.exec).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
			nodes: [file],
			trigger: 'hotkey',
		}))
	})

	it('deletes the selection when there is no active row', () => {
		activeStore.activeNode = undefined
		useSelectionStore(pinia).set([file.source])

		dispatchEvent({ key: 'Delete' })

		expect(deleteAction.exec).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ nodes: [file] }))
	})

	it('does not delete an active but unselected folder', () => {
		dispatchEvent({ key: 'Delete' })

		expect(deleteAction.exec).not.toHaveBeenCalled()
		expect(deleteAction.execBatch).not.toHaveBeenCalled()
	})

	it('passes the full selection to the batch action', () => {
		useSelectionStore(pinia).set([file.source, folder.source])
		vi.mocked(deleteAction.execBatch!).mockResolvedValueOnce([null, null])

		dispatchEvent({ key: 'Delete' })

		expect(deleteAction.exec).not.toHaveBeenCalled()
		expect(deleteAction.execBatch).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
			nodes: [file, folder],
			trigger: 'hotkey',
		}))
	})

	it('handles Delete on a focused checkbox without intercepting text editing', () => {
		useSelectionStore(pinia).set([file.source])
		const input = document.createElement('input')
		document.body.appendChild(input)

		try {
			const textDelete = new KeyboardEvent('keydown', { key: 'Delete', bubbles: true, cancelable: true })
			input.dispatchEvent(textDelete)
			expect(textDelete.defaultPrevented).toBe(false)
			expect(deleteAction.exec).not.toHaveBeenCalled()

			input.type = 'checkbox'
			input.focus()
			input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete', bubbles: true }))
			expect(deleteAction.exec).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ nodes: [file] }))
		} finally {
			input.remove()
		}
	})

	it.each(['ctrlKey', 'altKey', 'shiftKey', 'metaKey'])('does not handle Delete with %s', (modifier) => {
		useSelectionStore(pinia).set([file.source])

		dispatchEvent({ key: 'Delete', [modifier]: true })

		expect(deleteAction.exec).not.toHaveBeenCalled()
	})

	// actions implemented by the composable

	it('Pressing alt+up should go to parent directory', () => {
		expect(router.push).toHaveBeenCalledTimes(0)
		dispatchEvent({ key: 'ArrowUp', code: 'ArrowUp', altKey: true })

		expect(router.push).toHaveBeenCalledOnce()
		expect(router.push.mock.calls[0][0].query?.dir).toBe('/parent')
	})

	it('uses Backspace to open the parent folder', () => {
		dispatchEvent({ key: 'Backspace', code: 'Backspace' })

		expect(router.push).toHaveBeenCalledOnce()
		expect(router.push.mock.calls[0][0].query?.dir).toBe('/parent')
	})

	it('uses Backspace to close a file preview opened from Files', () => {
		const previousState = window.history.state
		const viewer = document.createElement('div')
		const editor = document.createElement('textarea')
		viewer.id = 'viewer'
		viewer.appendChild(editor)
		document.body.appendChild(viewer)
		route.query.openfile = 'true'
		window.history.replaceState({ [filesPreviewStateKey]: true }, '')

		try {
			editor.dispatchEvent(new KeyboardEvent('keydown', { key: 'Backspace', bubbles: true }))
			expect(router.back).not.toHaveBeenCalled()

			viewer.dispatchEvent(new KeyboardEvent('keydown', { key: 'Backspace', bubbles: true }))
			expect(router.back).toHaveBeenCalledOnce()
			expect(router.push).not.toHaveBeenCalled()
		} finally {
			route.query.openfile = 'false'
			window.history.replaceState(previousState, '')
			viewer.remove()
		}
	})

	it('Pressing v should toggle grid view', async () => {
		vi.spyOn(axios, 'put').mockImplementationOnce(() => Promise.resolve())

		const userConfigStore = useUserConfigStore(pinia)
		userConfigStore.userConfig.grid_view = false
		expect(userConfigStore.userConfig.grid_view).toBe(false)

		dispatchEvent({ key: 'v', code: 'KeyV' })
		expect(userConfigStore.userConfig.grid_view).toBe(true)
	})

	it.each([
		['ctrlKey'],
		['altKey'],
		['shiftKey'],
		['metaKey'],
	])('Pressing v with modifier key %s should not toggle grid view', async (modifier: string) => {
		vi.spyOn(axios, 'put').mockImplementationOnce(() => Promise.resolve())

		const userConfigStore = useUserConfigStore(pinia)
		userConfigStore.userConfig.grid_view = false
		expect(userConfigStore.userConfig.grid_view).toBe(false)

		dispatchEvent(new KeyboardEvent('keydown', { key: 'v', code: 'KeyV', [modifier]: true }))

		await nextTick()

		expect(userConfigStore.userConfig.grid_view).toBe(false)
	})
})

/**
 * Helper to dispatch the correct event.
 *
 * @param init - KeyboardEvent options
 */
function dispatchEvent(init: KeyboardEventInit) {
	document.body.dispatchEvent(new KeyboardEvent('keydown', { ...init, bubbles: true }))
}
