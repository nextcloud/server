/*!
 * SPDX-FileCopyrightText: Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { INode } from '@nextcloud/files'
import { Permission } from '@nextcloud/files'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { onMounted, onBeforeUnmount, shallowRef } from 'vue'
import { handleCopyMoveNodesTo } from '../actions/moveOrCopyAction.ts'
import { canCopy, canMove, MoveCopyAction } from '../actions/moveOrCopyActionUtils.ts'
import { useActiveStore } from '../store/active.ts'
import { useFilesStore } from '../store/files.ts'
import { useSelectionStore } from '../store/selection.ts'
import { fetchNode } from '../services/WebdavClient.ts'

const format = 'application/x-nextcloud-files-selection'
const clipboard = shallowRef<{
	token: string
	method: MoveCopyAction.COPY | MoveCopyAction.MOVE
	nodes: INode[]
} | null>(null)

export function isCutSource(source: string) {
	return clipboard.value?.method === MoveCopyAction.MOVE && clipboard.value.nodes.some(node => node.source === source)
}

export function useFileClipboard() {
	const active = useActiveStore()
	const selection = useSelectionStore()
	const files = useFilesStore()
	let waitingForAdmission: string | null = null
	const pending = new Set<string>()

	function inList(event: ClipboardEvent) {
		const target = event.target
		return !event.defaultPrevented && target instanceof HTMLElement
			&& (target === document.body || Boolean(target.closest('[data-cy-files-content]')))
			&& !target.closest('input:not([type="checkbox"]), textarea, select, [role="textbox"], [role="dialog"]')
			&& !target.isContentEditable && !document.querySelector('[aria-modal="true"]')
			&& !window.getSelection()?.toString()
	}

	function capture(event: ClipboardEvent) {
		clipboard.value = null
		if (!inList(event) || !event.clipboardData || !selection.selected.length) {
			return
		}
		const nodes = files.getNodes(selection.selected)
		const cut = event.type === 'cut'
		if (nodes.length !== selection.selected.length || !nodes.every(node => node.fileid && node.root?.startsWith('/files/') && selection.isSelectable(node.source))
			|| !(cut ? canMove(nodes) : canCopy(nodes))) {
			return
		}
		const token = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('')
		event.clipboardData.setData(format, token)
		event.clipboardData.setData('text/plain', nodes.map(node => node.basename).join('\n'))
		clipboard.value = { token, method: cut ? MoveCopyAction.MOVE : MoveCopyAction.COPY, nodes }
		event.preventDefault()
	}

	async function paste(event: ClipboardEvent) {
		const clip = clipboard.value
		if (!inList(event) || !clip || event.clipboardData?.getData(format) !== clip.token) {
			return
		}
		event.preventDefault()
		const destination = active.activeFolder
		if (waitingForAdmission || pending.has(clip.token) || active.isFolderNavigating || active.activeView?.id !== 'files'
			|| !(destination.permissions & Permission.CREATE)) {
			return
		}
		waitingForAdmission = clip.token
		pending.add(clip.token)
		const releaseAdmission = () => {
			if (waitingForAdmission === clip.token) {
				waitingForAdmission = null
			}
		}
		try {
			// A new file may now occupy a path that was cut earlier.
			const resolved = await Promise.all(clip.nodes.map(async node => {
				if (!selection.isSelectable(node.source)) {
					return null
				}
				const current = await fetchNode(node.path).catch(() => null)
				return current?.fileid === node.fileid ? current : null
			}))
			const eligible = resolved.filter((node): node is NonNullable<typeof node> => node !== null)
			files.updateNodes(eligible)
			const results = eligible.length
				? await handleCopyMoveNodesTo(eligible, destination, clip.method, undefined, releaseAdmission)
				: []
			if (eligible.length !== clip.nodes.length || results.includes(false)) {
				showError(t('files', 'Move or copy operation failed'))
			}
			if (clipboard.value === clip && clip.method === MoveCopyAction.MOVE) {
				const moved = new Set(eligible.filter((_, i) => results[i] === true).map(node => node.source))
				const remaining = clip.nodes.filter(node => !moved.has(node.source))
				clipboard.value = remaining.length ? { ...clip, nodes: remaining } : null
			}
		} catch {
			showError(t('files', 'Move or copy operation failed'))
		} finally {
			pending.delete(clip.token)
			releaseAdmission()
		}
	}
	onMounted(() => {
		document.addEventListener('copy', capture)
		document.addEventListener('cut', capture)
		document.addEventListener('paste', paste)
	})
	onBeforeUnmount(() => {
		document.removeEventListener('copy', capture)
		document.removeEventListener('cut', capture)
		document.removeEventListener('paste', paste)
		clipboard.value = null
	})
}
