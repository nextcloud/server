<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
withDefaults(defineProps<{
	tag?: 'div' | 'section'
	/** Use a tinted surface, for backgrounds without the dashboard background image */
	tinted?: boolean
	loading?: boolean
}>(), {
	tag: 'div',
	tinted: false,
	loading: false,
})
</script>

<template>
	<component :is="tag" class="widget-card" :class="{ 'widget-card--tinted': tinted }">
		<div class="widget-card__header">
			<slot name="header" />
		</div>
		<div class="widget-card__content" :class="{ loading }">
			<slot />
		</div>
	</component>
</template>

<style lang="scss" scoped>
.widget-card {
	--color-text-maxcontrast: var(--color-text-maxcontrast-background-blur, var(--color-main-text));
	box-sizing: border-box;
	width: 320px;
	max-width: 100%;
	min-width: 0;
	background-color: var(--color-main-background-blur);
	-webkit-backdrop-filter: var(--filter-background-blur);
	backdrop-filter: var(--filter-background-blur);
	border-radius: var(--border-radius-container-large);

	#body-user.theme--highcontrast & {
		border: 2px solid var(--color-border);
	}

	&--tinted {
		background-color: var(--color-background-dark);
	}

	&__header {
		display: flex;
		padding: 16px;
	}

	&__content {
		margin: 0 16px 16px;
		height: 424px;
		// We specifically do not want scrollbars inside widgets
		overflow: visible;
	}

	// No need to extend height of widgets if only one column is shown
	@media only screen and (max-width: 709px) {
		&__content {
			height: auto;
		}
	}
}
</style>
