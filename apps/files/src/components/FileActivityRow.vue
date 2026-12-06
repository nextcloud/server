<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<li class="activity-row" :class="{ 'activity-row--active': card.active }">
		<div class="activity-row__heading">
			<button
				class="activity-row__summary"
				type="button"
				:aria-expanded="open"
				@click="toggle">
				<span class="activity-row__icon" :class="{ 'activity-row__icon--busy': card.active, 'activity-row__icon--issue': card.issues > 0 }">
					<NcIconSvgWrapper :path="card.icon" :size="18" />
				</span>
				<span class="activity-row__text">
					<strong>{{ card.label }}</strong>
					<bdi v-if="card.name" :title="card.name">{{ basename(card.name) }}</bdi>
				</span>
				<span class="activity-row__tail">
					<span>{{ countText }}</span>
					<NcIconSvgWrapper :path="open ? mdiChevronUp : mdiChevronDown" :size="16" />
				</span>
			</button>
			<button class="activity-row__action" type="button" :aria-label="t('files', 'Remove operation')" :title="t('files', 'Remove operation')" @click="$emit('manage', 'forget')">
				<NcIconSvgWrapper :path="mdiClose" :size="16" />
			</button>
		</div>
		<div v-if="singleTransfer" class="activity-row__transfer">
			<template v-if="singleTransfer.status === 'uploading' && singleTransfer.size">
				<progress :aria-label="card.name" :max="singleTransfer.size" :value="singleTransfer.bytes ?? 0" />
				<span>{{ bytesText(singleTransfer) }}</span>
			</template>
			<span v-else>{{ statusLabel[singleTransfer.status] }}</span>
			<button
				v-if="singleTransfer.cancelId !== undefined"
				type="button"
				data-cy-files-upload-cancel
				@click="$emit('cancel', singleTransfer.cancelId)">
				{{ t('files', 'Cancel') }}
			</button>
		</div>
		<div v-if="open" class="activity-row__details">
			<div class="activity-row__commands">
				<button v-if="card.reversible && card.done > card.issues" type="button" @click="$emit('manage', card.action === 'undo' ? 'redo' : 'undo')">
					{{ card.action === 'undo' ? t('files', 'Redo') : t('files', 'Undo') }}
				</button>
				<button v-if="card.issues" type="button" @click="$emit('manage', 'retry')">{{ t('files', 'Retry') }}</button>
			</div>
			<p v-if="failedLoad" role="status">
				{{ t('files', 'Could not load operation details') }}
				<button type="button" @click="$emit('expand', true)">
					{{ t('files', 'Retry') }}
				</button>
			</p>
			<p v-else-if="!card.entries.length">
				{{ card.total ? t('files', 'Loading…') : t('files', 'No files') }}
			</p>
			<ul v-if="card.entries.length">
				<li v-for="{ entry, depth, label } in visible.slice(0, limit)" :key="entry.index" :data-state="entry.status" :title="statusLabel[entry.status]" :style="{ marginInlineStart: Math.min(depth, 5) * 10 + 'px' }">
					<div class="activity-row__item">
						<button
							v-if="entry.folder"
							type="button"
							:aria-expanded="!folded.includes(entry.path)"
							@click="fold(entry.path)">
							<NcIconSvgWrapper :path="folded.includes(entry.path) ? mdiFolderOutline : mdiFolderOpenOutline" :size="16" />
							<bdi>{{ label }}</bdi>
						</button>
						<bdi v-else>{{ label || card.label }}</bdi>
						<span class="hidden-visually">{{ statusLabel[entry.status] }}</span>
					</div>
					<small v-if="entry.destination"><span aria-hidden="true">→ </span><bdi>{{ entry.destination }}</bdi></small>
					<div class="activity-row__commands">
						<button v-if="card.reversible && ['finished', 'succeeded'].includes(entry.status)" type="button" :aria-label="card.action === 'undo' ? t('files', 'Redo') : t('files', 'Undo')" @click="$emit('manage', card.action === 'undo' ? 'redo' : 'undo', entry)">
							<NcIconSvgWrapper :path="card.action === 'undo' ? mdiRedo : mdiUndo" :size="16" />
						</button>
						<button v-if="['failed', 'conflict', 'blocked', 'skipped'].includes(entry.status)" type="button" :aria-label="t('files', 'Retry')" @click="$emit('manage', 'retry', entry)">
							<NcIconSvgWrapper :path="mdiRefresh" :size="16" />
						</button>
					</div>
					<small v-if="entry.error" class="activity-row__reason">{{ entryReason(entry.error) }}</small>
					<template v-if="!singleTransfer && entry.status === 'uploading' && entry.size">
						<progress :aria-label="entry.path" :max="entry.size" :value="entry.bytes ?? 0" />
						<small>{{ bytesText(entry) }}</small>
					</template>
					<button v-if="!singleTransfer && entry.cancelId !== undefined" type="button" @click="$emit('cancel', entry.cancelId)">
						{{ t('files', 'Cancel') }}
					</button>
				</li>
			</ul>
			<button v-if="previousPage" type="button" @click="$emit('page', 'previous')">{{ t('files', 'Previous') }}</button>
			<button v-if="nextPage && visible.length <= limit" type="button" @click="$emit('page', 'next')">{{ t('files', 'Next') }}</button>
			<button v-if="visible.length > limit" type="button" @click="limit += 40">
				{{ t('files', 'Show more') }}
			</button>
		</div>
	</li>
