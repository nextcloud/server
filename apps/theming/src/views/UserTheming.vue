<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<UserThemeQuickSettings />

	<NcSettingsSection :name="t('theming', 'Misc accessibility options')">
		<NcCheckboxRadioSwitch
			type="checkbox"
			:modelValue="enableBlurFilter === 'yes'"
			:indeterminate="enableBlurFilter === ''"
			@update:modelValue="changeEnableBlurFilter">
			{{ t('theming', 'Enable blur background filter (may increase GPU load)') }}
		</NcCheckboxRadioSwitch>
	</NcSettingsSection>

	<NcNoteCard v-if="isUserThemingDisabled" type="info">
		{{ t('theming', 'Customization has been disabled by your administrator') }}
	</NcNoteCard>

	<template v-else>
		<UserSectionPrimaryColor ref="primaryColor" @refreshStyles="refreshGlobalStyles" />
		<UserSectionBackground @refreshStyles="refreshGlobalStyles" />
	</template>

	<UserSectionHotkeys />
	<UserSectionToastTimeout />
	<UserSectionAppMenu />
</template>

<script setup lang="ts">
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { nextTick, ref, useTemplateRef } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import UserSectionAppMenu from '../components/UserSectionAppMenu.vue'
import UserSectionBackground from '../components/UserSectionBackground.vue'
import UserSectionHotkeys from '../components/UserSectionHotkeys.vue'
import UserSectionPrimaryColor from '../components/UserSectionPrimaryColor.vue'
import UserSectionToastTimeout from '../components/UserSectionToastTimeout.vue'
import UserThemeQuickSettings from '../components/UserThemeQuickSettings.vue'
import { refreshStyles } from '../utils/refreshStyles.js'

const isUserThemingDisabled = loadState('theming', 'isUserThemingDisabled')

const enableBlurFilter = ref(loadState('theming', 'enableBlurFilter', ''))

const primaryColorSection = useTemplateRef('primaryColor')

/**
 * Refresh server-side generated theming CSS
 */
async function refreshGlobalStyles() {
	await refreshStyles()
	nextTick(() => primaryColorSection.value?.reload())
}

/**
 * Handle blur filter change
 */
async function changeEnableBlurFilter() {
	enableBlurFilter.value = enableBlurFilter.value === 'no' ? 'yes' : 'no'
	await axios({
		url: generateOcsUrl('apps/provisioning_api/api/v1/config/users/{appId}/{configKey}', {
			appId: 'theming',
			configKey: 'force_enable_blur_filter',
		}),
		data: {
			configValue: enableBlurFilter.value,
		},
		method: 'POST',
	})
	// Refresh the styles
	refreshStyles()
}
</script>

<style lang="scss" scoped>

.background {
	&__grid {
		margin-top: 30px;
	}
}
</style>
