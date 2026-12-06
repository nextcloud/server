/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from 'vitest'
import { observeUploadBatches } from './uploadBatches.ts'

test('keeps a complete tree and its terminal results after a batch completes', () => {
	const eta = new EventTarget()
	const { batches } = observeUploadBatches(eta)
	const entry = (path: string, status: string, extra = {}) => eta.dispatchEvent(new CustomEvent('upload-batch-entry', {
		detail: { batchId: 'one', destination: '/target', path, kind: 'file', status, size: 1, ...extra },
	}))

	entry('dir', 'queued', { kind: 'directory', size: 0 })
	for (let index = 0; index < 125; index++) {
		entry(`dir/${index}.txt`, 'queued')
	}
	entry('dir/0.txt', 'retrying')
	expect(batches.value[0].entries.value[1].status).toBe('retrying')

	entry('dir', 'finished', { kind: 'directory', size: 0 })
	for (let index = 0; index < 125; index++) {
		entry(`dir/${index}.txt`, index === 124 ? 'failed' : 'finished')
	}
	eta.dispatchEvent(new CustomEvent('upload-batch-complete', { detail: { batchId: 'one' } }))

	expect(observeUploadBatches(eta).batches).toBe(batches)
	expect(batches.value).toHaveLength(1)
	expect(batches.value[0].destination).toBe('/target')
	expect(batches.value[0].completed.value).toBe(true)
	expect(batches.value[0].entries.value).toHaveLength(126)
	expect(batches.value[0].entries.value.at(-1)).toMatchObject({ path: 'dir/124.txt', status: 'failed' })
})
