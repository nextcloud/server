/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { UploadRetrySource } from './uploadOperations.ts'
import type { SessionCommand } from '../services/fileOperationBatches.ts'

import { computed, ref, shallowRef, triggerRef } from 'vue'

export type UploadBatchStatus = 'queued' | 'uploading' | 'assembling' | 'retrying' | 'finished' | 'failed' | 'cancelled' | 'blocked' | 'skipped'
export interface UploadBatchEntry {
	batchId: string
	destination?: string
	path: string
	kind: 'file' | 'directory'
	status: UploadBatchStatus
	size: number
	uploaded?: number
	error?: string
}

const observers = new WeakMap<EventTarget, ReturnType<typeof observeBatches>>()
const completedBatchLimit = 10

/**
 * Keep upload trees available for both Files modes, including when the queue is idle.
 *
 * @param eta The uploader's event target
 */
export function observeUploadBatches(eta: EventTarget) {
	const observer = observers.get(eta) ?? observeBatches(eta)
	observers.set(eta, observer)
	return observer
}

/**
 * @param eta The uploader's event target
 * @param destination DAV folder where the batch will write
 */
export function createUploadBatch(eta: EventTarget, destination: string) {
	const batchId = crypto.randomUUID?.()
		?? Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('')
	return {
		batchId,
		entry(detail: Omit<UploadBatchEntry, 'batchId' | 'destination'>) {
			eta.dispatchEvent(new CustomEvent('upload-batch-entry', { detail: { ...detail, batchId, destination } }))
		},
		remove(path: string) {
			eta.dispatchEvent(new CustomEvent('upload-batch-remove', { detail: { batchId, path } }))
		},
		complete() {
			eta.dispatchEvent(new CustomEvent('upload-batch-complete', { detail: { batchId } }))
		},
	}
}

/**
 * @param eta The uploader's event target
 */
function observeBatches(eta: EventTarget) {
	const batches = shallowRef<ReturnType<typeof createBatch>[]>([])
	const byId = new Map<string, ReturnType<typeof createBatch>>()
	const completedIds: string[] = []

	eta.addEventListener('upload-batch-entry', (event) => {
		const entry = (event as CustomEvent<UploadBatchEntry>).detail
		let batch = byId.get(entry.batchId)
		if (!batch) {
			batch = createBatch(entry.batchId, entry.destination)
			byId.set(entry.batchId, batch)
			batches.value = [batch, ...batches.value]
		}
		if (!batch.completed.value) {
			batch.record(entry)
		}
	})

	eta.addEventListener('upload-batch-remove', (event) => {
		const { batchId, path } = (event as CustomEvent<{ batchId: string, path: string }>).detail
		byId.get(batchId)?.remove(path)
	})
	eta.addEventListener('upload-operation-receipt', (event) => {
		const { batchId, path, undo, retryUpload } = (event as CustomEvent<{ batchId: string, path: string, undo?: SessionCommand, retryUpload?: UploadRetrySource }>).detail
		const batch = byId.get(batchId)
		if (undo) {
			batch?.undo.set(path, undo)
		}
		if (retryUpload) {
			batch?.retryUploads.set(path, retryUpload)
		}
	})

	eta.addEventListener('upload-batch-complete', (event) => {
		const { batchId } = (event as CustomEvent<{ batchId: string }>).detail
		const batch = byId.get(batchId)
		if (!batch || batch.completed.value) {
			return
		}

		batch.completed.value = true
		completedIds.push(batchId)
		if (completedIds.length > completedBatchLimit) {
			const oldest = completedIds.shift()!
			byId.delete(oldest)
			batches.value = batches.value.filter(({ id }) => id !== oldest)
		}
	})

	return { batches }
}

/**
 * @param id Identifier shared by all entries in one upload
 * @param destination DAV folder where the batch writes
 */
function createBatch(id: string, destination?: string) {
	const records = shallowRef(new Map<string, UploadBatchEntry>())

	return {
		id,
		createdAt: Date.now(),
		undo: new Map<string, SessionCommand>(),
		retryUploads: new Map<string, UploadRetrySource>(),
		destination,
		completed: ref(false),
		entries: computed(() => Array.from(records.value.values())),
		remove(path: string) {
			records.value.delete(path)
			triggerRef(records)
		},
		record(entry: UploadBatchEntry) {
			records.value.set(entry.path, entry)
			triggerRef(records)
		},
	}
}
