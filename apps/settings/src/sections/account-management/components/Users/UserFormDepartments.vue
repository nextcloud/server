<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, inject, onMounted, ref } from 'vue'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { formatDepartment, parseDepartment } from '../../../../components/Users/userFormUtils.ts'
import logger from '../../../../logger.ts'
import { useUsersStore } from '../../store/users.ts'
import { formDataKey } from './injectionKeys.ts'

const props = defineProps<{
	/** The form field holding the department paths */
	field: 'departments' | 'managedDepartments'
	/** Label of the input */
	label: string
}>()

const usersStore = useUsersStore()

const formData = inject(formDataKey)!

const knownPaths = ref<string[][]>([])
const loading = ref(false)

const selected = computed(() => formData[props.field].map(formatDepartment))

// Suggest existing paths first, so a new spelling of an existing department is a deliberate choice
const options = computed(() => [...new Set([...knownPaths.value.map(formatDepartment), ...selected.value])])

onMounted(async () => {
	loading.value = true
	try {
		knownPaths.value = await usersStore.fetchDepartmentPaths()
	} catch (error) {
		logger.error('Failed to load the departments', { error })
		showError(t('settings', 'Failed to load the existing departments'))
	} finally {
		loading.value = false
	}
})

/**
 * Store the picked departments as paths, reusing the existing spelling
 * when a typed path only differs by case.
 *
 * @param labels The picked departments, as shown
 */
function onChange(labels: string[]) {
	const paths = new Map<string, string[]>()
	for (const label of labels) {
		const path = parseDepartment(label)
		const key = formatDepartment(path).toLocaleLowerCase()
		const known = knownPaths.value.find((knownPath) => formatDepartment(knownPath).toLocaleLowerCase() === key)
		if (path.length > 0 && !paths.has(key)) {
			paths.set(key, known ?? path)
		}
	}
	formData[props.field] = [...paths.values()]
}
</script>

<template>
	<div class="user-form__item user-form__departments">
		<NcSelect
			:modelValue="selected"
			class="user-form__select"
			:inputLabel="label"
			:placeholder="t('settings', 'Search or add a department, use > for a sub-department')"
			:options="options"
			:loading="loading"
			multiple
			taggable
			@update:modelValue="onChange" />
	</div>
</template>
