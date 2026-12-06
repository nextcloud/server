/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IUpload, Uploader } from '@nextcloud/files/upload'
import type { UploadBatchStatus } from './uploadBatches.ts'

import type { SessionCommand } from '../services/fileOperationBatches.ts'

import { davResource } from '../services/fileOperationBatches.ts'
import { UploadStatus } from '@nextcloud/files/upload'
import { computed, shallowRef, triggerRef } from 'vue'
import { createUploadBatch } from './uploadBatches.ts'

export interface UploadRetrySource {
	source: string
	file: File
}

type UploadSource = Pick<Uploader, 'queue' | 'addEventListener' | 'removeEventListener'>
export const uploadState = {
	[UploadStatus.INITIALIZED]: 'queued',
	[UploadStatus.SCHEDULED]: 'queued',
	[UploadStatus.UPLOADING]: 'uploading',
	[UploadStatus.ASSEMBLING]: 'assembling',
	[UploadStatus.FINISHED]: 'finished',
	[UploadStatus.CANCELLED]: 'cancelled',
	[UploadStatus.FAILED]: 'failed',
} as const satisfies Record<number, UploadBatchStatus>

const observations = new WeakMap<UploadSource, ReturnType<typeof observe>>()
export const uploadMembership = new WeakMap<IUpload, { batchId: string, path: string }>()
const preparations = shallowRef(new Set<AbortController>())

export function startUploadPreparation() {
	const controller = new AbortController()
	preparations.value.add(controller)
	triggerRef(preparations)
	return {
		signal: controller.signal,
		finish() {
			preparations.value.delete(controller)
			triggerRef(preparations)
		},
	}
}

export function observeUploadOperations(uploader: Uploader) {
	const existing = observations.get(uploader)
	if (existing) {
		return existing
	}
	const observation = observe(uploader)
	observations.set(uploader, observation)
	return observation
}

function observe(uploader: Uploader) {
	let nextId = 0
	const identities = new WeakMap<IUpload, { id: number, createdAt: number }>()
	const recorded = new WeakSet<IUpload>()
	const revision = shallowRef(0)
	const recent = shallowRef<ReturnType<typeof snapshot>[]>([])
	const treeRoots = new WeakSet<IUpload>()

	function snapshot(upload: IUpload) {
		let identity = identities.get(upload)
		if (!identity) {
			identity = { id: ++nextId, createdAt: Date.now() }
			identities.set(upload, identity)
		}
		return {
			...identity,
			undo: createdUploadUndo(upload),
			retryUpload: upload.status === UploadStatus.FAILED && upload.file ? { source: upload.source, file: upload.file } : undefined,
			name: upload.source.split('/').filter(Boolean).pop() ?? upload.source,
			status: upload.status,
			uploaded: upload.uploadedBytes,
			size: upload.totalBytes,
			canCancel: upload.status < UploadStatus.ASSEMBLING,
			batchEntry: uploadMembership.get(upload),
		}
	}

	function observeTree(root: IUpload) {
		if (!root.children.length || treeRoots.has(root)) {
			return
		}
		treeRoots.add(root)
		const batch = createUploadBatch(uploader, root.source)
		function visit(node: IUpload) {
			let previousPath: string | undefined
			function record() {
				const path = node.source.slice(root.source.replace(/\/$/, '').length + 1)
				if (previousPath && path !== previousPath) {
					batch.remove(previousPath)
				}
				previousPath = path
				uploadMembership.set(node, { batchId: batch.batchId, path })
				if (node.status >= UploadStatus.FINISHED) {
					const item = snapshot(node)
					uploader.dispatchEvent(new CustomEvent('upload-operation-receipt', { detail: { batchId: batch.batchId, path, undo: item.undo, retryUpload: item.retryUpload } }))
				}
				batch.entry({
					path,
					kind: node.isDirectory || node.children.length > 0 ? 'directory' : 'file',
					status: node.blocked ? 'blocked' : uploadState[node.status],
					error: node.error?.message,
					size: node.totalBytes,
					uploaded: node.uploadedBytes,
				})
			}
			record()
			node.addEventListener('progress', record)
			node.addEventListener('finished', record, { once: true })
			node.children.forEach(visit)
		}
		root.children.forEach(visit)
		root.addEventListener('finished', () => batch.complete(), { once: true })
	}
	uploader.addEventListener('uploadStarted', ({ detail }) => {
		observeTree(detail)
		revision.value++
	})
	uploader.addEventListener('uploadProgress', () => {
		revision.value++
	})
	uploader.addEventListener('uploadFinished', ({ detail }) => {
		if (!treeRoots.has(detail) && !recorded.has(detail)) {
			recorded.add(detail)
			const item = snapshot(detail)
			if (item.batchEntry && (item.undo || item.retryUpload)) {
				uploader.dispatchEvent(new CustomEvent('upload-operation-receipt', { detail: { ...item.batchEntry, undo: item.undo, retryUpload: item.retryUpload } }))
			}
			recent.value = [item, ...recent.value].slice(0, 30)
		}
		revision.value++
	})
	uploader.addEventListener('reset', () => {
		revision.value++
	})
	const active = computed(() => {
		void revision.value
		return uploader.queue.filter((upload) => !treeRoots.has(upload) && upload.status < UploadStatus.FINISHED).map(snapshot)
	})
	return {
		active,
		recent,
		isPreparing: computed(() => false),
		isReading: computed(() => preparations.value.size > 0),
		cancelPreparation() { preparations.value.forEach((controller) => controller.abort()) },
		cancel(id: number) {
			uploader.queue.find((upload) => identities.get(upload)?.id === id && upload.status < UploadStatus.ASSEMBLING)?.cancel()
		},
	}
}

export function createdUploadUndo(upload: IUpload): SessionCommand | undefined {
	const receipt = upload.creationReceipt
	if (upload.status !== UploadStatus.FINISHED || !receipt) {
		return
	}
	const fileId = Number(receipt.fileId.match(/^(\d+)(?:[a-z]|$)/i)?.[1])
	const source = davResource(receipt.destination, null)
	if (source?.startsWith('files/') && Number.isSafeInteger(fileId) && fileId > 0 && /^"[^"\r\n]+"$/.test(receipt.etag)) {
		return { operation: 'delete', entry: { source, fileId, sourceEtag: receipt.etag, requireTrash: true } }
	}
}
