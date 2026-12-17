<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { INavigationEntry } from '../../types/navigation.d.ts'

import { mdiArrowDown, mdiArrowUp } from '@mdi/js'
import { n, t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import AppIcon from '../AppIcon.vue'

const props = withDefaults(defineProps<{
	app: INavigationEntry
	/**
	 * Edit mode: a click opens the reorder menu instead of following the link.
	 */
	isEditing?: boolean
	/** No previous tile, so Move before stays disabled. */
	isFirstInOrder?: boolean
	/** No next tile, so Move after stays disabled. */
	isLastInOrder?: boolean
	/**
	 * Administrator-configured default app. It stays in place, so it has no
	 * reorder actions.
	 */
	isOrderLocked?: boolean
	/** Ignore tile clicks, for example while a save is in flight. */
	isReorderDisabled?: boolean
	/** Id of the tile whose reorder menu is open. Null hides every menu. */
	openReorderMenuId?: string | null
	/** Box the reorder menu is positioned inside. */
	popoverBoundary?: HTMLElement | null
	/**
	 * Horizontal layout (icon beside the label) instead of the stacked tile.
	 * Used for the list of overflowing navigation actions.
	 */
	compact?: boolean
	/** When true, the link opens in a new tab with rel="noopener noreferrer". Used for external destinations (e.g. the app store). */
	newTab?: boolean
	/** When true, render the circle as an outline only (used for "More apps" / utility entries). */
	outlined?: boolean
	/**
	 * Roving-tabindex value. AppMenu sets this to 0 on the focused tile and
	 * -1 on all other tiles so only one stop is in the natural Tab order.
	 * Default -1 keeps tiles out of the Tab order when used standalone.
	 */
	tabindex?: number
}>(), {
	tabindex: -1,
	isEditing: false,
	isFirstInOrder: false,
	isLastInOrder: false,
	isOrderLocked: false,
	isReorderDisabled: false,
	openReorderMenuId: null,
	popoverBoundary: null,
})

const emit = defineEmits<{
	// Entries without an `href` render as a <button>, so consumers have to handle
	// the activation themselves (see AppMenuAction).
	(event: 'click', mouseEvent: MouseEvent): void
	// Move this tile toward the start of the app order.
	(event: 'moveForward'): void
	// Move this tile toward the end of the app order.
	(event: 'moveBackward'): void
	/** The tile asks to open its reorder menu, or null to close it. */
	(event: 'update:openReorderMenuId', id: string | null): void
}>()

const unreadLabel = computed(() => {
	if (!props.app.unread) {
		return undefined
	}
	return n(
		'core',
		'{count} notification',
		'{count} notifications',
		props.app.unread,
		{ count: props.app.unread },
	)
})

const reorderMenuLabel = computed(() => t('core', 'Reorder {app}', { app: props.app.name }))

const isReorderMenuOpen = computed({
	get: () => props.openReorderMenuId === props.app.id,
	set: (isShown: boolean) => {
		if (isShown) {
			emit('update:openReorderMenuId', props.isReorderDisabled ? null : props.app.id)
			return
		}
		// A sibling closing after the id moved on must not clear the new id.
		if (props.openReorderMenuId === props.app.id) {
			emit('update:openReorderMenuId', null)
		}
	},
})

/**
 * @param direction - -1 moves toward the start, 1 toward the end
 */
function moveApp(direction: -1 | 1) {
	if (props.isOrderLocked || (direction < 0 && props.isFirstInOrder) || (direction > 0 && props.isLastInOrder)) {
		return
	}
	isReorderMenuOpen.value = false
	if (direction < 0) {
		emit('moveForward')
	} else {
		emit('moveBackward')
	}
}
</script>

<template>
	<NcPopover
		v-if="props.isEditing"
		v-model:shown="isReorderMenuOpen"
		:boundary="popoverBoundary || undefined"
		placement="bottom-start"
		popupRole="menu"
		:disabled="props.isReorderDisabled || props.isOrderLocked"
		:class="{
			'app-item--order-locked': isOrderLocked,
		}"
		popoverBaseClass="app-item__move-popover-base">
		<template #trigger="trigger">
			<div
				class="app-item"
				:class="{
					'app-item--active': app.active,
					'app-item--outlined': outlined,
				}"
				v-bind="trigger.attrs"
				:tabindex="tabindex"
				:title="app.name"
				role="menuitem">
				<AppIcon :icon="app.icon" :outlined="outlined">
					<span
						v-if="app.unread"
						class="app-item__unread"
						aria-hidden="true" />
				</AppIcon>
				<span class="app-item__label">
					{{ app.name }}
					<span v-if="app.unread" class="hidden-visually">, {{ unreadLabel }}</span>
				</span>
			</div>
		</template>
		<div
			class="app-item__move-menu"
			role="menu"
			:aria-label="reorderMenuLabel">
			<NcButton
				variant="tertiary"
				alignment="start"
				wide
				role="menuitem"
				:disabled="isFirstInOrder || isOrderLocked"
				@click="moveApp(-1)">
				<template #icon>
					<NcIconSvgWrapper :path="mdiArrowUp" :size="20" />
				</template>
				{{ t('core', 'Move before') }}
			</NcButton>
			<NcButton
				variant="tertiary"
				alignment="start"
				wide
				role="menuitem"
				:disabled="isLastInOrder || isOrderLocked"
				@click="moveApp(1)">
				<template #icon>
					<NcIconSvgWrapper :path="mdiArrowDown" :size="20" />
				</template>
				{{ t('core', 'Move after') }}
			</NcButton>
		</div>
	</NcPopover>
	<component
		:is="app.href ? 'a' : 'button'"
		v-else
		class="app-item"
		:class="{
			'app-item--active': app.active,
			'app-item--compact': compact,
			'app-item--outlined': outlined,
		}"
		:type="app.href ? undefined : 'button'"
		:href="app.href || undefined"
		:target="newTab ? '_blank' : undefined"
		:rel="newTab ? 'noopener noreferrer' : undefined"
		:aria-current="app.active ? 'page' : undefined"
		:tabindex="tabindex"
		:title="app.name"
		role="menuitem"
		@click="$emit('click', $event)">
		<!-- @slot Icon of the entry, e.g. an AppActionIcon for navigation actions. -->
		<slot name="icon">
			<AppIcon :icon="app.icon" :outlined="outlined">
				<span
					v-if="app.unread"
					class="app-item__unread"
					aria-hidden="true" />
			</AppIcon>
		</slot>
		<span class="app-item__label">
			{{ app.name }}
			<span v-if="app.unread" class="hidden-visually">, {{ unreadLabel }}</span>
		</span>
	</component>
