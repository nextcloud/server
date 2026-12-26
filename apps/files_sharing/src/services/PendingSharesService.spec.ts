/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { File } from '@nextcloud/files'
import { ShareType } from '@nextcloud/sharing'
import { beforeAll, beforeEach, describe, expect, test, vi } from 'vitest'
import { acceptShare, canRejectShare, getAcceptedShare, getPendingShares, rejectShare } from './PendingSharesService.ts'
import { getContents } from './SharingService.ts'
import { defaultGetContents } from '~/apps/files/src/services/Files.ts'

vi.mock('@nextcloud/axios')
vi.mock('./SharingService.ts', () => ({ getContents: vi.fn() }))
vi.mock('~/apps/files/src/services/Files.ts', () => ({ defaultGetContents: vi.fn() }))

beforeAll(() => {
	(window as any)._oc_webroot = ''
})

beforeEach(() => {
	vi.restoreAllMocks()
	vi.mocked(defaultGetContents).mockReset()
	vi.spyOn(axios, 'post')
	vi.spyOn(axios, 'delete')
})

/**
 * Create a file node at the given path
 *
 * @param path The file path
 */
function createFile(path: string) {
	return new File({
		id: 2,
		source: `https://cloud.domain.com/remote.php/dav/files/admin${path}`,
		owner: 'admin',
		mime: 'text/plain',
		root: '/files/admin',
	})
}

/**
 * Create a pending share node
 *
 * @param attributes The share attributes
 */
function createShare(attributes: Record<string, unknown>) {
	return new File({
		id: 1,
		source: 'https://cloud.domain.com/remote.php/dav/files/admin/foobar.txt',
		owner: 'admin',
		mime: 'text/plain',
		root: '/files/admin',
		attributes: { 'share-id': 123, ...attributes },
	})
}

describe('Pending shares service', () => {
	test('Declined group shares are not listed as pending', async () => {
		const pending = createShare({ 'share-id': '1', share_type: ShareType.Group })
		const declined = createShare({ 'share-id': '2', share_type: ShareType.Group })
		const remote = createShare({ 'share-id': '2', remote: 'https://remote.example' })
		vi.mocked(getContents).mockImplementation(async (sharedWithYou, sharedWithOthers, pendingShares) => ({
			folder: {} as never,
			contents: pendingShares
				? [pending, declined, remote]
				: [createShare({ 'share-id': 'ocinternal:2' })],
		}))

		expect(await getPendingShares()).toEqual([pending, remote])
		expect(getContents).toHaveBeenCalledWith(false, false, true, false)
		expect(getContents).toHaveBeenCalledWith(false, false, false, true)
	})

	test('Remote group shares can not be rejected', () => {
		expect(canRejectShare(createShare({}))).toBe(true)
		expect(canRejectShare(createShare({ remote_id: '1', share_type: ShareType.RemoteGroup }))).toBe(false)
		expect(canRejectShare(createShare({ remote_id: '1', share_type: ShareType.Remote }))).toBe(true)
	})

	test('Accepting only sends the accept request', async () => {
		await acceptShare(createShare({}))
		await acceptShare(createShare({ remote: 'https://remote.example' }))
		expect(axios.post).toHaveBeenNthCalledWith(1, 'http://nextcloud.local/ocs/v2.php/apps/files_sharing/api/v1/shares/pending/123')
		expect(axios.post).toHaveBeenNthCalledWith(2, 'http://nextcloud.local/ocs/v2.php/apps/files_sharing/api/v1/remote_shares/pending/123')
	})

	test('Accepted local share is found in the listing of its folder', async () => {
		const accepted = createFile('/Shares/foobar (2).txt')
		vi.spyOn(axios, 'get').mockResolvedValue({ data: { ocs: { data: [{ path: '/Shares/foobar (2).txt' }] } } })
		vi.mocked(defaultGetContents).mockResolvedValue({ folder: {} as never, contents: [createFile('/Shares/foobar.txt'), accepted] })

		expect(await getAcceptedShare(createShare({}))).toEqual({ path: '/Shares/foobar (2).txt', node: accepted })
		expect(axios.get).toHaveBeenCalledWith('http://nextcloud.local/ocs/v2.php/apps/files_sharing/api/v1/shares/123')
		expect(defaultGetContents).toHaveBeenCalledWith('/Shares')
	})

	test('Accepted remote user share is found by its id', async () => {
		const accepted = createFile('/report.pdf')
		vi.spyOn(axios, 'get').mockResolvedValue({ data: { ocs: { data: [
			{ id: '99', parent: null, mountpoint: '/other.pdf' },
			{ id: '123', parent: null, mountpoint: '/report.pdf' },
		] } } })
		vi.mocked(defaultGetContents).mockResolvedValue({ folder: {} as never, contents: [accepted] })

		expect(await getAcceptedShare(createShare({ remote: 'https://remote.example' }))).toEqual({ path: '/report.pdf', node: accepted })
		expect(axios.get).toHaveBeenCalledWith('http://nextcloud.local/ocs/v2.php/apps/files_sharing/api/v1/remote_shares')
		expect(defaultGetContents).toHaveBeenCalledWith('/')
	})

	test('Accepted remote group share is found by its parent', async () => {
		const accepted = createFile('/report (2).pdf')
		vi.spyOn(axios, 'get').mockResolvedValue({ data: { ocs: { data: [{ id: '456', parent: '123', mountpoint: '/report (2).pdf' }] } } })
		vi.mocked(defaultGetContents).mockResolvedValue({ folder: {} as never, contents: [accepted] })

		const share = createShare({ remote: 'https://remote.example', share_type: ShareType.RemoteGroup })
		expect(await getAcceptedShare(share)).toEqual({ path: '/report (2).pdf', node: accepted })
	})

	test('Accepted share missing from its folder still returns the path', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: { ocs: { data: [{ id: '123', parent: null, mountpoint: '/report.pdf' }] } } })
		vi.mocked(defaultGetContents).mockResolvedValue({ folder: {} as never, contents: [] })

		expect(await getAcceptedShare(createShare({ remote: 'https://remote.example' }))).toEqual({ path: '/report.pdf', node: undefined })
	})

	test('Unknown accepted remote share is an error', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: { ocs: { data: [{ id: '99', parent: '98', mountpoint: '/other.pdf' }] } } })

		await expect(getAcceptedShare(createShare({ remote: 'https://remote.example' }))).rejects.toThrow('Accepted remote share not found')
		expect(defaultGetContents).not.toHaveBeenCalled()
	})

	test('Reject pending remote share', async () => {
		await rejectShare(createShare({ remote: 'https://remote.example', accepted: 0 }))
		expect(axios.delete).toHaveBeenCalledWith('http://nextcloud.local/ocs/v2.php/apps/files_sharing/api/v1/remote_shares/pending/123')
	})

	test('Reject local share', async () => {
		await rejectShare(createShare({}))
		expect(axios.delete).toHaveBeenCalledWith('http://nextcloud.local/ocs/v2.php/apps/files_sharing/api/v1/shares/123')
	})
})
