<!--
 - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<HeaderBar
			:scope="birthdate.scope"
			:input-id="inputId"
			:readable="birthdate.readable" />

		<NcDateTimePickerNative
			:id="inputId"
			type="date"
			label=""
			:min="minDate"
			:max="maxDate"
			:model-value="timezoneAdjustedValue"
			@update:modelValue="onInput" />

		<p class="property__helper-text-message">
			{{ t('settings', 'Enter your date of birth') }}
		</p>
	</section>
</template>

<script>
import { loadState } from '@nextcloud/initial-state'
import debounce from 'debounce'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import HeaderBar from './shared/HeaderBar.vue'
import { NAME_READABLE_ENUM } from '../../constants/AccountPropertyConstants.js'
import { savePrimaryAccountProperty } from '../../service/PersonalInfo/PersonalInfoService.js'
import { handleError } from '../../utils/handlers.js'

const { birthdate } = loadState('settings', 'personalInfoParameters', {})

/**
 * Convert a birthdate string value into a Date.
 *
 * @param {string } birthdateValue - e.g. "1987-12-01" or "1987-12-01T00:00:00.000Z"
 * @return {Date}
 */
function birthdateValueToDate(birthdateValue) {
	return new Date(birthdateValue)
}

export default {
	name: 'BirthdaySection',

	components: {
		NcDateTimePickerNative,
		HeaderBar,
	},

	data() {
		let initialValue = null
		if (birthdate.value) {
			initialValue = birthdateValueToDate(birthdate.value)
		}

		return {
			birthdate: {
				...birthdate,
				readable: NAME_READABLE_ENUM[birthdate.name],
			},

			initialValue,
		}
	},

	computed: {
		inputId() {
			return `account-property-${birthdate.name}`
		},

		minDate() {
			// new Date(1, 0, 1) would map the year to 1901
			const date = new Date(0)
			date.setFullYear(1, 0, 1)
			return date
		},

		maxDate() {
			return new Date(9999, 11, 31)
		},

		value() {
			if (!this.birthdate.value) {
				return null
			}
			const date = birthdateValueToDate(this.birthdate.value)
			return Number.isNaN(date.getTime()) ? null : date
		},

		/**
		 * Adjusted value for usage with `NcDateTimePickerNative` (internally `<input="date">`)
		 * The saved value is is UTC and we want to show it the same regardless of the browsers/OSs timezone.
		 * When the adjusted value is displayed and the users timezone is applied, this adjusted value then looks like the UTC value.
		 */
		timezoneAdjustedValue() {
			// example: this.birthdate.value === '1987-12-01T00:00:00.000Z' or '1987-12-01'

			const date = this.value
			if (date === null) {
				return null
			}

			// example: Mon Nov 30 1987 16:00:00 GMT-0800 (Pacific Standard Time)
			// `NcDateTimePickerNative` would show this as 11/30/1987
			const timezoneOffsetMilliseconds = date.getTimezoneOffset() * 60 * 1000
			const adjustedDate = new Date(date.getTime() + timezoneOffsetMilliseconds)

			// example: Tue Dec 01 1987 00:00:00 GMT-0800 (Pacific Standard Time)
			// `NcDateTimePickerNative` will show this as 12/01/1987
			return adjustedDate
		},
	},

	methods: {
		/**
		 * @param {Date|null} value - the picked date or null while the input is only partially filled
		 */
		onInput(value) {
			// the browser clamps overflowing year segments (e.g. 9999999) to 275760-09-13
			if (!(value instanceof Date) || value.getFullYear() < 1 || value.getFullYear() > 9999) {
				return
			}
			this.debouncePropertyChange(value)
		},

		debouncePropertyChange: debounce(async function(value) {
			const day = value.getDate().toString().padStart(2, '0')
			const month = (value.getMonth() + 1).toString().padStart(2, '0')
			const year = value.getFullYear().toString().padStart(4, '0')
			this.birthdate.value = `${year}-${month}-${day}`
			await this.updateProperty(this.value)
		}, 500),

		async updateProperty(value) {
			try {
				const responseData = await savePrimaryAccountProperty(
					this.birthdate.name,
					value.toISOString(),
				)
				this.handleResponse({
					value,
					status: responseData.ocs?.meta?.status,
				})
			} catch (error) {
				this.handleResponse({
					errorMessage: t('settings', 'Unable to update date of birth'),
					error,
				})
			}
		},

		handleResponse({ value, status, errorMessage, error }) {
			if (status === 'ok') {
				this.initialValue = value
			} else {
				this.$emit('update:value', this.initialValue)
				handleError(error, errorMessage)
			}
		},
	},
}
</script>

<style lang="scss" scoped>
section {
	padding: 10px 10px;

	:deep(button:disabled) {
		cursor: default;
	}

	.property__helper-text-message {
		color: var(--color-text-maxcontrast);
		padding: 4px 0;
		display: flex;
		align-items: center;
	}
}
</style>
