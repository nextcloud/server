<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div ref="root" class="file-activity">
		<NcButton
			ref="trigger"
			data-cy-files-upload-operations
			:aria-controls="panelId"
			:aria-expanded="open"
			:aria-label="t('files', 'File operations')"
			:aria-description="activeCount || issues ? triggerLabel : undefined"
			:title="triggerLabel"
			:variant="open || activeCount ? 'secondary' : 'tertiary'"
			@click="setOpen(!open)">
			<template #icon>
				<NcIconSvgWrapper :path="mdiFormatListChecks" :size="20" />
			</template>
			<span class="file-activity__trigger-label">{{ t('files', 'Operations') }}</span>
			<span
				v-if="activeCount || issues"
				class="file-activity__badge"
				:class="{ 'file-activity__badge--issue': !activeCount }"
				aria-hidden="true">{{ activeCount || issues }}</span>
		</NcButton>
		<aside
			v-show="open"
			:id="panelId"
			:aria-labelledby="panelId + '-title'"
			class="file-activity__panel"
			@pointerdown="automatic = false"
			@keydown="automatic = false"
			@wheel.passive="automatic = false"
			@keydown.esc.stop="setOpen(false)">
			<header>
				<h2 :id="panelId + '-title'" ref="heading" tabindex="-1">
					{{ t('files', 'File operations') }}
				</h2>
				<NcButton v-if="shownCards.length" variant="tertiary" :aria-label="t('files', 'Clear operations')" :title="t('files', 'Clear operations')" @click="clearAll">
					<template #icon><NcIconSvgWrapper :path="mdiPlaylistRemove" :size="18" /></template>
				</NcButton>
				<NcButton :aria-label="t('files', 'Close file operations')" variant="tertiary" @click="setOpen(false)">
					<template #icon>
						<NcIconSvgWrapper :path="mdiClose" :size="18" />
					</template>
				</NcButton>
			</header>
			<div class="file-activity__filters" role="group" :aria-label="t('files', 'Filter operations')">
				<button
					v-for="tab in filters"
					:key="tab.id"
					type="button"
					:aria-pressed="filter === tab.id"
					@click="filter = tab.id">
					{{ tab.label }}
				</button>
			</div>
			<div class="file-activity__body">
				<p v-if="activity.stale.value" role="status">
					{{ t('files', 'Could not refresh server operations') }}
					<button type="button" @click="activity.refresh()">
						{{ t('files', 'Retry') }}
					</button>
				</p>
				<div v-if="(transfers.isPreparing.value || transfers.isReading.value) && filter !== 'issues'" class="file-activity__preparing">
					<span role="status">{{ t('files', 'Preparing uploads') }}</span>
					<NcButton
						v-if="transfers.isReading.value"
						data-cy-files-upload-cancel-preparation
						variant="tertiary"
						:aria-label="t('files', 'Cancel upload preparation')"
						@click="transfers.cancelPreparation()">
						{{ t('files', 'Cancel') }}
					</NcButton>
				</div>
				<ul v-if="open && visible.length" class="file-activity__list">
					<FileActivityRow
						v-for="card in visible"
						:key="card.id"
						:card="card"
						:next-page="!!card.serverId && activity.pages.value.get(card.serverId)?.next != null"
						:previous-page="Boolean(card.serverId && activity.pages.value.get(card.serverId)?.back.length)"
						@page="card.serverId && activity.changePage(card.serverId, $event)"
						@manage="(action, entry) => manage(card, action, entry)"
						:failed-load="activity.detailError.value.has(card.id)"
						@expand="card.serverId && activity.expand(card.serverId, $event)"
						@cancel="transfers.cancel" />
				</ul>
				<p v-else-if="!transfers.isPreparing.value && !transfers.isReading.value" class="file-activity__empty" role="status">
					{{ emptyText }}
				</p>
			</div>
		</aside>
	</div>
</template>

<script setup lang="ts">
import type { ActivityCard, ActivityEntry } from '../composables/useOperationCards.ts'

import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { generateOcsUrl } from '@nextcloud/router'
import { getSharingToken } from '@nextcloud/sharing/public'
import { dismissOperation } from '../store/operationActivity.ts'
import { pinia } from '../store/index.ts'
import { useUserConfigStore } from '../store/userconfig.ts'
import { mdiClose, mdiFormatListChecks, mdiPlaylistRemove } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { getUploader } from '@nextcloud/files/upload'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import FileActivityRow from './FileActivityRow.vue'
import { retryUploadedFiles } from '../services/retryUploadedFiles.ts'
import { operationRequestId, runFileOperationBatch } from '../services/fileOperationBatches.ts'
import { keyboardHistory } from '../store/operationKeyboardHistory.ts'
import { entryReason, useOperationCards } from '../composables/useOperationCards.ts'

