<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { mdiTrashCanOutline } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { computed, nextTick, ref, useTemplateRef } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcFormBoxButton from '@nextcloud/vue/components/NcFormBoxButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

const props = defineProps<{
	/** Name the user gave the device, if any */
	name: string | null
}>()

const emit = defineEmits<{
	/** The user confirmed deleting the device */
	delete: []
}>()

const row = useTemplateRef('row')
defineExpose({ focus: () => row.value?.focus() })

const actionOpen = ref(false)
const confirmingDelete = ref(false)

const displayName = computed(() => props.name || t('settings', 'Unnamed device'))
// TRANSLATORS {name} is the name of a passkey or security key
const deleteTitle = computed(() => t('settings', 'Delete {name}?', { name: displayName.value }))

/**
 * Close the confirmation and give focus back to the row,
 * which the unmounting dialog cannot do itself
 */
async function closeConfirmation() {
	confirmingDelete.value = false
	await nextTick()
	row.value?.focus()
}

const deleteButtons = [
	{ label: t('settings', 'Cancel') },
	{ label: t('settings', 'Delete'), variant: 'error' as const, callback: () => emit('delete') },
]
</script>

<template>
	<NcFormBoxButton
		ref="row"
		:label="displayName"
		aria-haspopup="menu"
		:aria-expanded="actionOpen ? 'true' : 'false'"
		@click="actionOpen = true">
		<template #icon>
			<NcActions
				v-model:open="actionOpen"
				:class="$style.webAuthnDevice__actions"
				:aria-label="t('settings', 'Device settings')"
				:forceMenu="true">
				<NcActionButton @click="confirmingDelete = true">
					<template #icon>
						<NcIconSvgWrapper :path="mdiTrashCanOutline" />
					</template>
					{{ t('settings', 'Delete') }}
				</NcActionButton>
			</NcActions>
		</template>
	</NcFormBoxButton>
	<NcDialog
		v-if="confirmingDelete"
		open
		:name="deleteTitle"
		:message="t('settings', 'You will no longer be able to use it to log in.')"
		:buttons="deleteButtons"
		@update:open="closeConfirmation" />
</template>

<style module>
/* Lift the menu above the row's full-size click target */
.webAuthnDevice__actions {
	position: relative;
}
</style>
