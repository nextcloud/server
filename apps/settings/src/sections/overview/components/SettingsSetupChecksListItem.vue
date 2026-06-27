<!--
 - SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { ISetupCheck } from '../settings-types.ts'

import { mdiAlert, mdiClose, mdiInformation } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcRichText from '@nextcloud/vue/components/NcRichText'
import { useRichArguments } from '../composables/useRichArguments.ts'

const props = defineProps<{
	/** The setup check result to show */
	setupCheck: ISetupCheck
}>()

const showDetails = ref(false)
const hasDetails = computed(() => props.setupCheck.description.includes('\n\n'))

const leadingIcon = computed(() => {
	if (props.setupCheck.severity === 'error') {
		return mdiClose
	} else if (props.setupCheck.severity === 'warning') {
		return mdiAlert
	}
	return mdiInformation
})

const richObjects = computed(() => props.setupCheck.descriptionParameters ?? {})
const richArguments = useRichArguments(richObjects)

const richText = computed(() => {
	if (showDetails.value) {
		return props.setupCheck.description
	}
	const firstParagraph = props.setupCheck.description.split('\n\n')[0]
	return firstParagraph
})
</script>

<template>
	<li :class="[$style.item, $style[setupCheck.severity]]">
		<NcIconSvgWrapper :class="$style.icon" :path="leadingIcon" />
		<div :class="$style.wrapper">
			<div :class="$style.header">
				<div>
					{{ setupCheck.name }}
				</div>
				<NcButton v-if="hasDetails" @click="showDetails = !showDetails">
					{{ showDetails ? t('settings', 'Hide details') : t('settings', 'Show details') }}
				</NcButton>
			</div>
			<NcRichText
				:class="$style.description"
				:arguments="richArguments"
				:text="richText"
				useMarkdown />
		</div>
	</li>
</template>

<style module>
.item {
	border-radius: var(--border-radius-element);
	display: flex;
	align-items: start;
	flex-direction: row;
}

.item:hover {
	background-color: var(--color-background-hover);
}

.wrapper {
	display: flex;
	flex-direction: column;
	/* align with icon */
	padding-top: calc((var(--default-clickable-area) - 1lh) / 2);
	width: 100%;
}

.header {
	display: flex;
	flex-direction: row;
	justify-content: space-between;
	gap: var(--default-grid-baseline);
}

.description {
	color: var(--color-text-maxcontrast);
}

.icon {
	border-radius: calc(var(--default-clickable-area) / 2);
}

.error .icon {
	color: var(--color-element-error);
}

.warning .icon {
	color: var(--color-element-warning);
}

.info .icon {
	color: var(--color-element-info);
}
</style>
