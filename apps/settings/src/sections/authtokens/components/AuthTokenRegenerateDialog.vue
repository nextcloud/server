<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { IDialogButton } from '@nextcloud/dialogs'

import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import AuthTokenExpirySelect from './AuthTokenExpirySelect.vue'
import { getClosestExpiryDays } from '../utils/expiry.ts'

/** Whether the dialog is open */
const open = defineModel<boolean>('open', { required: true })

const props = defineProps<{
	/** Name of the app password as shown in its row */
	label: string
	/** Hard expiration date of the current password as UNIX timestamp (in seconds), if any */
	maxExpires?: number | null
}>()

const emit = defineEmits<{
	/** The user confirmed, with the lifetime picked for the new password */
	confirm: [expiresInDays: number | null]
}>()

const expiresInDays = ref(getClosestExpiryDays(props.maxExpires, loadState('settings', 'max_token_lifetime', 0), Math.floor(Date.now() / 1000)))

const text = computed(() => t('settings', '"{name}" gets a new password. The old one stops working right away, so enter the new one in the app that uses it.', { name: props.label }, undefined, { escape: false }))

const buttons = computed<IDialogButton[]>(() => [
	{
		label: t('settings', 'Cancel'),
		variant: 'tertiary',
		callback: () => {
			open.value = false
		},
	},
	{
		label: t('settings', 'Regenerate'),
		variant: 'primary',
		callback: () => {
			emit('confirm', expiresInDays.value)
			open.value = false
		},
	},
])
</script>

<template>
	<NcDialog
		v-model:open="open"
		:name="t('settings', 'Regenerate app password?')"
		:buttons="buttons"
		size="normal">
		<div :class="$style.regenerateDialog">
			<p>{{ text }}</p>
			<div :class="$style.regenerateDialog__expiry">
				<AuthTokenExpirySelect v-model="expiresInDays" />
			</div>
		</div>
	</NcDialog>
</template>

<style module>
.regenerateDialog {
	display: flex;
	flex-direction: column;
	gap: calc(4 * var(--default-grid-baseline));
}

.regenerateDialog__expiry {
	display: flex;
	flex-wrap: wrap;
	gap: calc(2 * var(--default-grid-baseline));
}
</style>
