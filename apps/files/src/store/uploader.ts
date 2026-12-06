/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Uploader } from '@nextcloud/files/upload'
import type { UploaderStore } from '../types.ts'

import { getUploader } from '@nextcloud/files/upload'
import { defineStore } from 'pinia'
import { observeUploadOperations } from './uploadOperations.ts'
import { observeUploadBatches } from './uploadBatches.ts'

let uploader: Uploader

/**
 *
 * @param args Arguments forwarded to Pinia
 */
export function useUploaderStore(...args) {
	// Only init on runtime
	uploader = getUploader()
	observeUploadBatches(uploader)
	observeUploadOperations(uploader)

	const store = defineStore('uploader', {
		state: () => ({
			queue: uploader.queue,
		} as UploaderStore),
	})

	return store(...args)
}
