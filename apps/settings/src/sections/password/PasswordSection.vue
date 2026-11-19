<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { mdiArrowRight } from '@mdi/js'
import axios, { isAxiosError } from '@nextcloud/axios'
import { showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, ref, watch } from 'vue'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxField from '@nextcloud/vue/components/NcFormBoxField'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import SettingsColumn from '../../components/SettingsColumn.vue'

const editing = ref(false)
const step = ref<'current' | 'new'>('current')
const loading = ref(false)
const error = ref('')
let oldPassword = ''

const label = computed(() => {
	if (!editing.value) {
		return t('settings', 'Change password')
	}
	return step.value === 'current'
		? t('settings', 'Current password')
		: t('settings', 'New password')
})

watch(editing, (isEditing) => {
	if (!isEditing) {
		step.value = 'current'
		error.value = ''
		oldPassword = ''
	}
})

/**
 * Check the current password, then change it to the new one
 *
 * @param value The password typed in the current step
 */
async function submit(value: string) {
	loading.value = true
	error.value = ''
	try {
		if (step.value === 'current') {
			await checkCurrentPassword(value)
		} else {
			await changePassword(value)
		}
	} finally {
		loading.value = false
	}
}

/**
 * @param password The current password
 */
async function checkCurrentPassword(password: string) {
	try {
		await axios.post(generateUrl('/login/confirm'), { password })
		oldPassword = password
		step.value = 'new'
	} catch (e) {
		error.value = isAxiosError(e) && e.response?.status === 403
			? t('settings', 'Wrong password')
			: t('settings', 'Unable to change personal password')
	}
}

/**
 * @param newPassword The new password
 */
async function changePassword(newPassword: string) {
	try {
		const { data } = await axios.post(generateUrl('/settings/personal/changepassword'), {
			oldpassword: oldPassword,
			newpassword: newPassword,
		})
		if (data.status === 'error') {
			error.value = data.data.message
		} else {
			showSuccess(data.data.message)
			editing.value = false
		}
	} catch {
		error.value = t('settings', 'Unable to change personal password')
	}
}
</script>

<template>
	<SettingsColumn>
		<NcSettingsSection :name="t('settings', 'Password')">
			<NcFormBox>
				<NcFormBoxField
					v-model:editing="editing"
					type="password"
					:label
					:autocomplete="step === 'current' ? 'current-password' : 'new-password'"
					:enterkeyhint="step === 'current' ? 'next' : 'done'"
					:submitLabel="step === 'current' ? t('settings', 'Next') : t('settings', 'Save')"
					:checkPasswordStrength="step === 'new'"
					:maxlength="469"
					autocapitalize="none"
					spellcheck="false"
					:loading
					:error
					@submit="submit">
					<template v-if="step === 'current'" #submitIcon>
						<NcIconSvgWrapper :path="mdiArrowRight" directional />
					</template>
				</NcFormBoxField>
			</NcFormBox>
		</NcSettingsSection>
	</SettingsColumn>
</template>
