<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { mdiTrashCanOutline } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { ref, useTemplateRef } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcFormBoxButton from '@nextcloud/vue/components/NcFormBoxButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'

defineProps<{
	/** Name shown on the row */
	name: string
}>()

const emit = defineEmits<{
	/** The user picked Delete in the menu */
	delete: []
}>()

const row = useTemplateRef('row')
defineExpose({ focus: () => row.value?.focus() })

const actionOpen = ref(false)
</script>

<template>
	<NcFormBoxButton
		ref="row"
		:label="name"
		aria-haspopup="menu"
		:aria-expanded="actionOpen ? 'true' : 'false'"
		@click="actionOpen = true">
		<template #icon>
			<NcActions
				v-model:open="actionOpen"
				:class="$style.webAuthnDevice__actions"
				:aria-label="t('settings', 'Device settings')"
				:forceMenu="true">
				<NcActionButton @click="emit('delete')">
					<template #icon>
						<NcIconSvgWrapper :path="mdiTrashCanOutline" />
					</template>
					{{ t('settings', 'Delete') }}
				</NcActionButton>
			</NcActions>
		</template>
	</NcFormBoxButton>
</template>

<style module>
/* Lift the menu above the row's full-size click target */
.webAuthnDevice__actions {
	position: relative;
}
</style>
