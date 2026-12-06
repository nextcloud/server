/**
 * SPDX-FileCopyrightText: Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { Permission } from '@nextcloud/files'
import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, expect, test, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { isCutSource, useFileClipboard } from './useFileClipboard.ts'
import { handleCopyMoveNodesTo } from '../actions/moveOrCopyAction.ts'
import { fetchNode } from '../services/WebdavClient.ts'

const state = vi.hoisted(() => ({
	selected: [] as string[],
	isSelectable: vi.fn(),
	getNodes: vi.fn(),
	updateNodes: vi.fn(),
}))
vi.mock('../store/active.ts', () => ({ useActiveStore: () => ({ activeFolder: { permissions: 31 }, activeView: { id: 'files' } }) }))
vi.mock('../store/selection.ts', () => ({ useSelectionStore: () => state }))
vi.mock('../store/files.ts', () => ({ useFilesStore: () => state }))
vi.mock('../actions/moveOrCopyAction.ts', () => ({ handleCopyMoveNodesTo: vi.fn() }))
vi.mock('../services/WebdavClient.ts', () => ({ fetchNode: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn() }))

const files = ['first', 'second'].map((basename, i) => ({
	basename, source: '/files/u/' + basename, root: '/files/u', path: '/' + basename, fileid: i + 1, permissions: Permission.ALL,
}))
const harness = defineComponent({ setup: useFileClipboard, render() { return h('div') } })
let wrapper: ReturnType<typeof mount>
let data: Map<string, string>
function fire(type: string, target: HTMLElement = document.body) {
	const event = new Event(type, { bubbles: true, cancelable: true })
	Object.defineProperty(event, 'clipboardData', { value: { setData: data.set.bind(data), getData: data.get.bind(data) } })
	target.dispatchEvent(event)
	return event.defaultPrevented
}

beforeEach(() => {
	vi.resetAllMocks()
	data = new Map()
	state.selected = files.map(file => file.source)
	state.getNodes.mockReturnValue(files)
	state.isSelectable.mockReturnValue(true)
	vi.mocked(fetchNode).mockImplementation(async path => files.find(file => file.path === path) as Awaited<ReturnType<typeof fetchNode>>)
	wrapper = mount(harness)
})
afterEach(() => wrapper.unmount())

test('preserves editable text and native file pastes', () => {
	expect(fire('paste')).toBe(false)
	const input = document.body.appendChild(document.createElement('input'))
	try {
		expect(fire('cut', input)).toBe(false)
		expect(data.size).toBe(0)
	} finally {
		input.remove()
	}
})

test('keeps temporarily unavailable cut entries and never moves a replacement at the old path', async () => {
	expect(fire('cut')).toBe(true)
	state.isSelectable.mockImplementation(source => source === files[0]!.source)
	vi.mocked(handleCopyMoveNodesTo).mockResolvedValue([true])
	expect(fire('paste')).toBe(true)
	await vi.waitFor(() => expect(isCutSource(files[0]!.source)).toBeFalsy())
	expect(isCutSource(files[1]!.source)).toBe(true)
	state.isSelectable.mockReturnValue(true)
	vi.mocked(fetchNode).mockResolvedValue({ ...files[1], fileid: 300 } as Awaited<ReturnType<typeof fetchNode>>)
	fire('paste')
	await vi.waitFor(() => expect(fetchNode).toHaveBeenCalledTimes(2))
	expect(handleCopyMoveNodesTo).toHaveBeenCalledTimes(1)
})

test('admits a new selection while a previously accepted batch finishes', async () => {
	const first = Promise.withResolvers<boolean[]>()
	vi.mocked(handleCopyMoveNodesTo).mockImplementationOnce(async (_nodes, _to, _method, _contents, accepted) => {
		accepted?.()
		return first.promise
	}).mockResolvedValue([true])
	fire('copy')
	fire('paste')
	await vi.waitFor(() => expect(handleCopyMoveNodesTo).toHaveBeenCalledTimes(1))
	fire('paste')
	expect(handleCopyMoveNodesTo).toHaveBeenCalledTimes(1)
	fire('copy')
	fire('paste')
	await vi.waitFor(() => expect(handleCopyMoveNodesTo).toHaveBeenCalledTimes(2))
	first.resolve([true, true])
})
