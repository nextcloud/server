/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { OCSResponse } from '@nextcloud/typings/ocs'
import type { FileOperation, FileOperationBatch, FileOperationResult, FileOperationStatus } from '../services/fileOperationBatches.ts'

import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { getSharingToken } from '@nextcloud/sharing/public'
import { onBeforeUnmount, onMounted, ref, shallowRef, triggerRef } from 'vue'

export interface ServerItem {
	ordinal: number
	source: string
	destination?: string | null
	status: FileOperationStatus
	error?: string | null
}
export interface ServerSummary {
	id: string
	operation: FileOperation
	action?: 'undo' | 'redo' | 'retry' | null
	emptyTrash?: boolean
	total: number
	createdAt: number
	updatedAt: number
	status: 'queued' | 'running' | 'completed'
	counts?: Partial<Record<FileOperationStatus, number>>
	first?: Pick<ServerItem, 'source' | 'destination'>
}

type LocalBatch = FileOperationBatch & { emptyTrash?: boolean }
const local = shallowRef(new Map<string, LocalBatch>())
const recentLimit = 50
// Survives switching between Files views and is discarded with the page session.
const dismissed = shallowRef(new Set<string>())
export function dismissOperation(id: string) {
	dismissed.value.add(id)
	triggerRef(dismissed)
}

/**
 *
 * @param batch Current page-local snapshot
 */
function remember(batch: LocalBatch) {
	local.value.set(batch.id, { ...batch, entries: batch.entries.slice() })
	if (batch.observedFinished) {
		const finished = [...local.value.values()].filter((item) => item.observedFinished).sort((a, b) => b.createdAt - a.createdAt)
		for (const item of finished.slice(recentLimit)) {
			local.value.delete(item.id)
		}
	}
	triggerRef(local)
}

// Browser jobs belong to the lifetime of the Files page, independently of display preferences.
window.addEventListener('file-operation-batch', ((event: CustomEvent<FileOperationBatch>) => remember(event.detail)) as EventListener)
window.addEventListener('file-operation-entry', ((event: CustomEvent<{ id: string, entry: FileOperationResult }>) => {
	const { id, entry } = event.detail
	const batch = local.value.get(id)
	if (batch) {
		batch.entries.splice(entry.ordinal, 1, entry)
		triggerRef(local)
	}
}) as EventListener)
window.addEventListener('files:trash-cleanup', ((event: CustomEvent<{ id: string, createdAt: number, status: FileOperationStatus | 'accepted' }>) => {
	const { id, createdAt, status } = event.detail
	if (status === 'accepted') {
		local.value.delete(id)
		triggerRef(local)
		return
	}
	remember({
		id,
		requestId: id,
		operation: 'delete',
		emptyTrash: true,
		mode: 'client',
		createdAt,
		observedFinished: status !== 'running',
		entries: [{ ordinal: 0, mode: 'client', source: '', status, updatedAt: Date.now() }],
	})
}) as EventListener)

/**
 *
 */
