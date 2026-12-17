<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { ExpiryOption } from '../utils/expiry.ts'

import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { getExpiryHint, getExpiryOptions } from '../utils/expiry.ts'

/** Days until the app password stops working, null for no own limit */
const days = defineModel<number | null>({ required: true })

const maxLifetime = loadState<number>('settings', 'max_token_lifetime', 0)
const options = getExpiryOptions(maxLifetime)

const selected = computed<ExpiryOption>({
	get: () => options.find((option) => option.days === days.value) ?? options[0]!,
	set: (option) => {
		days.value = option.days
	},
})

const hint = computed(() => getExpiryHint(days.value, maxLifetime, Date.now() / 1000))

// TRANSLATORS Label for choosing when an app password stops working
const label = t('settings', 'Expiration')
</script>

<template>
	<div :class="$style.expirySelect">
		<div :class="$style.expirySelect__field">
			<NcSelect
				v-model="selected"
				:inputLabel="label"
				:options="options"
				:clearable="false"
				:searchable="false" />
		</div>
		<p :class="$style.expirySelect__hint" aria-live="polite">
			{{ hint }}
		</p>
	</div>
</template>

<style module>
/* Lets a parent wrapping flex row place the field next to others, with the hint on its own line */
.expirySelect {
	display: contents;
}

.expirySelect__field {
	display: flex;
	flex: 1 1 calc(40 * var(--default-grid-baseline));
}

.expirySelect__field > * {
	width: 100%;
}

.expirySelect__hint {
	width: 100%;
	/* Same inset as NcFormGroup legends, so the hint lines up with "Access" */
	padding-inline: calc(var(--border-radius-element) + var(--default-grid-baseline));
	color: var(--color-text-maxcontrast);
}
</style>
