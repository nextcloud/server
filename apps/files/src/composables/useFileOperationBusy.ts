/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode } from '@nextcloud/files'
import type { OCSResponse } from '@nextcloud/typings/ocs'

import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import { getSharingToken } from '@nextcloud/sharing/public'
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { davResource } from '../services/fileOperationBatches.ts'
import { useSelectionStore } from '../store/selection.ts'

type BusyResponse = { busy: string[] }
type VisibleNode = Pick<INode, 'source' | 'encodedSource'>

const chunkSize = 100
const pollInterval = 3000

/**
 * Read reservations in the viewer's DAV namespace, including shared resources.
 *
 * @param nodes Nodes in the current file list
 * @param shareToken Token for a public file list, otherwise null
 * @param signal Cancellation signal for a changed or closed view
 */
export async function fetchFileOperationBusy(nodes: readonly VisibleNode[], shareToken: string | null, signal: AbortSignal) {
	const sources = new Map<string, string>()
	for (const node of nodes) {
		if (node.encodedSource && davResource(node.encodedSource, shareToken, true) !== undefined) {
			sources.set(node.encodedSource, node.source)
		}
	}

	const endpoint = shareToken
		? generateUrl('/apps/files/public-operation-busy/' + encodeURIComponent(shareToken))
		: generateOcsUrl('apps/files/api/v1/operation-batches/busy')
	const busy = new Set<string>()
	const encoded = [...sources.keys()]
	for (let offset = 0; offset < encoded.length; offset += chunkSize) {
		const entries = encoded.slice(offset, offset + chunkSize)
		const requested = new Set(entries)
		const { data } = await axios.post<BusyResponse | OCSResponse<BusyResponse>>(endpoint, { entries }, { signal })
		const response = 'ocs' in data ? data.ocs.data : data
		for (const source of response.busy) {
			if (requested.has(source)) {
				busy.add(sources.get(source)!)
			}
		}
	}
	return busy
}

/**
 * Keep a single current snapshot of busy rows and refresh the list as reservations end.
 *
 * @param scope Current folder and view key
 * @param nodes Nodes in the current file list
 */
export function useFileOperationBusy(scope: () => string, nodes: () => readonly VisibleNode[]) {
	const selectionStore = useSelectionStore()
	const activity = ref(0)
	let request: AbortController | undefined
	let timer: number | undefined
	let nextPoll = 0
	let supported = true

	/**
	 * Update the snapshot without interrupting an in-flight poll.
	 */
	async function poll() {
		const shareToken = getSharingToken() ?? null
		if (request || !supported || Date.now() < nextPoll || document.hidden || (!shareToken && !getCurrentUser())) {
			return
		}
		const listed = nodes()
		if (listed.length === 0 && selectionStore.serverBusy.size === 0) {
			return
		}
		const view = scope()
		const controller = new AbortController()
		request = controller
		try {
			const busy = await fetchFileOperationBusy(listed, shareToken, controller.signal)
			if (controller.signal.aborted || scope() !== view) {
				return
			}
			const ended = [...selectionStore.serverBusy].some((source) => !busy.has(source))
			selectionStore.setServerBusy(busy)
			if (ended) {
				activity.value++
			}
		} catch (error) {
			const status = (error as { response?: { status: number } })?.response?.status
			if (!controller.signal.aborted && scope() === view && (status === 401 || status === 403 || status === 404)) {
				supported = status !== 404
				selectionStore.setServerBusy(new Set())
			}
		} finally {
			if (request === controller) {
				request = undefined
				// Keep large folders below the endpoint's per-user limit.
				nextPoll = Date.now() + Math.max(pollInterval, 500 * Math.ceil(listed.length / chunkSize))
			}
		}
	}

	/**
	 * Invalidate an outstanding request and its snapshot when the view changes.
	 */
	function reset() {
		request?.abort()
		request = undefined
		nextPoll = 0
		selectionStore.setServerBusy(new Set())
	}

	/**
	 * Catch up immediately after returning to the tab.
	 */
	function resumePolling() {
		nextPoll = 0
		void poll()
	}

	onMounted(() => {
		timer = window.setInterval(poll, 1000)
		document.addEventListener('visibilitychange', resumePolling)
		void poll()
	})
	onBeforeUnmount(() => {
		window.clearInterval(timer)
		document.removeEventListener('visibilitychange', resumePolling)
		reset()
	})
	watch(scope, () => {
		reset()
		void poll()
	})
	watch(() => nodes().length > 0, (ready) => {
		if (ready) {
			void poll()
		}
	})

	return activity
}
