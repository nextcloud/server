<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { OCSResponse } from '@nextcloud/typings/ocs'

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { ref } from 'vue'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'

type ExecutionMode = 'client' | 'server'

const mode = ref(loadState<ExecutionMode>('files', 'operationExecutionMode', 'client'))
const saving = ref(false)

/**
 * @param selected Execution mode requested by the administrator
 */
async function saveMode(selected: ExecutionMode) {
	if (saving.value) {
		return
	}

	saving.value = true
	try {
		const { data } = await axios.put<OCSResponse<{ mode: ExecutionMode }>>(
			generateOcsUrl('apps/files/api/v1/operation-execution/mode'),
			{ mode: selected },
		)
		mode.value = data.ocs.data.mode
	} catch {
		showError(t('files', 'Could not save the file operation execution mode'))
	} finally {
		saving.value = false
	}
}
</script>

<template>
	<NcSettingsSection
		:name="t('files', 'File operation execution')"
		:description="t('files', 'Controls renaming, moving, copying and deletion, including trash cleanup, in compatible clients. The server finishes operations it has already accepted.')">
		<NcRadioGroup
			:model-value="mode"
			:label="t('files', 'File operation execution')"
			@update:modelValue="saveMode">
			<NcRadioGroupButton :disabled="saving" :label="t('files', 'Execute on the client')" value="client" />
			<NcRadioGroupButton :disabled="saving" :label="t('files', 'Execute on the server')" value="server" />
		</NcRadioGroup>
	</NcSettingsSection>
</template>
