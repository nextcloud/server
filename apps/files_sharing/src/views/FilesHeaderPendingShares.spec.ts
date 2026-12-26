/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showError } from '@nextcloud/dialogs'
import { File, Folder } from '@nextcloud/files'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeAll, beforeEach, describe, expect, test, vi } from 'vitest'
import FilesHeaderPendingShares from './FilesHeaderPendingShares.vue'
import { acceptShare, getAcceptedShare, getPendingShares } from '../services/PendingSharesService.ts'

vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn() }))
vi.mock('../services/PendingSharesService.ts', () => ({
	acceptShare: vi.fn(),
	canRejectShare: vi.fn(() => true),
	getAcceptedShare: vi.fn(),
	getPendingShares: vi.fn(),
	rejectShare: vi.fn(),
}))

const goToRoute = vi.fn()

beforeAll(() => {
	window.OC = { ...window.OC, MimeType: { getIconUrl: () => '/icon.svg' } }
	window.OCP = { ...window.OCP, Files: { Router: { goToRoute } } }
})

beforeEach(() => {
	vi.clearAllMocks()
})

/**
 * Create a pending file share
 */
function createPendingFile() {
	return new File({
		id: 1,
		source: 'https://cloud.domain.com/remote.php/dav/files/admin/Budget.md',
		owner: 'foo',
		mime: 'text/markdown',
		root: '/files/admin',
		attributes: { 'owner-display-name': 'Foo' },
	})
}

/**
 * Mount the header with the given pending shares
 *
 * @param contents The pending share nodes
 */
async function mountWithShares(contents: (File | Folder)[]) {
	vi.mocked(getPendingShares).mockResolvedValue(contents)
	const wrapper = mount(FilesHeaderPendingShares)
	await (wrapper.vm as unknown as { update: () => Promise<void> }).update()
	await wrapper.vm.$nextTick()
	return wrapper
}

describe('Pending shares header', () => {
	test('Nothing is rendered without pending shares', async () => {
		const wrapper = await mountWithShares([])
		expect(wrapper.find('.pending-shares').exists()).toBe(false)
	})

	test('Display names with special characters are not escaped twice', async () => {
		const wrapper = await mountWithShares([new File({
			id: 1,
			source: 'https://cloud.domain.com/remote.php/dav/files/admin/Budget.md',
			owner: 'foo',
			mime: 'text/markdown',
			root: '/files/admin',
			attributes: { 'owner-display-name': 'Foo & Bar' },
		})])

		expect(wrapper.find('.pending-shares__details').text()).toBe('Shared by Foo & Bar')
		expect(wrapper.find('.pending-shares__name').text()).toBe('Budget.md')
		expect(wrapper.find('.pending-shares__share button').text()).toBe('Accept file')
	})

	test('The accept button is labeled by its visible text only', async () => {
		const wrapper = await mountWithShares([new Folder({
			id: 2,
			source: 'https://cloud.domain.com/remote.php/dav/files/admin/Team photos',
			owner: 'foo',
			root: '/files/admin',
			attributes: { 'owner-display-name': 'Foo' },
		})])

		const button = wrapper.find('.pending-shares__share button')
		expect(button.text()).toBe('Accept folder')
		expect(button.attributes('aria-label')).toBeUndefined()
	})

	test('An accepted share leaves the list even if it can not be found afterwards', async () => {
		vi.mocked(acceptShare).mockResolvedValue()
		vi.mocked(getAcceptedShare).mockRejectedValue(new Error('Accepted remote share not found'))
		const wrapper = await mountWithShares([createPendingFile()])

		await wrapper.find('.pending-shares__share button').trigger('click')
		await flushPromises()

		expect(wrapper.find('.pending-shares').exists()).toBe(false)
		expect(showError).not.toHaveBeenCalled()
		expect(goToRoute).toHaveBeenCalledWith(null, { view: 'files' }, { dir: '/' })
	})

	test('A failed accept keeps the share and shows an error', async () => {
		vi.mocked(acceptShare).mockRejectedValue(new Error('Mock error'))
		const wrapper = await mountWithShares([createPendingFile()])

		await wrapper.find('.pending-shares__share button').trigger('click')
		await flushPromises()

		expect(wrapper.findAll('.pending-shares__share')).toHaveLength(1)
		expect(showError).toHaveBeenCalledWith('Could not accept file')
		expect(getAcceptedShare).not.toHaveBeenCalled()
	})

	test('An accepted file is highlighted with its details', async () => {
		const accepted = new File({
			id: 5,
			source: 'https://cloud.domain.com/remote.php/dav/files/admin/Budget (2).md',
			owner: 'foo',
			mime: 'text/markdown',
			root: '/files/admin',
		})
		vi.mocked(acceptShare).mockResolvedValue()
		vi.mocked(getAcceptedShare).mockResolvedValue({ path: '/Budget (2).md', node: accepted })
		const wrapper = await mountWithShares([createPendingFile()])

		await wrapper.find('.pending-shares__share button').trigger('click')
		await flushPromises()

		expect(goToRoute).toHaveBeenCalledWith(null, { view: 'files', fileid: '5' }, { dir: '/', opendetails: '' })
	})
})
