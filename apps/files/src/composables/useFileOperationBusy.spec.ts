/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { expect, it, vi } from 'vitest'
import { fetchFileOperationBusy } from './useFileOperationBusy.ts'

vi.mock('@nextcloud/axios', () => ({ default: { post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (path: string) => path,
	generateOcsUrl: (path: string) => '/ocs/v2.php/' + path,
	generateRemoteUrl: (path: string) => 'https://cloud.example/cloud/remote.php/' + path,
}))

it('reads owner reservations in chunks and keeps only requested DAV entries', async () => {
	const nodes = Array.from({ length: 101 }, (_, index) => ({
		source: '/source' + index,
		encodedSource: 'https://cloud.example/cloud/remote.php/dav/files/test/item%20' + index,
	}))
	const foreign = { source: '/foreign', encodedSource: 'https://elsewhere.example/remote.php/dav/files/test/foreign' }
	const signal = new AbortController().signal
	vi.mocked(axios.post)
		.mockResolvedValueOnce({ data: { ocs: { data: { busy: [nodes[0]!.encodedSource, foreign.encodedSource] } } } })
		.mockResolvedValueOnce({ data: { ocs: { data: { busy: [nodes[100]!.encodedSource] } } } })

	expect(await fetchFileOperationBusy([...nodes, foreign], null, signal)).toEqual(new Set(['/source0', '/source100']))
	expect(axios.post).toHaveBeenCalledTimes(2)
	expect(axios.post).toHaveBeenNthCalledWith(2, '/ocs/v2.php/apps/files/api/v1/operation-batches/busy', { entries: [nodes[100]!.encodedSource] }, { signal })
})

it('queries only the current public share and does not read private entries', async () => {
	vi.mocked(axios.post).mockClear()
	const signal = new AbortController().signal
	const share = { source: '/shared', encodedSource: 'https://cloud.example/cloud/public.php/dav/files/token/shared' }
	const root = { source: '/public-file', encodedSource: 'https://cloud.example/cloud/public.php/dav/files/token' }
	const privateNode = { source: '/private', encodedSource: 'https://cloud.example/cloud/remote.php/dav/files/me/private' }
	vi.mocked(axios.post).mockResolvedValueOnce({ data: { busy: [share.encodedSource, root.encodedSource] } })
	expect(await fetchFileOperationBusy([share, root, privateNode], 'token', signal)).toEqual(new Set(['/shared', '/public-file']))
	expect(axios.post).toHaveBeenCalledExactlyOnceWith('/apps/files/public-operation-busy/token', { entries: [share.encodedSource, root.encodedSource] }, { signal })
})
