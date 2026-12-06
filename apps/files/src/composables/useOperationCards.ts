/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Uploader } from '@nextcloud/files/upload'
import type { UploadBatchStatus } from '../store/uploadBatches.ts'
import type { UploadRetrySource } from '../store/uploadOperations.ts'
import type { FileOperation, FileOperationStatus, SessionCommand } from '../services/fileOperationBatches.ts'
import type { ServerItem, ServerSummary } from '../store/operationActivity.ts'

import { logger } from '../utils/logger.ts'
import { mdiContentCopy, mdiDeleteEmptyOutline, mdiDeleteForeverOutline, mdiDeleteOutline, mdiRestore, mdiFileMoveOutline, mdiPencilOutline, mdiUploadOutline } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import { useOperationActivity } from '../store/operationActivity.ts'
import { observeUploadBatches } from '../store/uploadBatches.ts'
import { observeUploadOperations, uploadState } from '../store/uploadOperations.ts'

export type EntryStatus = UploadBatchStatus | FileOperationStatus
export interface ActivityEntry {
	path: string
	ordinal?: number
	serverId?: string
	receipt?: string
	retry?: SessionCommand
	undo?: SessionCommand
	retryUpload?: UploadRetrySource
	destination?: string
	status: EntryStatus
	error?: string
	folder?: boolean
	bytes?: number
	size?: number
	cancelId?: number
}
export interface ActivityCard {
	id: string
	label: string
	operation?: FileOperation
	icon: string
	reversible: boolean
	action?: ServerSummary['action']
	name: string
	createdAt: number
	active: boolean
	total: number
	done: number
	issues: number
	entries: ActivityEntry[]
	upload?: boolean
	serverId?: string
}

const pending = (s: EntryStatus) => ['queued', 'running', 'uploading', 'assembling', 'retrying'].includes(s)
const issue = (s: EntryStatus) => ['failed', 'conflict', 'uncertain', 'blocked', 'skipped'].includes(s)

/**
 *
 * @param resource Encoded WebDAV URL or resource path
 */
