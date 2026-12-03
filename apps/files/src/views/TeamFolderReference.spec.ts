/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { renderFilesView } from '../services/renderFilesView.ts'

import { getNavigation } from '@nextcloud/files'
import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import TeamFolderReference from './TeamFolderReference.vue'

const getContents = vi.hoisted(() => vi.fn())
vi.mock('../services/Files.ts', () => ({ getContents }))

describe('team folder reference', () => {
	const destroy = vi.fn()
	const render = vi.fn<typeof renderFilesView>(() => ({ destroy }))

	beforeEach(() => {
		vi.clearAllMocks()
		document.body.innerHTML = '<div data-files-sidebar-host></div>'
		vi.stubGlobal('OCP', { Files: { renderFilesApp: render } })
	})

	afterEach(() => {
		document.body.innerHTML = ''
		vi.unstubAllGlobals()
	})

	it('mounts a scoped Files view and cleans it up', () => {
		const wrapper = mount(TeamFolderReference, { props: {
			richObject: { path: '/Engineering', url: '/files' },
			accessible: true,
			interactive: true,
		} })
		const view = getNavigation().views.find((entry) => entry.id === 'files-team-folder')!
		expect(render).toHaveBeenCalledOnce()
		expect(render.mock.calls[0]?.[2]).toMatchObject({ rootDir: '/Engineering' })
		view.getContents('/Engineering/sub', { signal: new AbortController().signal })
		expect(getContents).toHaveBeenCalledWith('/Engineering/sub', expect.anything())
		expect(() => view.getContents('/Engineering/../Other', { signal: new AbortController().signal })).toThrow()
		expect(() => view.getContents('/Engineering2', { signal: new AbortController().signal })).toThrow()
		wrapper.unmount()
		expect(destroy).toHaveBeenCalledOnce()
		expect(getNavigation().views.some((entry) => entry.id === 'files-team-folder')).toBe(false)
	})

	it('shows a link in non-interactive contexts', () => {
		const wrapper = mount(TeamFolderReference, { props: {
			richObject: { path: '/Engineering', url: '/files' },
			accessible: true,
			interactive: false,
		} })
		expect(wrapper.get('a').attributes('href')).toBe('/files')
		expect(render).not.toHaveBeenCalled()
		wrapper.unmount()
	})

	it('shows an error when the embedded Files app is unavailable', async () => {
		window.OCP.Files.renderFilesApp = undefined
		const wrapper = mount(TeamFolderReference, { props: {
			richObject: { path: '/Engineering', url: '/files' },
			accessible: true,
			interactive: true,
		} })
		await wrapper.vm.$nextTick()
		expect(wrapper.get('[role="alert"]').text()).toContain('Could not load')
		wrapper.unmount()
	})
})
