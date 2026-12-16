<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
/* eslint vue/multi-word-component-names: "warn" */

import type { WebAuthnDevice as Device } from '../../../service/WebAuthnRegistrationSerice.ts'

import { t } from '@nextcloud/l10n'
import { confirmPassword } from '@nextcloud/password-confirmation'
import { browserSupportsWebAuthn } from '@simplewebauthn/browser'
import { computed, nextTick, ref, useTemplateRef } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import SettingsColumn from '../../../components/SettingsColumn.vue'
import WebAuthnAddDevice from './WebAuthnAddDevice.vue'
import WebAuthnDevice from './WebAuthnDevice.vue'
import logger from '../../../logger.ts'
import { removeRegistration } from '../../../service/WebAuthnRegistrationSerice.ts'
import { naturalCollator } from '../../../utils/sorting.ts'

const props = defineProps<{
	/** Devices registered when the page loaded */
	initialDevices: Device[]
	/** Whether the page is served over HTTPS */
	isHttps?: boolean
	/** Whether the page is served from localhost */
	isLocalhost?: boolean
}>()

// Non reactive properties
const supportsWebauthn = browserSupportsWebAuthn()

const canAdd = supportsWebauthn && (props.isHttps || props.isLocalhost)

const devices = ref(props.initialDevices)
const addDevice = useTemplateRef('addDevice')
const deviceRows: Record<number, InstanceType<typeof WebAuthnDevice> | null> = {}

/**
 * @param id The device the row shows
 * @param row The mounted row, or null once unmounted
 */
function setDeviceRow(id: number, row: unknown) {
	deviceRows[id] = row as InstanceType<typeof WebAuthnDevice> | null
}

const sortedDevices = computed(() => [...devices.value].sort((a, b) => naturalCollator.compare(a.name ?? '', b.name ?? '')))

/**
 * @param device The device to name
 */
function deviceName(device: Device) {
	return device.name || t('settings', 'Unnamed device')
}

const confirmingDelete = ref<Device | null>(null)
// TRANSLATORS {name} is the name of a passkey or security key
const deleteTitle = computed(() => t('settings', 'Delete {name}?', { name: confirmingDelete.value ? deviceName(confirmingDelete.value) : '' }))
const deleteButtons = [
	{ label: t('settings', 'Cancel') },
	{ label: t('settings', 'Delete'), variant: 'error' as const, callback: () => deleteDevice(confirmingDelete.value!.id) },
]

/**
 * Close the confirmation and give focus back to the row,
 * which the unmounting dialog cannot do itself
 */
async function closeConfirmation() {
	const id = confirmingDelete.value!.id
	confirmingDelete.value = null
	await nextTick()
	deviceRows[id]?.focus()
}

/**
 * @param device The device the server just registered
 */
function deviceAdded(device: Device) {
	logger.debug(`adding new device to the list ${device.id}`)

	devices.value.push(device)
}

/**
 * Delete a device and move focus to the row that took its place
 *
 * @param id The device to delete
 */
async function deleteDevice(id: number) {
	logger.info(`deleting webauthn device ${id}`)
	const index = sortedDevices.value.findIndex((d) => d.id === id)

	try {
		await confirmPassword()
		await removeRegistration(id)
	} catch (error) {
		logger.error(`could not delete webauthn device ${id}`, { error })
		return
	}

	devices.value = devices.value.filter((d) => d.id !== id)
	logger.info(`webauthn device ${id} removed successfully`)

	await nextTick()
	const next = sortedDevices.value[index]
	;(next ? deviceRows[next.id] : addDevice.value)?.focus()
}
</script>

<template>
	<SettingsColumn>
		<NcSettingsSection
			:name="t('settings', 'Log in with passkey or security key')"
			:description="t('settings', 'Passwordless authentication following the FIDO2 standard')">
			<NcNoteCard v-if="!isHttps && !isLocalhost" type="warning">
				{{ t('settings', 'Passwordless authentication requires a secure connection.') }}
			</NcNoteCard>
			<NcNoteCard v-else-if="!supportsWebauthn" type="warning">
				{{ t('settings', 'Your browser does not support WebAuthn.') }}
			</NcNoteCard>
			<NcFormBox v-if="canAdd || devices.length > 0">
				<WebAuthnAddDevice
					v-if="canAdd"
					ref="addDevice"
					@added="deviceAdded" />
				<WebAuthnDevice
					v-for="device in sortedDevices"
					:key="device.id"
					:ref="(row) => setDeviceRow(device.id, row)"
					:name="deviceName(device)"
					@delete="confirmingDelete = device" />
			</NcFormBox>

			<!-- Outside the form box, whose context would give the dialog buttons the row radius -->
			<NcDialog
				v-if="confirmingDelete"
				open
				:name="deleteTitle"
				:message="t('settings', 'You will no longer be able to use it to log in.')"
				:buttons="deleteButtons"
				@update:open="closeConfirmation" />
		</NcSettingsSection>
	</SettingsColumn>
</template>
