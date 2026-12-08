<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { NcSelectUsersModel } from '@nextcloud/vue/components/NcSelectUsers'

import { t } from '@nextcloud/l10n'
import { computed, inject, onBeforeUnmount, ref } from 'vue'
import NcSelectUsers from '@nextcloud/vue/components/NcSelectUsers'
import logger from '../../../../logger.ts'
import { useUsersStore } from '../../store/users.ts'
import { formDataKey } from './injectionKeys.ts'

defineProps<{
	/** The reports are still being fetched */
	loading?: boolean
	/** The reports could not be loaded, or are still loading */
	disabled?: boolean
}>()

const usersStore = useUsersStore()

const formData = inject(formDataKey)!

const searchResults = ref<Array<{ id: string, displayname?: string, email?: string }>>([])
const searching = ref(false)
let searchTimeout: ReturnType<typeof setTimeout> | undefined

const reportsModel = computed<NcSelectUsersModel[]>(() => formData.reports.map((report) => ({
	id: report.id,
	displayName: report.displayname ?? report.id,
})))

// The edited account cannot report to itself
const options = computed<NcSelectUsersModel[]>(() => searchResults.value
	.filter((user) => user.id !== formData.username)
	.map((user) => ({
		id: user.id,
		displayName: user.displayname ?? user.id,
		subname: user.email ?? '',
	})))

onBeforeUnmount(() => clearTimeout(searchTimeout))

/**
 * Write the selected accounts back to formData.
 *
 * @param value The selected models
 */
function onReportsChange(value: NcSelectUsersModel | NcSelectUsersModel[] | null) {
	const reports = Array.isArray(value) ? value : (value ? [value] : [])
	formData.reports = reports.map((report) => ({ id: report.id, displayname: report.displayName }))
}

/**
 * Debounce the search so typing a name sends one or two requests.
 *
 * @param query The current search string
 */
function onSearch(query: string) {
	clearTimeout(searchTimeout)
	searchTimeout = setTimeout(() => search(query), 200)
}

/**
 * Fetch the accounts matching the query.
 *
 * @param query The current search string
 */
async function search(query: string) {
	searching.value = true
	try {
		const response = await usersStore.searchUsers({ offset: 0, limit: 10, search: query })
		searchResults.value = response?.data ? Object.values(response.data.ocs.data.users) as typeof searchResults.value : []
	} catch (error) {
		logger.error('Failed to search accounts', { error })
	} finally {
		searching.value = false
	}
}
</script>

<template>
	<div class="user-form__item user-form__reports">
		<NcSelectUsers
			:modelValue="reportsModel"
			class="user-form__select"
			:inputLabel="t('settings', 'Manager of')"
			:placeholder="t('settings', 'Search for accounts reporting to this one…')"
			:options="options"
			:loading="loading || searching"
			:disabled="disabled"
			multiple
			@update:modelValue="onReportsChange"
			@search="onSearch" />
	</div>
</template>
