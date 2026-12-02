<!--
 - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
 -->
<template>
	<NcListItem
		:anchorId="`${id}--link`"
		compact
		:details="details"
		:href="href"
		:name="label"
		role="presentation"
		@click="$emit('click')">
		<template #icon>
			<slot v-if="$slots.icon" name="icon" />
			<NcIconSvgWrapper v-else-if="iconSvg" :svg="iconSvg" />
			<div
				v-else
				role="presentation"
				class="icon public-page-menu-entry__icon"
				:class="[icon]" />
		</template>
	</NcListItem>
</template>

<script setup lang="ts">
import { onMounted } from 'vue'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'

const props = defineProps<{
	/** Only emit click event but do not open href */
	clickOnly?: boolean
	// menu entry props
	id: string
	label: string
	icon?: string
	iconSvg?: string | null
	href: string
	details?: string
}>()

defineEmits<{
	click: []
}>()

onMounted(() => {
	let attempts = 0
	const trySetRole = () => {
		const anchor = document.getElementById(`${props.id}--link`) as HTMLAnchorElement | null
		if (anchor) {
			// Make the `<a>` a menuitem
			anchor.role = 'menuitem'
			// Prevent native click handling if required
			if (props.clickOnly) {
				anchor.onclick = (event) => event.preventDefault()
			}
			return
		}
		if (attempts < 10) {
			attempts++
			requestAnimationFrame(trySetRole)
		}
	}
	requestAnimationFrame(trySetRole)
})
</script>

<style scoped>
.public-page-menu-entry__icon {
	padding-inline-start: var(--default-grid-baseline);
}
</style>