export function useOperationActivity() {
	const summaries = shallowRef<ServerSummary[]>([])
	const details = shallowRef(new Map<string, ServerItem[]>())
	const pages = shallowRef(new Map<string, { after: number, next: number | null, back: number[] }>())
	const detailError = shallowRef(new Set<string>())
	const stale = ref(false)
	const endpoint = generateOcsUrl('apps/files/api/v1/operation-batches')
	const controller = new AbortController()
	const fetching = new Set<string>()
	const expanded = new Set<string>()
	let polling = false
	let timer: ReturnType<typeof setTimeout>

	/**
	 *
	 * @param id Server batch visible to the current account
	 */
	async function fetchDetails(id: string, after = pages.value.get(id)?.after ?? -1, back = pages.value.get(id)?.back ?? []) {
		if (fetching.has(id) || controller.signal.aborted) {
			return
		}
		fetching.add(id)
		try {
			const { data } = await axios.get<OCSResponse<{ entries: ServerItem[], nextAfter?: number | null }>>(endpoint + '/' + encodeURIComponent(id) + '/entries', { params: { after, limit: 100 }, signal: controller.signal })
			if (!controller.signal.aborted) {
				details.value.set(id, data.ocs.data.entries)
				pages.value.set(id, { after, next: data.ocs.data.nextAfter ?? null, back })
				triggerRef(pages)
				detailError.value.delete(id)
				triggerRef(details)
				triggerRef(detailError)
			}
		} catch {
			if (!controller.signal.aborted) {
				detailError.value.add(id)
				triggerRef(detailError)
			}
		} finally {
			fetching.delete(id)
		}
	}

	/**
	 *
	 */
	async function refresh() {
		if (polling || controller.signal.aborted || document.hidden || !getCurrentUser() || getSharingToken()) {
			return
		}
		clearTimeout(timer)
		polling = true
		try {
			const { data } = await axios.get<OCSResponse<{ batches: ServerSummary[] }>>(endpoint, { signal: controller.signal })
			if (controller.signal.aborted) {
				return
			}
			const previous = new Map(summaries.value.map((s) => [s.id, s]))
			summaries.value = data.ocs.data.batches
			if (summaries.value.some((s) => s.status === 'completed' && s.action && previous.get(s.id)?.status !== 'completed')) {
				window.dispatchEvent(new Event('files:operation-refresh'))
			}
			const live = new Set(summaries.value.map((s) => s.id))
			for (const id of details.value.keys()) {
				if (!live.has(id)) {
					details.value.delete(id)
					pages.value.delete(id)
					detailError.value.delete(id)
				}
			}
			stale.value = false
			// A browser can lose the last poll after the worker has successfully committed.
			const uncertain = new Set([...local.value.values()].flatMap((b) => b.entries.filter((e) => e.status === 'uncertain').map((e) => e.serverBatchId)))
			await Promise.all(summaries.value.filter((s) => (expanded.has(s.id) || uncertain.has(s.id))
				&& (!details.value.has(s.id) || s.status !== 'completed' || previous.get(s.id)?.status !== 'completed' || detailError.value.has(s.id))).map((s) => fetchDetails(s.id)))
		} catch {
			if (!controller.signal.aborted) {
				stale.value = true
			}
		} finally {
			polling = false
			if (!controller.signal.aborted) {
				timer = setTimeout(refresh, summaries.value.some((s) => s.status !== 'completed') ? 3000 : 15000)
			}
		}
	}

	/**
	 *
	 * @param id Server batch visible to the current account
	 * @param open Whether the row is expanded
	 */
	function expand(id: string, open: boolean) {
		if (open) {
			expanded.add(id)
			if (!details.value.has(id) || detailError.value.has(id)) {
				void fetchDetails(id)
			}
		} else {
			expanded.delete(id)
		}
	}

	function onServerUpdate(event: Event) {
		const batch = (event as CustomEvent<ServerSummary | undefined>).detail
		if (batch?.id && batch.operation && getCurrentUser() && !getSharingToken()) {
			summaries.value = [batch, ...summaries.value.filter((row) => row.id !== batch.id)]
		}
		void refresh()
	}

	onMounted(() => {
		document.addEventListener('visibilitychange', refresh)
		window.addEventListener('files:server-trash-updated', onServerUpdate)
		void refresh()
	})
	onBeforeUnmount(() => {
		controller.abort()
		document.removeEventListener('visibilitychange', refresh)
		window.removeEventListener('files:server-trash-updated', onServerUpdate)
		clearTimeout(timer)
	})
	function changePage(id: string, direction: 'next' | 'previous') {
		const page = pages.value.get(id)
		if (!page) {
			return
		}
		if (direction === 'next' && page.next !== null) {
			void fetchDetails(id, page.next, [...page.back, page.after])
		} else if (direction === 'previous' && page.back.length) {
			void fetchDetails(id, page.back.at(-1), page.back.slice(0, -1))
		}
	}
	return { local, dismissed, summaries, details, detailError, stale, refresh, expand, pages, changePage }
}
