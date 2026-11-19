<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { RegistrationResponseJSON } from '@simplewebauthn/browser'
import type { WebAuthnDevice } from '../../../service/WebAuthnRegistrationSerice.ts'

import { mdiPlus } from '@mdi/js'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { confirmPassword } from '@nextcloud/password-confirmation'
import { nextTick, ref, useTemplateRef, watch } from 'vue'
import NcFormBoxButton from '@nextcloud/vue/components/NcFormBoxButton'
import NcFormBoxField from '@nextcloud/vue/components/NcFormBoxField'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import logger from '../../../logger.ts'
import {
	finishRegistration,
	startRegistration,
} from '../../../service/WebAuthnRegistrationSerice.ts'

const emit = defineEmits<{
	/** A device was registered on the server */
	added: [device: WebAuthnDevice]
}>()

const RegistrationSteps = Object.freeze({
	READY: 1,
	REGISTRATION: 2,
	NAMING: 3,
	PERSIST: 4,
})

const credential = ref<RegistrationResponseJSON>()
const step = ref<number>(RegistrationSteps.READY)
const error = ref('')

// Set after the field mounts, so it moves focus into the input
const editingName = ref(false)

const addButton = useTemplateRef('addButton')
defineExpose({ focus: () => addButton.value?.focus() })

// Any close of the field (Escape, blur, or empty Enter) with a pending credential
// saves it unnamed rather than silently discarding, matching the old behavior.
// The field unmounts, so focus moves to the add row instead of dropping to <body>.
watch(editingName, async (editing) => {
	if (editing) {
		return
	}
	if (step.value === RegistrationSteps.NAMING && credential.value) {
		await submit('')
		if (step.value === RegistrationSteps.NAMING) {
			showError(error.value)
		}
	}
	reset()
	await nextTick()
	addButton.value?.focus()
})

/**
 * Start the registration process by loading the authenticator parameters
 * The next step is the naming of the device
 */
async function start() {
	if (step.value !== RegistrationSteps.READY) {
		return
	}
	step.value = RegistrationSteps.REGISTRATION
	logger.debug('Starting WebAuthn registration')

	try {
		await confirmPassword()
		credential.value = await startRegistration()
		step.value = RegistrationSteps.NAMING
		await nextTick()
		editingName.value = true
	} catch (err) {
		showError(String(err))
		step.value = RegistrationSteps.READY
	}
}

/**
 * Save the new device with the given name on the server
 *
 * @param name The name for the new device
 */
async function submit(name: string) {
	step.value = RegistrationSteps.PERSIST
	error.value = ''

	try {
		await confirmPassword()
		logger.debug('confirmed password')
		const device = await finishRegistration(name, credential.value!)
		logger.info('new device added', { device })
		emit('added', device)
		editingName.value = false
	} catch (err) {
		logger.error('Error persisting webauthn registration', { error: err })
		error.value = t('settings', 'Server error while trying to complete WebAuthn device registration')
		step.value = RegistrationSteps.NAMING
	}
}

/**
 * Back to the start, ready for the next device
 */
function reset() {
	credential.value = undefined
	error.value = ''
	step.value = RegistrationSteps.READY
}
</script>

<template>
	<NcFormBoxButton
		ref="addButton"
		:label="t('settings', 'Add passkey or security key')"
		:description="step === RegistrationSteps.REGISTRATION ? t('settings', 'Confirm with your passkey or security key') : undefined"
		@click="start">
		<template #icon>
			<NcLoadingIcon v-if="step === RegistrationSteps.REGISTRATION" />
			<NcIconSvgWrapper v-else :path="mdiPlus" />
		</template>
	</NcFormBoxButton>
	<NcFormBoxField
		v-if="step >= RegistrationSteps.NAMING"
		v-model:editing="editingName"
		:label="t('settings', 'Device name')"
		:loading="step === RegistrationSteps.PERSIST"
		:error
		@submit="submit" />
</template>
