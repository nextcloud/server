<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSelectTags
		:modelValue="currentTag"
		:aria-label-combobox="t('workflowengine', 'Tag')"
		:fetchTags="false"
		:options="tags"
		:limit="null"
		:multiple="false"
		passthru
		@update:modelValue="update" />
</template>

<script setup lang="ts">
import type { SystemTag } from '../../helpers/systemTags.ts'

import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcSelectTags from '@nextcloud/vue/components/NcSelectTags'
import { useCheckValue } from '../../composables/useCheckValue.ts'
import { fetchSystemTags } from '../../helpers/systemTags.ts'
import { logger } from '../../logger.ts'

const props = withDefaults(defineProps<{ modelValue?: string }>(), { modelValue: '' })

const emit = defineEmits<{ 'update:modelValue': [value: string] }>()

const tags = ref<SystemTag[]>([])

const { newValue, emitValue } = useCheckValue(
	() => props.modelValue,
	(value) => emit('update:modelValue', value),
)

const currentTag = computed(() => tags.value.find((tag) => tag.id === newValue.value) ?? null)

/**
 * @param tag - The selected tag, `null` when the selection was cleared
 */
function update(tag: SystemTag | null): void {
	emitValue(tag?.id ?? '')
}

onMounted(async () => {
	try {
		tags.value = await fetchSystemTags()
	} catch (error) {
		logger.error('Failed to load system tags', { error })
	}
})
</script>
