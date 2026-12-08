<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, inject, onMounted, ref } from 'vue'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import logger from '../../../../logger.ts'
import { useUsersStore } from '../../store/users.ts'
import { formDataKey } from './injectionKeys.ts'

const usersStore = useUsersStore()

const formData = inject(formDataKey)!

const knownTeams = ref<string[]>([])
const loading = ref(false)

// Suggest existing names first, so a new spelling of an existing team is a deliberate choice
const options = computed(() => [...new Set([...knownTeams.value, ...formData.teams])])

onMounted(async () => {
	loading.value = true
	try {
		knownTeams.value = await usersStore.fetchTeamNames()
	} catch (error) {
		logger.error('Failed to load team names', { error })
		showError(t('settings', 'Failed to load the existing teams'))
	} finally {
		loading.value = false
	}
})

/**
 * Reuse the existing spelling when a typed team only differs by case.
 *
 * @param teams The selected team names
 */
function onTeamsChange(teams: string[]) {
	formData.teams = teams.map((team) => {
		const trimmed = team.trim()
		return knownTeams.value.find((known) => known.toLocaleLowerCase() === trimmed.toLocaleLowerCase()) ?? trimmed
	}).filter((team, index, all) => team !== '' && all.indexOf(team) === index)
}
</script>

<template>
	<div class="user-form__item user-form__teams">
		<NcSelect
			:modelValue="formData.teams"
			class="user-form__select"
			:inputLabel="t('settings', 'Teams')"
			:placeholder="t('settings', 'Search or add a team…')"
			:options="options"
			:loading="loading"
			multiple
			taggable
			@update:modelValue="onTeamsChange" />
	</div>
</template>
