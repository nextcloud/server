<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
withDefaults(defineProps<{
	title: string
	tag?: 'h2' | 'h3'
	iconUrl?: string
	iconClass?: string
	href?: string | null
}>(), {
	tag: 'h2',
	iconUrl: '',
	iconClass: '',
	href: null,
})
</script>

<template>
	<component :is="tag" class="widget-heading">
		<img v-if="iconUrl" :src="iconUrl" alt="">
		<span v-else :class="iconClass" aria-hidden="true" />
		<a v-if="href" :href="href">{{ title }}</a>
		<template v-else>
			{{ title }}
		</template>
	</component>
</template>

<style lang="scss" scoped>
.widget-heading {
	display: block;
	flex: 1 1 auto;
	min-width: 0;
	margin: 0;
	padding: 16px 8px;
	height: 56px;
	font-size: 20px;
	line-height: 24px;
	font-weight: bold;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;

	img,
	span {
		background-size: 32px;
		width: 32px;
		height: 32px;
		background-position: center;
		float: left;
		margin-top: -6px;
		margin-inline: 6px 16px;
	}

	img {
		filter: var(--background-invert-if-dark);
	}

	a {
		color: inherit;
	}
}
</style>
