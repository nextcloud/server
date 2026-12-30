<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { useQRCode } from '@vueuse/integrations/useQRCode'

const props = defineProps<{
	link: string
}>()

const qrCode = useQRCode(() => props.link)
</script>

<template>
	<img :src="qrCode" alt="">
</template>
