<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { IDialogButton } from '@nextcloud/dialogs'
import type { OCSResponse } from '@nextcloud/typings/ocs'

import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { ref } from 'vue'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'

const operationDisplayUrl = 'apps/files/api/v1/operation-display'
const behaviours = ref([
	{ key: 'operation_auto_open', label: t('files', 'Open active operations automatically'), value: loadState('files', 'operation_auto_open_default', false), available: true },
	{ key: 'show_dialog_deletion', label: t('files', 'Warn before deleting a file'), value: loadState('files', 'show_dialog_deletion_default', true), available: loadState('files', 'trash_available', false) },
])
const resetKey = ref('')
async function saveBehaviour(setting: typeof behaviours.value[number], enabled: boolean) {
	busy.value = true
	try {
		await axios.put(generateOcsUrl(operationDisplayUrl + '/behaviour/' + setting.key), { enabled })
		setting.value = enabled
	} catch {
		showError(t('files', 'Could not save setting'))
	} finally {
		busy.value = false
	}
}
async function resetBehaviour() {
	const key = resetKey.value
	resetKey.value = ''
	busy.value = true
	try {
		await axios.post(generateOcsUrl(operationDisplayUrl + '/behaviour/' + key + '/apply-default'))
	} catch {
		showError(t('files', 'Could not save setting'))
	} finally {
		busy.value = false
	}
}
const beta = ref(loadState('files', 'defaultOperationsBeta', false))
const busy = ref(false)
const confirmApply = ref(false)
const applyLabel = t('files', 'Apply operation display to all users')
const confirmationButtons = [
	{
		label: t('files', 'Cancel'),
		variant: 'secondary',
		callback: () => { confirmApply.value = false },
	},
	{
		label: t('files', 'Apply to all users'),
		variant: 'error',
		callback: applyDefault,
	},
] satisfies IDialogButton[]

/**
 * Set the server default for users without a personal override.
 *
 * @param mode The selected display mode
 */
async function saveDefault(mode: 'classic' | 'beta') {
	if (busy.value) {
		return
	}

	const enabled = mode === 'beta'
	busy.value = true
	try {
		await axios.put(generateOcsUrl(operationDisplayUrl + '/default'), { enabled })
		beta.value = enabled
	} catch {
		showError(t('files', 'Could not save the default operation display'))
	} finally {
		busy.value = false
	}
}

/**
 * Reset personal operation display choices after confirmation.
 */
async function applyDefault() {
	if (busy.value || !confirmApply.value) {
		return
	}

	confirmApply.value = false
	busy.value = true
	try {
		const { data } = await axios.post<OCSResponse<{ enabled: boolean }>>(generateOcsUrl(operationDisplayUrl + '/apply-default'))
		beta.value = data.ocs.data.enabled
		showSuccess(t('files', 'The operation display was applied to all users'))
	} catch {
		showError(t('files', 'Could not apply the operation display to all users'))
	} finally {
		busy.value = false
	}
}
</script>

<template>
	<NcSettingsSection
		:name="t('files', 'File operation display')"
		:description="t('files', 'Users can choose their own display in Files settings.')">
		<NcRadioGroup
			:model-value="beta ? 'beta' : 'classic'"
			:label="t('files', 'Default operation display')"
			@update:modelValue="saveDefault">
			<NcRadioGroupButton :disabled="busy" :label="t('files', 'Classic operation display')" value="classic" />
			<NcRadioGroupButton :disabled="busy" :label="t('files', 'New operation display (beta)')" value="beta" />
		</NcRadioGroup>

		<NcButton
			class="apply-default"
			:disabled="busy"
			@click="confirmApply = true">
			{{ applyLabel }}
		</NcButton>
		<NcDialog
			v-if="confirmApply"
			:buttons="confirmationButtons"
			:name="applyLabel"
			:open="confirmApply"
			size="small"
			@update:open="confirmApply = $event">
			<p>{{ t('files', 'Personal choices for the operation display will be cleared. Everyone can choose a display again in their Files settings.') }}</p>
		</NcDialog>
		<div v-for="setting in behaviours" :key="setting.key">
			<NcFormBoxSwitch :label="setting.label" :model-value="setting.value || !setting.available"
				:disabled="busy || !setting.available" @update:modelValue="saveBehaviour(setting, $event)" />
			<NcButton :disabled="busy || !setting.available" @click="resetKey = setting.key">
				{{ t('files', 'Apply to all users') }}
			</NcButton>
		</div>
		<NcDialog v-if="resetKey" :open="true" :name="t('files', 'Apply to all users')"
			:buttons="[{ label: t('files', 'Cancel'), callback: () => { resetKey = '' } }, { label: t('files', 'Apply to all users'), variant: 'error', callback: resetBehaviour }]"
			@update:open="resetKey = ''">
			{{ t('files', 'Reset the personal choices for this setting?') }}
		</NcDialog>
	</NcSettingsSection>
</template>

<style scoped>
.apply-default {
	margin-block-start: 12px;
}
</style>
