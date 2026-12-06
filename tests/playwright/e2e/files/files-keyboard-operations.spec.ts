/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '../../support/fixtures/files-page.ts'
import { getFileContent, mkdir, uploadContent } from '../../support/utils/dav.ts'

test('copies, cuts and renames a file with the keyboard without leaving a stale selection', async ({ filesListPage, page, user }) => {
	// Three keyboard operations each wait for the list and an independent DAV read.
	test.slow()
	const original = 'notes.txt'
	const renamed = 'résumé #1.txt'
	const content = 'First line\r\nПривет, мир!\n'
	await mkdir(page.request, user, '/copies')
	await mkdir(page.request, user, '/copies/moved')
	await uploadContent(page.request, user, content, 'text/plain', original)
	await filesListPage.open()

	await filesListPage.selectRowForFile(original)
	await page.keyboard.press('ControlOrMeta+c')
	await filesListPage.navigateToFolder('copies')
	await filesListPage.getRowNameLinkForFile('moved').focus()
	await page.keyboard.press('ControlOrMeta+v')
	await expect(filesListPage.getRowForFile(original)).toBeVisible()
	expect(await getFileContent(page.request, user, `copies/${original}`)).toBe(content)

	await filesListPage.selectRowForFile(original)
	await page.keyboard.press('ControlOrMeta+x')
	await filesListPage.navigateToFolder('moved')
	await page.getByText('No files in here', { exact: true }).click()
	await page.keyboard.press('ControlOrMeta+v')
	await expect(filesListPage.getRowForFile(original)).toBeVisible()
	expect(await getFileContent(page.request, user, `copies/moved/${original}`)).toBe(content)

	await filesListPage.selectRowForFile(original)
	await expect(filesListPage.getSelectionActionsToolbar()).toBeVisible()
	await page.keyboard.press('F2')
	const input = filesListPage.getRenameInputForFile(original)
	await input.fill(renamed)
	await input.press('Enter')
	await expect(filesListPage.getRowForFile(renamed)).toBeVisible()
	await expect(filesListPage.getRowForFile(original)).toHaveCount(0)
	await expect(filesListPage.getSelectedRowCheckboxes()).toHaveCount(0)
	await expect(filesListPage.getSelectionActionsToolbar()).toBeHidden()
	expect(await getFileContent(page.request, user, `copies/moved/${renamed}`)).toBe(content)

	await filesListPage.navigateToBreadcrumb('copies')
	await expect(filesListPage.getRowForFile('moved')).toBeVisible()
	await expect(filesListPage.getRowForFile(original)).toHaveCount(0)
	expect(await getFileContent(page.request, user, original)).toBe(content)
})
