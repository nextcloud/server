<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { IDialogButton } from '@nextcloud/dialogs'

import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'

const selectOnClick = ref(loadState('files', 'defaultSelectOnClick', false))
const busy = ref(false)
const confirmApply = ref(false)
const confirmationButtons = [
	{
		label: t('files', 'Cancel'),
		variant: 'secondary',
		callback: () => { confirmApply.value = false },
	},
	{
		label: t('files', 'Apply to all users'),
		variant: 'error',
		callback: applyDefaultToEveryone,
	},
] satisfies IDialogButton[]

/**
 * Save the default click behavior for users without a personal choice.
 *
 * @param mode The newly selected click mode
 */
async function saveDefault(mode: 'open' | 'select') {
	if (busy.value) {
		return
	}

	busy.value = true
	try {
		await axios.put(generateOcsUrl('apps/files/api/v1/click-settings/default'), { selectOnClick: mode === 'select' })
		selectOnClick.value = mode === 'select'
	} catch {
		showError(t('files', 'Could not save the default click behavior'))
	} finally {
		busy.value = false
	}
}

/**
 * Clear personal click preferences after the administrator confirms.
 */
async function applyDefaultToEveryone() {
	if (busy.value || !confirmApply.value) {
		return
	}

	confirmApply.value = false
	busy.value = true
	try {
		const { data } = await axios.post(generateOcsUrl('apps/files/api/v1/click-settings/apply-default'))
		selectOnClick.value = data.ocs.data.selectOnClick
		showSuccess(t('files', 'The default click behavior was applied to all users'))
	} catch {
		showError(t('files', 'Could not apply the default click behavior to all users'))
	} finally {
		busy.value = false
	}
}
</script>

<template>
	<NcSettingsSection
		:name="t('files', 'Files interface')"
		:description="t('files', 'The server default applies to users who have not chosen a click behavior in their Files settings.')">
		<NcRadioGroup
			:model-value="selectOnClick ? 'select' : 'open'"
			:label="t('files', 'Default mouse clicks')"
			@update:modelValue="saveDefault">
			<NcRadioGroupButton :disabled="busy" :label="t('files', 'Single click opens')" value="open" />
			<NcRadioGroupButton :disabled="busy" :label="t('files', 'Single click selects')" value="select" />
		</NcRadioGroup>

		<NcButton
			class="apply-default"
			:disabled="busy"
			@click="confirmApply = true">
			{{ t('files', 'Apply default to all users') }}
		</NcButton>
		<NcDialog
			v-if="confirmApply"
			:buttons="confirmationButtons"
			:name="t('files', 'Apply default to all users')"
			:open="confirmApply"
			size="small"
			@update:open="confirmApply = $event">
			<p>{{ t('files', 'Personal click choices will be cleared for all users. Everyone will use the server default and can choose their own behavior again.') }}</p>
		</NcDialog>
	</NcSettingsSection>
</template>

<style scoped>
.apply-default {
	margin-block-start: 12px;
}
</style>
