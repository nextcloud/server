/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IUpload, Uploader } from '@nextcloud/files/upload'

import { UploadStatus } from '@nextcloud/files/upload'
import { TypedEventTarget } from 'typescript-event-target'

export function uploadFixture(name: string, totalBytes = 4) {
	const controller = new AbortController()
	return Object.assign(new TypedEventTarget<{ progress: CustomEvent<IUpload>, finished: CustomEvent<IUpload> }>(), {
		source: 'https://cloud.example/dav/files/test/' + name,
		isChunked: false,
		status: UploadStatus.INITIALIZED as IUpload['status'],
		children: [] as IUpload[],
		totalBytes,
		uploadedBytes: 0,
		signal: controller.signal,
		cancel: () => controller.abort(),
	})
}

export function uploaderFixture() {
	return Object.assign(new EventTarget(), { queue: [] as IUpload[] }) as unknown as Uploader
}
