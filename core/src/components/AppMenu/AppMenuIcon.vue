<!--
 - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
 -->

<template>
	<span
		class="app-menu-icon"
		role="img"
		:aria-hidden="ariaHidden"
		:aria-label="ariaLabel"
		:style="iconStyle">
		<img class="app-menu-icon__icon" :src="app.icon" alt="">
		<IconDot v-if="app.unread" class="app-menu-icon__unread" :size="10" />
	</span>
</template>

<script setup lang="ts">
import type { INavigationEntry } from '../../types/navigation.d.ts'

import { n } from '@nextcloud/l10n'
import { computed } from 'vue'
import IconDot from 'vue-material-design-icons/CircleOutline.vue'

const props = defineProps<{
	app: INavigationEntry
}>()

// only hide if there are no unread notifications
const ariaHidden = computed(() => !props.app.unread ? 'true' : undefined)

const ariaLabel = computed(() => {
	if (!props.app.unread) {
		return undefined
	}

	return `${props.app.name} (${n('core', '{count} notification', '{count} notifications', props.app.unread, { count: props.app.unread })})`
})

// Icon for the masked glyph in forced-colors mode, like AppIcon.vue.
// Escaped so a crafted path cannot break out of the url() token.
const iconStyle = computed(() => ({
	'--app-icon-url': `url("${props.app.icon.replace(/["\\]/g, '\\$&')}")`,
}))
</script>

<style scoped lang="scss">
$icon-size: 20px;
$unread-indicator-size: 10px;

.app-menu-icon {
	box-sizing: border-box;
	position: relative;

	height: $icon-size;
	width: $icon-size;

	&__icon {
		transition: margin 0.1s ease-in-out;
		height: $icon-size;
		width: $icon-size;
		filter: var(--background-image-invert-if-bright);
		mask: var(--header-menu-icon-mask);
	}

	// <img> keeps its hardcoded fill in forced-colors mode and vanishes on a
	// light canvas, so paint the glyph from the background instead.
	@media (forced-colors: active) {
		&::before {
			content: '';
			position: absolute;
			inset: 0;
			background-color: CanvasText;
			mask: var(--app-icon-url) center / contain no-repeat;
		}

		&__icon {
			visibility: hidden;
		}
	}

	&__unread {
		color: var(--color-text-error);
		position: absolute;
		// Align the dot to the top right corner of the icon
		inset-block-end: calc($icon-size + ($unread-indicator-size / -2));
		inset-inline-end: calc($unread-indicator-size / -2);
		transition: all 0.1s ease-in-out;
	}
}
</style>