</template>

<script setup lang="ts">
import type { ActivityCard, ActivityEntry } from '../composables/useOperationCards.ts'

import { mdiClose, mdiRedo, mdiRefresh, mdiUndo, mdiChevronDown, mdiChevronUp, mdiFolderOpenOutline, mdiFolderOutline } from '@mdi/js'
import { formatFileSize } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, ref } from 'vue'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { entryReason, statusLabel } from '../composables/useOperationCards.ts'

const props = defineProps<{ card: ActivityCard, failedLoad?: boolean, nextPage?: boolean, previousPage?: boolean }>()
const emit = defineEmits<{ (e: 'manage', action: 'undo' | 'redo' | 'retry' | 'forget', entry?: ActivityEntry): void, (e: 'page', direction: 'next' | 'previous'): void, (e: 'expand', open: boolean): void, (e: 'cancel', id: number): void }>()
const open = ref(false)
const limit = ref(40)
const folded = ref<string[]>([])
const basename = (path: string) => path.split('/').filter(Boolean).at(-1) ?? path
const singleTransfer = computed(() => props.card.upload && props.card.active && props.card.entries.length === 1 ? props.card.entries[0] : undefined)
const countText = computed(() => {
	const c = props.card
	if (c.active && c.total === 1) {
		return c.entries[0] ? statusLabel[c.entries[0].status] : t('files', 'In progress')
	}
	if (c.issues > 0) {
		return t('files', 'Needs attention ({count})', { count: c.issues })
	}
	return c.total > 1
		? t('files', '{done} of {total}', { done: c.done, total: c.total })
		: c.entries[0] ? statusLabel[c.entries[0].status] : t('files', 'Completed')
})
/**
 *
 * @param entry Upload with byte counters
 */
function bytesText(entry: ActivityEntry) {
	return t('files', '{sent} of {total}', { sent: formatFileSize(entry.bytes ?? 0, true), total: formatFileSize(entry.size ?? 0, true) })
}
/**
 *
 * @param path Directory path within this upload
 */
function fold(path: string) {
	folded.value = folded.value.includes(path) ? folded.value.filter((p) => p !== path) : [...folded.value, path]
}
const visible = computed(() => {
	const rows = props.card.entries.map((entry, index) => ({ ...entry, index }))
	if (props.card.upload) {
		// Put a directory before its descendants, even when parallel uploads reported in a different order.
		rows.sort((a, b) => {
			const left = a.path.split('/'), right = b.path.split('/')
			for (let i = 0; i < Math.min(left.length, right.length); i++) {
				if (left[i] !== right[i]) {
					return left[i]! < right[i]! ? -1 : 1
				}
			}
			return left.length - right.length
		})
	}
	return rows.filter((entry) => !folded.value.some((dir) => entry.path.startsWith(dir + '/'))).map((entry) => ({
		entry,
		depth: props.card.upload ? entry.path.split('/').filter(Boolean).length - 1 : 0,
		label: props.card.upload ? basename(entry.path) : entry.path,
	}))
})
/**
 *
 */
