<!--
  - SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script lang="ts" setup>
import { t } from '@nextcloud/l10n'
import NcAppSettingsSection from '@nextcloud/vue/components/NcAppSettingsSection'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import { useUserConfigStore } from '../../store/userconfig.ts'

const store = useUserConfigStore()
</script>

<template>
	<NcAppSettingsSection id="warning" :name="t('files', 'Warnings')">
		<NcFormBox>
			<NcFormBoxSwitch
				v-model="store.userConfig.show_dialog_file_extension"
				:label="t('files', 'Warn before changing a file extension')"
				@update:modelValue="store.update('show_dialog_file_extension', $event)" />
			<NcFormBoxSwitch
				:model-value="store.userConfig.show_dialog_deletion"
				:disabled="!store.userConfig.trash_available"
				:label="t('files', 'Warn before deleting a file')"
				@update:modelValue="store.update('show_dialog_deletion', $event)" />
			<NcFormBoxSwitch
				:model-value="store.userConfig.operation_auto_open"
				:label="t('files', 'Open active operations automatically')"
				@update:modelValue="store.update('operation_auto_open', $event)" />
		</NcFormBox>
		<p>{{ t('files', 'Server default') }} · {{ t('files', 'Open active operations automatically') }} · {{ store.userConfig.operation_auto_open_default ? t('files', 'Enabled') : t('files', 'Disabled') }}</p>
		<p>{{ t('files', 'Server default') }} · {{ t('files', 'Warn before deleting a file') }} · {{ store.userConfig.show_dialog_deletion_default || !store.userConfig.trash_available ? t('files', 'Enabled') : t('files', 'Disabled') }}</p>
	</NcAppSettingsSection>
</template>