const panelId = 'files-operation-activity'
const { cards, activity, transfers } = useOperationCards(getUploader())
const open = ref(false)
const automatic = ref(false)
const busy = new Set<string>()
const shownCards = computed(() => cards.value.filter((card) => !activity.dismissed.value.has(card.id)))
const config = useUserConfigStore(pinia)
const endpoint = generateOcsUrl('apps/files/api/v1/operation-batches')
type Command = 'forget' | 'undo' | 'redo' | 'retry'
const startedAt = Date.now()
watch(() => shownCards.value.filter((c) => c.active).map((c) => c.id), (active, old = []) => {
	if (!config.userConfig.operation_auto_open) {
		return
	}
	if (!open.value && active.some((id) => !old.includes(id) && shownCards.value.some((c) => c.id === id && c.createdAt >= startedAt - 1000))) {
		filter.value = 'active'
		automatic.value = true
		open.value = true
	} else if (automatic.value && !active.length) {
		open.value = false
		automatic.value = false
	}
})
const root = ref<HTMLElement>()
const heading = ref<HTMLHeadingElement>()
const trigger = ref<InstanceType<typeof NcButton>>()
const filter = ref<'all' | 'active' | 'issues'>('all')
const filters = [
	{ id: 'all', label: t('files', 'All') },
	{ id: 'active', label: t('files', 'Active') },
	{ id: 'issues', label: t('files', 'Needs attention') },
] as const
const activeCount = computed(() => shownCards.value.filter((c) => c.active).length)
const issues = computed(() => shownCards.value.filter((c) => c.issues > 0).length)
const triggerLabel = computed(() => activeCount.value
	? t('files', 'File operations, {count} active', { count: activeCount.value })
	: issues.value ? t('files', 'Needs attention ({count})', { count: issues.value }) : t('files', 'File operations'))
const visible = computed(() => shownCards.value.filter((c) => filter.value === 'all' || (filter.value === 'active' ? c.active : c.issues > 0)))
const emptyText = computed(() => filter.value === 'active'
	? t('files', 'No active operations')
	: filter.value === 'issues' ? t('files', 'No operations need attention') : t('files', 'No recent operations'))
/**
 *
 * @param expanded Requested panel visibility
 */
async function setOpen(expanded: boolean) {
	automatic.value = false
	open.value = expanded
	await nextTick()
	if (open.value) {
		heading.value?.focus()
		void activity.refresh()
	} else {
		(trigger.value?.$el as HTMLElement | undefined)?.focus()
	}
}
/**
 *
 * @param event Pointer event on the document
 */
function outside(event: Event) {
	if (open.value && event.target instanceof Node && !root.value?.contains(event.target)) {
		open.value = false
	}
}
function forgetLocal(card: ActivityCard) {
	if (card.upload) {
		for (const entry of card.entries) {
			if (entry.cancelId !== undefined) {
				transfers.cancel(entry.cancelId)
			}
		}
	}
	window.dispatchEvent(new CustomEvent('files:stop-local-operation', { detail: card.id }))
	dismissOperation(card.id)
	for (const entry of card.entries) {
		if (entry.serverId) {
			dismissOperation(entry.serverId)
		}
	}
}

async function clearAll() {
	if (busy.has('*') || !window.confirm(t('files', 'Clear your operation history and stop queued items? Operations already in progress may finish.'))) {
		return
	}
	busy.add('*')
	const snapshot = shownCards.value.slice()
	try {
		if (getCurrentUser() && !getSharingToken()) {
			await axios.delete(endpoint)
		}
		for (const card of snapshot) {
			forgetLocal(card)
		}
		await activity.refresh()
	} catch {
		showError(t('files', 'Could not clear the operation history'))
	} finally {
		busy.delete('*')
	}
}

