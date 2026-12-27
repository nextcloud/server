<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { IAppstoreApp, IAppstoreExApp } from '../../apps.d.ts'

import { computed } from 'vue'
import { useRoute } from 'vue-router'
import AppImage from '../AppImage.vue'
import BadgeAppDaemon from '../BadgeAppDaemon.vue'
import BadgeAppLevel from '../BadgeAppLevel.vue'
import BadgeAppScore from '../BadgeAppScore.vue'
import { useUserSettingsStore } from '../../store/userSettings.ts'

const { app } = defineProps<{
	app: IAppstoreApp | IAppstoreExApp
}>()

const userSettingsStore = useUserSettingsStore()
const route = useRoute()
const routeToDetails = computed(() => ({
	...route,
	params: {
		...route.params,
		id: app.id,
	},
	query: userSettingsStore.getQuery(),
}))
</script>

<template>
	<li>
		<RouterLink :class="$style.appGridItem" :to="routeToDetails">
			<div>
				<AppImage :app :class="$style.appGridItem__image" />
				<h3 :class="$style.appGridItem__name">
					{{ app.name }}
				</h3>
				<p :class="$style.appGridItem__summary">
					{{ app.summary }}
				</p>
			</div>
			<div :class="$style.appGridItem__badges">
				<BadgeAppScore :app />
				<BadgeAppLevel :class="$style.appGridItem__level" :level="app.level" />
				<BadgeAppDaemon v-if="app.app_api && app.daemon" :daemon="app.daemon" />
			</div>
		</RouterLink>
	</li>
</template>

<style module>
.appGridItem {
	display: flex;
	flex-direction: column;
	justify-content: space-between;
	gap: calc(2 * var(--default-grid-baseline));
	height: 100%;
	padding: calc(2 * var(--default-grid-baseline));
	/* Image radius plus padding, so the corners stay concentric */
	border-radius: calc(var(--border-radius-large) + 2 * var(--default-grid-baseline));

	&:hover,
	&:focus-visible {
		background-color: var(--color-background-hover);
	}
}

.appGridItem__image {
	aspect-ratio: 16 / 9;
	height: min-content;
	margin-block-end: calc(2 * var(--default-grid-baseline));
	border-radius: var(--border-radius-large);
	overflow: hidden;
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element);
}

.appGridItem__name {
	overflow: hidden;
	margin: 0;
	font-size: inherit;
	font-weight: bold;
	white-space: nowrap;
	text-overflow: ellipsis;
	color: var(--color-main-text);
}

.appGridItem__summary {
	color: var(--color-text-maxcontrast);
}

.appGridItem__badges {
	display: flex;
	flex-direction: row;
	gap: var(--default-grid-baseline);
}

.appGridItem .appGridItem__level {
	margin-inline-start: auto;
	/* Same radius as the image, so the corners stay concentric */
	border-radius: var(--border-radius-large);
}
</style>