</template>

<style scoped lang="scss">
.app-item {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: var(--default-grid-baseline);
	// Keeps the grown circle and the focus ring off the tile's edge.
	padding-block: var(--default-grid-baseline);
	border-radius: var(--border-radius-element);
	text-decoration: none;
	color: var(--color-main-text);
	min-width: 0;
	// Reset the user-agent styles of the <button> flavour; no-ops for <a>.
	padding-inline: 0;
	border: none;
	background-color: transparent;
	font: inherit;
	cursor: pointer;
	width: 100%;

	// Inset ring instead of outline + offset: the offset version visibly
	// clips at the popover's rounded edge for items in the first/last row
	// or column. The inset shadow stays inside the tile's own bounds.
	&:focus-visible {
		outline: none;
		box-shadow: inset 0 0 0 2px var(--color-primary-element);
	}

	&:hover,
	&:focus-visible {
		--app-icon-scale: 1.08;
	}

	&:active {
		--app-icon-scale: 0.96;
	}

	&__unread {
		position: absolute;
		top: 0;
		inset-inline-end: 0;
		width: calc(var(--default-grid-baseline) * 3);
		height: calc(var(--default-grid-baseline) * 3);
		border-radius: 50%;
		background-color: var(--color-error);
		border: 2px solid var(--color-main-background);
		box-sizing: content-box;
	}

	&__label {
		font-size: 12px;
		line-height: 1.3;
		text-align: center;
		color: var(--color-main-text);
		// Needs a matching <html lang> to actually break with a hyphen.
		-webkit-hyphens: auto;
		hyphens: auto;
		word-break: normal;
		overflow-wrap: break-word;
		max-width: 100%;
		letter-spacing: -0.3px;
		padding-inline: var(--default-grid-baseline);
	}

	// Utility entries ("More apps", "App store") are subdued, they are not apps.
	&--outlined &__label {
		color: var(--color-text-maxcontrast);
	}

	// One-line list row with the icon inline, used outside the app grid where
	// there is horizontal room for the full label.
	&--compact {
		flex-direction: row;
		align-items: center;
		gap: calc(var(--default-grid-baseline) * 2);
		width: 100%;
		padding-inline: var(--default-grid-baseline);
		// The tile's grown icon would overflow a list row.
		--app-icon-circle-size: calc(var(--default-grid-baseline) * 8);
		--app-action-icon-size: calc(var(--default-grid-baseline) * 8);

		&:hover,
		&:focus-visible {
			background-color: var(--color-background-hover);
		}
	}

	&--compact &__label {
		font-size: var(--default-font-size);
		text-align: start;
		white-space: nowrap;
		hyphens: none;
		overflow: hidden;
		text-overflow: ellipsis;
		letter-spacing: normal;
	}
}

.app-item__move-menu {
	padding: var(--default-grid-baseline);
}
</style>