function toggle() {
	open.value = !open.value
	emit('expand', open.value)
}
onBeforeUnmount(() => {
	if (open.value) {
		emit('expand', false)
	}
})
</script>

<style lang="scss" scoped>
.activity-row {
	border-radius: var(--border-radius-large);
	margin: 4px 2px;
	&--active { box-shadow: inset 0 0 0 2px var(--color-primary-element); }
	&__heading { display: flex; align-items: center; padding-inline: 3px; }
	&__action, &__commands button { margin: 0; min-height: 32px; min-width: 32px; padding: 4px; background: transparent; border: 0; }
	&__commands { display: flex; gap: 4px; justify-content: flex-end; }
	button:focus-visible { outline: 2px solid var(--color-main-text); outline-offset: -3px; }
	border-block-end: 1px solid var(--color-border);
	&:last-child { border-block-end: 0; }
	&__summary {
		display: flex;
		align-items: center;
		gap: 10px;
		flex: 1; min-width: 0;
		min-height: 52px;
		margin: 0;
		padding: 7px 10px;
		border: 0;
		border-radius: var(--border-radius);
		background: transparent;
		text-align: start;
		color: var(--color-main-text);
		&:hover, &:focus-visible { background: var(--color-background-hover); }
	}
	&__icon {
		flex: 0 0 30px;
		height: 30px;
		display: grid;
		place-items: center;
		border-radius: 50%;
		color: var(--color-text-maxcontrast);
		background: var(--color-background-dark);
		&--busy { background: var(--color-primary-element-light); color: var(--color-primary-element-light-text); }
		&--issue { color: var(--color-error-text); }
	}
	&__text {
		display: grid; flex: 1; min-width: 0;
		bdi { color: var(--color-text-maxcontrast); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
	}
	&__tail { display: flex; align-items: center; gap: 5px; font-size: .85em; font-variant-numeric: tabular-nums; color: var(--color-text-maxcontrast); }
	&__transfer, &__details { margin: 0 10px 8px; padding: 6px 8px; }
	&__transfer { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: .9em; }
	progress { width: 100%; height: 5px; accent-color: var(--color-primary-element); }
	&__details {
		background: var(--color-background-hover); border-radius: var(--border-radius); overflow-wrap: anywhere;
		ul { list-style: none; padding: 0; margin: 0; }
		li {
			border: 1px solid var(--color-border-maxcontrast); border-inline-start-width: 4px;
			padding: 7px 9px; margin-block: 5px; border-radius: var(--border-radius);
			background: var(--color-main-background);
			&[data-state="succeeded"], &[data-state="finished"] { border-color: var(--color-success); }
			&[data-state="queued"] { border-color: var(--color-info, #388ad8); }
			&[data-state="running"], &[data-state="uploading"], &[data-state="assembling"], &[data-state="retrying"] { border-color: var(--color-warning); }
			&[data-state="failed"], &[data-state="blocked"], &[data-state="conflict"] { border-color: var(--color-error); }
			&[data-state="skipped"], &[data-state="cancelled"] { border-color: var(--color-text-maxcontrast); }
			&[data-state="uncertain"] { border-color: #9c75c6; }
		}
		small { display: block; color: var(--color-text-maxcontrast); }
		.activity-row__reason { color: var(--color-error-text); }
	}
	&__item {
		display: flex; justify-content: space-between; align-items: baseline; gap: 8px;
		span:last-child { color: var(--color-text-maxcontrast); font-size: .85em; }
		button { display: inline-flex; align-items: center; gap: 4px; max-width: 100%; text-align: start; }
	}
}
</style>
