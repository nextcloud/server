/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode } from '@nextcloud/files'

import { File } from '@nextcloud/files'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fetchNode } from '../services/WebdavClient.ts'
import { logger } from '../utils/logger.ts'
import { useFilesStore } from './files.ts'

const handlers = vi.hoisted(() => ({} as Record<string, (node: INode) => Promise<void>>))
vi.mock('@nextcloud/event-bus', () => ({
	subscribe: (name: string, handler: (node: INode) => Promise<void>) => {
		handlers[name] = handler
	},
}))
vi.mock('../services/WebdavClient.ts', () => ({ fetchNode: vi.fn() }))

/**
 * @param path - The path within the user files
 * @param attributes - The node attributes
 */
function file(path: string, attributes: Record<string, unknown> = {}) {
	return new File({ id: 11, owner: 'alice', source: `https://cloud.example.com/remote.php/dav/files/alice${path}`, root: '/files/alice', mime: 'text/plain', attributes })
}

describe('store: files, updated nodes', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.mocked(fetchNode).mockReset()
		vi.spyOn(logger, 'error').mockImplementation(() => {})
	})

	it('drops a stale copy of a node listed twice and updates the other one', async () => {
		const store = useFilesStore()
		const stale = file('/old/report.md')
		const current = file('/new/report.md')
		store.updateNodes([stale, current])
		const updated = file('/new/report.md', { etag: 'new-etag' })
		vi.mocked(fetchNode).mockImplementation(async (path) => {
			if (path === '/new/report.md') {
				return updated
			}
			throw Object.assign(new Error('Not found'), { status: 404 })
		})

		await handlers['files:node:updated']!(updated)

		expect(store.getNode(stale.source)).toBeUndefined()
		expect(store.getNode(current.source)?.attributes.etag).toBe('new-etag')
	})

	it('keeps a copy that could not be fetched for another reason', async () => {
		const store = useFilesStore()
		const shared = file('/shared/report.md')
		const current = file('/new/report.md')
		store.updateNodes([shared, current])
		const updated = file('/new/report.md', { etag: 'new-etag' })
		vi.mocked(fetchNode).mockImplementation(async (path) => {
			if (path === '/new/report.md') {
				return updated
			}
			throw Object.assign(new Error('Server error'), { status: 500 })
		})

		await handlers['files:node:updated']!(updated)

		expect(store.getNode(shared.source)?.source).toBe(shared.source)
		expect(logger.error).toHaveBeenCalledOnce()
		expect(store.getNode(current.source)?.attributes.etag).toBe('new-etag')
	})
})
