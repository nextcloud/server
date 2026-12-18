<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import axios, { isAxiosError } from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { PwdConfirmationMode } from '@nextcloud/password-confirmation'
import { generateUrl } from '@nextcloud/router'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import logger from '../../logger.ts'

/** One origin per line */
const origins = ref(loadState<string[]>('settings', 'cors-allowed-origins', []).join('\n'))
const publicShares = ref(loadState<boolean>('settings', 'cors-public-shares', false))
const invalidMessage = ref('')
const saving = ref(false)

const originList = computed(() => origins.value.split('\n').map((origin) => origin.trim()).filter(Boolean))
const allowsAnyOrigin = computed(() => originList.value.includes('*'))

/**
 * Save the allowed origins and the public share switch
 */
async function save() {
	saving.value = true
	invalidMessage.value = ''
	try {
		const { data } = await axios.put(generateUrl('/settings/api/admin/cors'), {
			origins: originList.value,
			publicShares: publicShares.value,
		}, { confirmPassword: PwdConfirmationMode.Strict })
		origins.value = data.origins.join('\n')
		showSuccess(t('settings', 'Cross-origin access settings saved'))
	} catch (error) {
		if (isAxiosError(error) && error.response?.status === 400) {
			invalidMessage.value = error.response.data.message
		} else {
			showError(t('settings', 'Could not save the cross-origin access settings'))
			logger.error('Could not save the cross-origin access settings', { error })
		}
	} finally {
		saving.value = false
	}
}
</script>

<template>
	<NcSettingsSection
		:name="t('settings', 'Cross-origin access (CORS)')"
		:description="t('settings', 'Allow web apps on other websites to access files, calendars and contacts. These web apps need an app password with restricted access; browser sessions, app passwords with full access and OAuth 2.0 tokens are refused. Once origins are listed, cross-origin APIs of apps only answer these origins, with the same rules.')">
		<form :class="$style.form" @submit.prevent="save">
			<NcTextArea
				v-model="origins"
				:label="t('settings', 'Allowed origins')"
				:helperText="invalidMessage || t('settings', 'One origin per line, for example https://app.example.com or https://*.example.com for all subdomains. Without origins, files, calendars and contacts are not accessible cross-origin, while cross-origin APIs of apps stay open to any website.')"
				:error="invalidMessage !== ''"
				resize="vertical"
				@update:modelValue="invalidMessage = ''" />

			<NcNoteCard v-if="allowsAnyOrigin" type="warning">
				{{ t('settings', 'With * any website can access this instance with an app password with restricted access.') }}
			</NcNoteCard>

			<NcCheckboxRadioSwitch v-model="publicShares" type="switch">
				{{ t('settings', 'Allow cross-origin access to public shares') }}
			</NcCheckboxRadioSwitch>
			<p :class="$style.hint">
				{{ t('settings', 'Public shares need no app password. Without allowed origins, any website can access them.') }}
			</p>

			<NcButton type="submit" variant="primary" :disabled="saving">
				{{ t('settings', 'Save') }}
			</NcButton>
		</form>
	</NcSettingsSection>
</template>

<style module>
.form {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: calc(2 * var(--default-grid-baseline));
	max-width: 600px;
}

.form > :first-child {
	width: 100%;
}

.hint {
	color: var(--color-text-maxcontrast);
}
</style>
