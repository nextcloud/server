/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { OCSResponse } from '@nextcloud/typings/ocs'

import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { showError, showInfo, showSuccess } from '@nextcloud/dialogs'
import { defaultRemoteURL } from '@nextcloud/files/dav'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { logger } from '../logger.ts'

type DeletedTrashEntry = { source: string, fileId: number }
type TrashCleanupResult
	= | { type: 'native-empty' }
		| { type: 'refresh-trash' }
		| { type: 'server-items', entries: DeletedTrashEntry[] }
		| { type: 'unavailable' }

type ServerTrashBatch = {
	id: string
	status: 'queued' | 'running' | 'completed'
	total?: number
	counts?: Record<string, number>
	entries: Array<{ source: string, fileId: number | null, status: string }>
}

const batchEndpoint = () => generateOcsUrl('apps/files/api/v1/operation-batches')

/**
 * Empty the trashbin using the configured execution mode.
 */
export async function emptyTrash(): Promise<TrashCleanupResult> {
	let snapshot: ServerTrashBatch
	const requestId = crypto.randomUUID?.()
		?? [...crypto.getRandomValues(new Uint8Array(16))].map((byte) => byte.toString(16).padStart(2, '0')).join('')
	const createdAt = Date.now()
	const preparing = (status: 'running' | 'failed' | 'accepted') => window.dispatchEvent(new CustomEvent('files:trash-cleanup', { detail: { id: requestId, status, createdAt } }))
	preparing('running')
	try {
		const { data } = await axios.post<OCSResponse<ServerTrashBatch>>(batchEndpoint() + '/empty-trash', { requestId, compact: true })
		snapshot = data.ocs.data
		window.dispatchEvent(new CustomEvent('files:server-trash-updated', { detail: snapshot }))
		preparing('accepted')
	} catch (error) {
		const response = (error as { response?: { status: number, data?: OCSResponse<{ code?: string }> } } | null)?.response
		const code = response?.data?.ocs?.data?.code
		if (response?.status === 409 && code === 'client_mode') {
			return emptyTrashInBrowser(requestId)
		}
		if (response?.status === 409 && code === 'requires_client_session') {
			showError(t('files_trashbin', 'This trash cannot be emptied in server mode'))
		} else if (response && response.status >= 400 && response.status < 500) {
			showError(t('files_trashbin', 'Failed to empty deleted files'))
		} else {
			showError(t('files_trashbin', 'Could not confirm the trash cleanup status'))
		}
		preparing('failed')
		logger.error('Could not schedule trash cleanup', { error })
		return { type: 'unavailable' }
	}

	const deleted = new Map<string, DeletedTrashEntry>()
	try {
		const url = batchEndpoint() + '/' + encodeURIComponent(snapshot.id)
		if (snapshot.status !== 'completed' && (snapshot.total ?? snapshot.entries.length) > 0) {
			showInfo(t('files_trashbin', 'Emptying deleted files on the server'))
		}
		let consecutiveErrors = 0
		while (true) {
			for (const { source, fileId, status } of snapshot.entries) {
				if (status === 'succeeded' && fileId !== null) {
					deleted.set(source, { source, fileId })
				}
			}
			if (snapshot.status === 'completed' || (snapshot.total ?? snapshot.entries.length) === 0) {
				break
			}
			await new Promise((resolve) => setTimeout(resolve, 1000))
			try {
				const { data } = await axios.get<OCSResponse<ServerTrashBatch>>(url, { params: { compact: 1 } })
				snapshot = data.ocs.data
				consecutiveErrors = 0
			} catch (error) {
				if (++consecutiveErrors >= 3) {
					throw error
				}
			}
		}
		if (snapshot.counts?.uncertain || snapshot.entries.some(({ status }) => status === 'uncertain')) {
			showError(t('files_trashbin', 'Could not confirm the trash cleanup status'))
		} else if (Object.entries(snapshot.counts ?? {}).some(([status, count]) => status !== 'succeeded' && count > 0) || snapshot.entries.some(({ status }) => status !== 'succeeded')) {
			showError(t('files_trashbin', 'Some files could not be permanently deleted'))
		} else {
			showSuccess(t('files_trashbin', 'Files from the cleanup request have been permanently deleted'))
		}
	} catch (error) {
		showError(t('files_trashbin', 'Could not confirm the trash cleanup status'))
		logger.error('Could not confirm trash cleanup status', { error, batchId: snapshot?.id })
	}
	window.dispatchEvent(new Event('files:server-trash-updated'))
	return snapshot.total !== undefined && !snapshot.entries.length
		? { type: 'refresh-trash' }
		: { type: 'server-items', entries: [...deleted.values()] }
}

/**
 * Use the native WebDAV collection DELETE for synchronous cleanup.
 */
async function emptyTrashInBrowser(id: string): Promise<TrashCleanupResult> {
	const createdAt = Date.now()
	const publish = (status: 'running' | 'succeeded' | 'failed') => {
		window.dispatchEvent(new CustomEvent('files:trash-cleanup', { detail: { id, status, createdAt } }))
	}
	publish('running')
	try {
		await axios.delete(`${defaultRemoteURL}/trashbin/${encodeURIComponent(getCurrentUser()!.uid)}/trash`)
		publish('succeeded')
		showSuccess(t('files_trashbin', 'All files have been permanently deleted'))
		return { type: 'native-empty' }
	} catch (error) {
		publish('failed')
		showError(t('files_trashbin', 'Failed to empty deleted files'))
		logger.error('Failed to empty deleted files', { error })
		return { type: 'unavailable' }
	}
}
