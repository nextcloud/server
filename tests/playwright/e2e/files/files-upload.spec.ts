/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '../../support/fixtures/files-page.ts'
import { mkdir } from '../../support/utils/dav.ts'

const FILES = [
	'one.txt',
	'two.txt',
	'three.txt',
	'four.txt',
	'five.txt',
]

test.describe('files: Upload', () => {
	test.beforeEach(async ({ page, user, filesListPage }) => {
		await mkdir(page.request, user, '/empty')
		await filesListPage.open()
		await filesListPage.navigateToFolder('empty')
	})

	test('fetches each uploaded file once and reloads the folder once', async ({ page, user, filesListPage }) => {
		const folderPath = `/remote.php/dav/files/${user.userId}/empty/`

		let uploading = false
		const propfinds: string[] = []
		page.on('request', (request) => {
			if (request.method() === 'PUT') {
				uploading = true
			} else if (uploading && request.method() === 'PROPFIND') {
				propfinds.push(`${request.headers().depth} ${decodeURIComponent(new URL(request.url()).pathname)}`)
			}
		})

		const chooser = page.waitForEvent('filechooser')
		await page.locator('[data-cy-upload-picker]').first().getByRole('button', { name: 'New' }).click()
		await page.getByRole('menuitem', { name: 'Upload files' }).click()
		await (await chooser).setFiles(FILES.map((name) => ({ name, mimeType: 'text/plain', buffer: Buffer.from(name) })))

		for (const name of FILES) {
			await expect(filesListPage.getRowForFile(name)).toBeVisible()
		}

		const expected = [`1 ${folderPath}`, ...FILES.map((name) => `0 ${folderPath}${name}`)]
		await expect.poll(() => [...propfinds].sort()).toEqual(expected.sort())
	})
})