async function manage(card: ActivityCard, action: Command, entry?: ActivityEntry) {
	if (busy.has('*') || busy.has(card.id)) {
		return
	}
	if (action === 'forget' && card.active && !window.confirm(t('files', 'Remove this operation and stop the remaining items?'))) {
		return
	}
	busy.add(card.id)
	try {
		const selected = entry ? [entry] : card.entries
		if (card.upload && action === 'retry') {
			await retryUploadedFiles(selected.filter((item) => ['failed', 'conflict', 'blocked', 'skipped'].includes(item.status)))
			return
		}
		const ids = card.serverId ? [card.serverId] : [...new Set(selected.map((e) => e.serverId).filter((id): id is string => !!id))]
		const localEntries = card.serverId ? [] : selected.filter((item) => !item.serverId)
		if (getSharingToken() && action !== 'forget') {
			showError(t('files', 'This operation has no server receipt to verify the original file.'))
			return
		}
		for (const id of ids) {
			if (getSharingToken()) {
				continue
			}
			const url = endpoint + '/' + encodeURIComponent(id)
			if (action === 'forget') {
				await axios.delete(url)
			} else {
				const { data } = await axios.post(url + '/' + action, { requestId: operationRequestId(), ordinal: entry?.ordinal })
				if (!entry && action !== 'retry' && data.ocs.data.id) {
					keyboardHistory.reverse(card.id, data.ocs.data.id)
				}
			}
		}
		if (action !== 'forget' && localEntries.length) {
			const eligible = localEntries.filter((e) => action === 'retry'
				? ['failed', 'conflict', 'blocked', 'skipped'].includes(e.status)
				: ['succeeded', 'finished'].includes(e.status))
			const commands = eligible.map((e) => action === 'retry' ? e.retry : e.receipt ? { receipt: e.receipt } : e.undo)
			if (!commands.some(Boolean)) {
				showError(t('files', 'This operation has no server receipt to verify the original file.'))
				return
			}
			const requestId = operationRequestId()
			const results = await runFileOperationBatch(card.operation ?? 'delete', eligible.map((e, index) => ({
				source: e.destination ?? e.path,
				destination: e.destination ? e.path : undefined,
				...(!commands[index] && { status: 'failed' as const, error: 'undo_unavailable' }),
			})), async () => { throw new Error('Missing receipt') }, async () => {
				window.dispatchEvent(new Event('files:operation-refresh'))
			}, { requestId, action, commands })
			if (!entry && action !== 'retry' && results.some((result) => result.status === 'succeeded')) {
				keyboardHistory.reverse(card.id, requestId)
			}
			const failure = results.find((result) => result.error)
			if (failure) {
				showError(entryReason(failure.error))
			}
		}
		if (action === 'forget') {
			forgetLocal(card)
		}
		await activity.refresh()
	} catch (error) {
		const code = (error as { response?: { data?: { ocs?: { data?: { code?: string } } } } }).response?.data?.ocs?.data?.code
		showError(entryReason(code) || t('files', 'Could not apply this action. Check the original file and its destination.'))
	} finally {
		busy.delete(card.id)
	}
}

function shortcut(event: KeyboardEvent) {
	const target = event.target as HTMLElement | null
	if (event.defaultPrevented || event.repeat || !(event.ctrlKey || event.metaKey) || event.altKey || (event.code !== 'KeyZ' && event.key.toLowerCase() !== 'z')
		|| target?.closest('input, textarea, [contenteditable=true], [role=textbox], [role=dialog], #app-sidebar')) {
		return
	}
	const action = event.shiftKey ? 'redo' : 'undo'
	const card = keyboardHistory.select(shownCards.value, action)
	if (card) {
		event.preventDefault()
		void manage(card, action)
	}
}
onMounted(() => {
	document.addEventListener('pointerdown', outside)
	document.addEventListener('keydown', shortcut)
})
onBeforeUnmount(() => document.removeEventListener('keydown', shortcut))
onBeforeUnmount(() => document.removeEventListener('pointerdown', outside))
</script>

<style lang="scss" scoped>
.file-activity {
	flex-shrink: 0;
	&__badge {
		display: inline-grid; place-items: center; min-width: 1.35em; height: 1.35em;
		margin-inline-start: 4px; padding-inline: 3px; border-radius: var(--border-radius-pill);
		background: var(--color-primary-element); color: var(--color-primary-element-text);
		font-size: .85em; font-variant-numeric: tabular-nums;
		&--issue { background: var(--color-error); color: var(--color-main-background); }
	}
	&__panel {
		position: absolute; z-index: 55; inset-block-start: calc(100% + 4px); inset-inline-end: 4px;
		width: min(440px, calc(100% - 8px)); max-height: min(65dvh, 37rem);
		display: flex; flex-direction: column; padding: 8px; border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large); background: var(--color-main-background);
		color: var(--color-main-text); box-shadow: 0 6px 24px var(--color-box-shadow);
		header { display: flex; align-items: center; justify-content: space-between; padding-inline-start: 8px; }
		h2 { flex: 1; margin: 0; font-size: 1.14rem; font-weight: 650; }
	}
	&__filters {
		display: flex; gap: 4px; padding: 4px 4px 8px; border-block-end: 1px solid var(--color-border);
		button { margin: 0; padding: 4px 10px; min-height: 32px; border: 0; background: transparent; color: var(--color-text-maxcontrast); }
		button[aria-pressed=true] { border-radius: var(--border-radius-pill); background: var(--color-primary-element-light); color: var(--color-primary-element-light-text); }
	}
	&__body { min-height: 0; padding: 2px; overflow-y: auto; overscroll-behavior: contain; }
	&__list { list-style: none; margin: 0; padding: 2px 0; }
	&__empty { padding: 20px 10px; text-align: center; color: var(--color-text-maxcontrast); }
	&__preparing { padding: 6px 10px; display: flex; justify-content: space-between; align-items: center; }
}
@media (max-width: 1000px) {
	.file-activity__trigger-label { display: none; }
}
</style>
