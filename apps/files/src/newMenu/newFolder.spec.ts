/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showError } from '@nextcloud/dialogs'
import { emit } from '@nextcloud/event-bus'
import { Folder, Permission } from '@nextcloud/files'
import { afterEach, expect, it, vi } from 'vitest'
import { fetchNode } from '../services/WebdavClient.ts'
import { entry } from './newFolder.ts'

vi.mock('@nextcloud/axios', () => ({ default: vi.fn().mockResolvedValue({ headers: { 'oc-fileid': '42' } }) }))
vi.mock(import('@nextcloud/event-bus'), async (importOriginal) => ({ ...await importOriginal(), emit: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))
vi.mock('../utils/newNodeDialog.ts', () => ({ newNodeName: vi.fn().mockResolvedValue('nested') }))
vi.mock('../services/WebdavClient.ts', () => ({ fetchNode: vi.fn() }))

const parent = new Folder({
	root: '/files/owner',
	source: 'https://cloud.example.com/remote.php/dav/files/owner/team/sub',
	owner: 'owner',
	permissions: Permission.ALL,
})

afterEach(() => {
	vi.clearAllMocks()
	vi.unstubAllGlobals()
})

it('publishes the new folder with its own DAV permissions before the next listing', async () => {
	vi.stubGlobal('OCP', { Files: { Router: { goToRoute: vi.fn() } } })
	const child = new Folder({
		id: '42',
		root: parent.root,
		source: parent.source + '/nested',
		owner: 'owner',
		permissions: Permission.READ | Permission.CREATE,
	})
	vi.mocked(fetchNode).mockResolvedValue(child)
	await entry.handler(parent, [])
	expect(fetchNode).toHaveBeenCalledWith('/team/sub/nested', parent.root)
	expect(emit).toHaveBeenCalledWith('files:node:created', child)
})

it('does not publish a folder with guessed permissions when reading its metadata fails', async () => {
	vi.mocked(fetchNode).mockRejectedValue(new Error('DAV unavailable'))
	await entry.handler(parent, [])
	expect(emit).not.toHaveBeenCalled()
	expect(showError).toHaveBeenCalledWith(expect.stringContaining('folder was created'))
})