export function readablePath(resource: string) {
	const segments = resource.replace(/^.*?\/remote\.php\/dav\//, '').replace(/^(files|trashbin)\/[^/]+\//, '').split('/')
	return segments.map((segment) => {
		try {
			return decodeURIComponent(segment)
		} catch {
			return segment
		}
	}).join('/')
}

/**
 *
 * @param operation Operation accepted by the queue
 * @param emptyTrash Whether this is a confirmed whole-trash snapshot
 * @param first First item used to distinguish rename and permanent delete
 */
function describeAction(operation: string, emptyTrash: boolean | undefined, first?: Pick<ServerItem, 'source' | 'destination'>) {
	if (emptyTrash) {
		return { label: t('files', 'Empty deleted files'), icon: mdiDeleteEmptyOutline, reversible: false }
	}
	if (operation === 'restore') {
		return { label: t('files', 'Restore'), icon: mdiRestore, reversible: true }
	}
	if (operation === 'move') {
		return first?.destination && first.source.slice(0, first.source.lastIndexOf('/')) === first.destination.slice(0, first.destination.lastIndexOf('/'))
			? { label: t('files', 'Rename'), icon: mdiPencilOutline, reversible: true }
			: { label: t('files', 'Move'), icon: mdiFileMoveOutline, reversible: true }
	}
	if (operation === 'copy') {
		return { label: t('files', 'Copy'), icon: mdiContentCopy, reversible: true }
	}
	return /(?:^|\/)trashbin\//.test(first?.source ?? '') ? { label: t('files', 'Delete permanently'), icon: mdiDeleteForeverOutline, reversible: false } : { label: t('files', 'Delete'), icon: mdiDeleteOutline, reversible: true }
}

/**
 *
 * @param e One source and its outcome
 */
function fileEntry(e: ServerItem): ActivityEntry {
	return { ordinal: e.ordinal, path: readablePath(e.source), destination: e.destination ? readablePath(e.destination) : undefined, status: e.status, error: e.error ?? undefined }
}

/**
 *
 * @param entries Entries belonging to the displayed batch
 */
function counts(entries: ActivityEntry[]) {
	const total = entries.length
	return { total, done: total - entries.filter((e) => pending(e.status)).length, issues: entries.filter((e) => issue(e.status)).length }
}


/**
 *
 * @param uploader Uploader for the current Files view
 */
export function useOperationCards(uploader: Uploader) {
	const transfers = observeUploadOperations(uploader)
	const { batches } = observeUploadBatches(uploader)
	const activity = useOperationActivity()
	const cards = computed(() => {
		const rows: ActivityCard[] = []
		const known = new Set<string>()
		const persisted = new Set(activity.summaries.value.map((s) => s.id))
		for (const b of activity.local.value.values()) {
			if (activity.dismissed.value.has(b.id)) {
				for (const entry of b.entries) {
					if (entry.serverBatchId) {
						known.add(entry.serverBatchId)
					}
				}
				continue
			}
			const remaining = b.entries.filter((e) => !e.serverBatchId || !activity.dismissed.value.has(e.serverBatchId))
			if (!remaining.length && b.entries.length) {
				continue
			}
			if (remaining.length && remaining.every((e) => e.serverBatchId && persisted.has(e.serverBatchId))) {
				// Display the same durable groups and timestamps on every device once admission is visible.
				continue
			}
			const entries = remaining.map((entry) => {
				let result: ServerItem = entry
				if (entry.serverBatchId) {
					known.add(entry.serverBatchId)
					if (entry.status === 'uncertain' && entry.serverOrdinal !== undefined) {
						result = activity.details.value.get(entry.serverBatchId)?.find((item) => item.ordinal === entry.serverOrdinal) ?? entry
					}
				}
				return { ...fileEntry(result), ordinal: entry.serverOrdinal ?? entry.ordinal, serverId: entry.serverBatchId, receipt: entry.receipt, retry: entry.retry }
			})
			const stats = counts(entries)
			rows.push({
				id: b.id,
				operation: b.operation,
				action: b.action,
				...describeAction(b.operation, b.emptyTrash, b.entries[0]),
				name: entries[0]?.path ?? '',
				createdAt: b.createdAt,
				active: stats.done < stats.total,
				...stats,
				entries,
			})
		}
		for (const s of activity.summaries.value) {
			if (known.has(s.id)) {
				continue
			}
			const entries = activity.details.value.get(s.id)?.map(fileEntry) ?? []
			const states = Object.entries(s.counts ?? {}) as [FileOperationStatus, number][]
			const active = s.status !== 'completed'
			rows.push({
				id: s.id,
				operation: s.operation,
				action: s.action,
				...describeAction(s.operation, s.emptyTrash, s.first),
				name: readablePath(s.first?.source ?? ''),
				createdAt: s.createdAt * 1000,
				active,
				total: s.total,
				done: states.length > 0 ? states.reduce((n, [state, count]) => n + (pending(state) ? 0 : count), 0) : (active ? 0 : s.total),
				issues: states.reduce((n, [state, count]) => n + (issue(state) ? count : 0), 0),
				entries,
				serverId: s.id,
			})
		}
		const individual = [...transfers.active.value, ...transfers.recent.value]
		const byBatch = new Map<string, Map<string, typeof individual[number]>>()
		for (const item of individual) {
			if (item.batchEntry) {
				const { batchId, path } = item.batchEntry
				const group = byBatch.get(batchId) ?? new Map()
				group.set(path, item)
				byBatch.set(batchId, group)
				continue
			}
			const status = uploadState[item.status]
			const entry = { path: item.name, undo: item.undo, retryUpload: item.retryUpload, bytes: item.uploaded, size: item.size, status, cancelId: item.canCancel ? item.id : undefined }
			rows.push({
				id: 'upload-' + item.id,
				label: t('files', 'Upload'), icon: mdiUploadOutline, reversible: true,
				name: item.name,
				createdAt: item.createdAt,
				active: pending(status),
				...counts([entry]),
				entries: [entry],
				upload: true,
			})
		}
		for (const batch of batches.value) {
			const entries = batch.entries.value.map((e): ActivityEntry => {
				const transfer = byBatch.get(batch.id)?.get(e.path)
				return { path: e.path, undo: transfer?.undo ?? batch.undo.get(e.path), retryUpload: transfer?.retryUpload ?? batch.retryUploads.get(e.path), status: e.status, bytes: transfer?.uploaded ?? e.uploaded, size: e.size, error: e.error, folder: e.kind === 'directory', cancelId: transfer?.canCancel ? transfer.id : undefined }
			})
			const name = entries[0]?.path.split('/').filter(Boolean)[0] ?? ''
			rows.push({ id: batch.id, label: t('files', 'Upload'), icon: mdiUploadOutline, reversible: true, name, createdAt: batch.createdAt, active: !batch.completed.value, ...counts(entries), entries, upload: true })
		}
		return rows.sort((a, b) => Number(b.active) - Number(a.active) || b.createdAt - a.createdAt || (a.id < b.id ? 1 : a.id > b.id ? -1 : 0))
	})
	return { cards, activity, transfers }
}

export const statusLabel: Record<EntryStatus, string> = {
	queued: t('files', 'Waiting'),
	running: t('files', 'In progress'),
	uploading: t('files', 'Uploading'),
	assembling: t('files', 'Assembling file on the server'),
	retrying: t('files', 'Retrying'),
	succeeded: t('files', 'Completed'),
	finished: t('files', 'Uploaded'),
	failed: t('files', 'Failed'),
	conflict: t('files', 'Name conflict'),
	cancelled: t('files', 'Cancelled'),
	skipped: t('files', 'Skipped'),
	blocked: t('files', 'Blocked'),
	uncertain: t('files', 'Result unknown'),
}

const loggedErrorCodes = new Set<string>()

/**
 *
 * @param error Server error code or browser error message
 */
export function entryReason(error?: string) {
	if (!error) {
		return ''
	}

	const reasons: Record<string, string> = {
		invalid_operation_entry: t('files', 'Could not apply this action. Check the original file and its destination.'),
		upload_source_unavailable: t('files', 'Select the original file again to retry this upload.'),
		trash_unavailable: t('files', 'This storage cannot move the item to the trash.'),
		operation_cancelled: t('files', 'Cancelled'),
		undo_unavailable: t('files', 'The original item can no longer be restored safely.'),
		redo_unavailable: t('files', 'This operation cannot be reapplied safely.'),
		retry_unavailable: t('files', 'The original item cannot be verified for another attempt.'),
		restore_failed: t('files', 'Could not restore the deleted item.'),
		operation_batch_not_found: t('files', 'The operation is no longer in your history.'),
		client_mode: t('files', 'This server operation requires server execution mode.'),
		external_storage_changed: t('files', 'The external storage connection changed'),
		source_changed: t('files', 'The source file or folder changed'),
		source_identity_unavailable: t('files', 'Could not verify the source file or folder'),
		operation_path_unavailable: t('files', 'The original path is unavailable'),
		trash_snapshot_identity_unavailable: t('files', 'Could not verify the deleted item'),
		worker_interrupted: t('files', 'The server worker was interrupted'),
		operation_owner_unavailable: t('files', 'The account is unavailable'),
		requires_client_session: t('files', 'The storage requires an active session'),
		result_unknown: t('files', 'Could not confirm the operation status'),
		destination_changed: t('files', 'The destination file or folder changed'),
		file_busy: t('files', 'The files are locked'),
		operation_locked: t('files', 'The files are locked'),
		operation_forbidden: t('files', 'Permission denied'),
		operation_not_found: t('files', 'The file does not exist anymore'),
		operation_conflict: t('files', 'A file or folder with that name already exists in this folder'),
		insufficient_storage: t('files', 'Not enough free space'),
		operation_failed: t('files', 'File operation failed'),
		operation_result_uncertain: t('files', 'Could not confirm the operation status'),
	}
	if (Object.prototype.hasOwnProperty.call(reasons, error)) {
		return reasons[error]
	}
	// Session operations can already carry a translated error from the local executor.
	if (Object.values(reasons).includes(error)) {
		return error
	}
	// Keep machine codes useful for debugging without displaying them or logging raw paths.
	const code = /^[a-z][a-z0-9_]{0,80}$/.test(error) ? error : undefined
	if (code && !loggedErrorCodes.has(code)) {
		if (loggedErrorCodes.size >= 64) {
			loggedErrorCodes.clear()
		}
		loggedErrorCodes.add(code)
		logger.debug('Unrecognized file operation error', { code })
	}
	return reasons.operation_failed
}
