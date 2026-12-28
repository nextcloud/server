/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { shallowMount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import TemplatePicker from './TemplatePicker.vue'

const createFromTemplate = vi.hoisted(() => vi.fn())
vi.mock('../services/Templates.js', () => ({
	createFromTemplate,
	getTemplateFields: vi.fn(),
	getTemplates: vi.fn(),
}))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'admin' }) }))

describe('TemplatePicker', () => {
	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('creates a file in the in-memory Files directory rather than the host URL', async () => {
		const goToRoute = vi.fn()
		vi.stubGlobal('OCP', { Files: { Router: { query: { dir: '/Team folder/sub' }, goToRoute } } })
		createFromTemplate.mockResolvedValue({
			fileid: 42,
			filename: '/Team folder/sub/test.md',
			mime: 'text/markdown',
			lastmod: 1,
			size: 0,
			permissions: 31,
			hasPreview: false,
		})
		const wrapper = shallowMount(TemplatePicker)
		await wrapper.setData({ name: 'test.md', provider: { extension: '.md', templates: [] } })

		await wrapper.vm.createFile()

		expect(createFromTemplate).toHaveBeenCalledWith('/Team folder/sub/test.md', '', '', [])
		expect(goToRoute).toHaveBeenCalledWith(null, expect.objectContaining({ fileid: 42 }), { dir: '/Team folder/sub', openfile: 'true' })
		wrapper.unmount()
	})
})
