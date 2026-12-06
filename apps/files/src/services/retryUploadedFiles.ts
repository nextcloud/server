/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ActivityEntry } from '../composables/useOperationCards.ts'

import { getCurrentUser } from '@nextcloud/auth'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { encodePath } from '@nextcloud/paths'
import type { IUpload } from '@nextcloud/files/upload'

import { getUploader, Uploader } from '@nextcloud/files/upload'
import { createUploadBatch } from '../store/uploadBatches.ts'
import { createdUploadUndo, uploadState } from '../store/uploadOperations.ts'
import { davResource, supportsSessionReceipts } from './fileOperationBatches.ts'

export async function retryUploadedFiles(entries: ActivityEntry[]) {
	const unavailable = t('files', 'Select the original file again to retry this upload.')
	if (!supportsSessionReceipts() || !entries.some((entry) => entry.retryUpload)) {
		showError(unavailable)
		return
	}
	// Isolate the retry headers from simultaneous uploads in the main uploader.
	const uploader = new Uploader()
	uploader.setCustomHeader('X-NC-Create-Only', '1')
	uploader.setCustomHeader('Overwrite', 'F')
	const eta = getUploader()
	const batch = createUploadBatch(eta, '')
	const files = entries.map((entry) => ({
		path: entry.path, kind: entry.folder ? 'directory' as const : 'file' as const, size: entry.size ?? 0, uploaded: 0,
	}))
	files.forEach((file) => batch.entry({ ...file, status: 'queued' }))
	let stopped = false
	let current: AbortController | undefined
	const stop = (event: Event) => {
		const id = (event as CustomEvent<string | null>).detail
		if (id === batch.batchId || id === null) {
			stopped = true
			current?.abort()
		}
	}
	window.addEventListener('files:stop-local-operation', stop)
	try {
		for (const [index, entry] of entries.entries()) {
			const item = files[index]!
			if (stopped) {
				batch.entry({ ...item, status: 'cancelled' })
				continue
			}
			const input = entry.retryUpload
			if (!input) {
				batch.entry({ ...item, status: 'failed', error: unavailable })
				continue
			}
			try {
				const origin = new URL(input.source).origin
				const original = davResource(origin + encodePath(input.source.slice(origin.length)), null)
				const owner = getCurrentUser()?.uid
				if (!owner || !original?.startsWith('files/' + encodeURIComponent(owner) + '/')) {
					throw new Error(unavailable)
				}
				const split = input.source.lastIndexOf('/')
				current = new AbortController()
				const report = ({ detail }: CustomEvent<IUpload>) => {
					batch.entry({ ...item, status: uploadState[detail.status], uploaded: detail.uploadedBytes })
				}
				uploader.addEventListener('uploadStarted', report)
				uploader.addEventListener('uploadProgress', report)
				let upload: IUpload
				try {
					upload = await uploader.upload(input.source.slice(split + 1), input.file, { root: input.source.slice(0, split), signal: current.signal })
				} finally {
					uploader.removeEventListener('uploadStarted', report)
					uploader.removeEventListener('uploadProgress', report)
				}
				batch.entry({ ...item, status: uploadState[upload.status], uploaded: upload.uploadedBytes })
				const undo = createdUploadUndo(upload)
				if (undo) {
					eta.dispatchEvent(new CustomEvent('upload-operation-receipt', { detail: { batchId: batch.batchId, path: item.path, undo } }))
				}
				window.dispatchEvent(new Event('files:operation-refresh'))
			} catch (error) {
				const status = (error as { response?: { status?: number } })?.response?.status
				const reason = status === 412 ? t('files', 'A file or folder with that name already exists in this folder')
					: error instanceof Error ? error.message : t('files', 'File operation failed')
				batch.entry({ ...item, status: stopped ? 'cancelled' : 'failed', error: reason })
				if (!stopped) {
					eta.dispatchEvent(new CustomEvent('upload-operation-receipt', { detail: { batchId: batch.batchId, path: item.path, retryUpload: input } }))
				}
			} finally {
				current = undefined
			}
		}
	} finally {
		window.removeEventListener('files:stop-local-operation', stop)
		batch.complete()
	}
}
