/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import BackupCodesDialog from './BackupCodesDialog.vue'

vi.mock('@nextcloud/capabilities', () => ({
	getCapabilities: () => ({ theming: { name: 'MyCloud' } }),
}))

const print = vi.hoisted(() => vi.fn())
vi.mock('../service/PrintService.ts', () => ({ print }))

// Renders inline instead of teleporting, with the actions next to the content
const NcDialogStub = {
	props: ['name'],
	emits: ['update:open'],
	template: '<div role="dialog" :aria-label="name"><slot /><slot name="actions" /><button @click="$emit(\'update:open\', false)">Close</button></div>',
}

const codes = ['code1', 'code2', 'code3']

/**
 * Mount the dialog with three codes
 */
function mountDialog() {
	return mount(BackupCodesDialog, {
		props: { codes },
		global: { stubs: { NcDialog: NcDialogStub } },
	})
}

describe('BackupCodesDialog', () => {
	it('lists every code', () => {
		const wrapper = mountDialog()

		const list = wrapper.get('[aria-label="List of backup codes"]')
		expect(list.findAll('li').map((item) => item.text())).toEqual(codes)
	})

	it('downloads the codes as a text file named after the instance', () => {
		const wrapper = mountDialog()

		const download = wrapper.findAll('a').find((link) => link.text() === 'Download')!
		expect(download.attributes('download')).toBe('MyCloud-backup-codes.txt')
		expect(decodeURIComponent(download.attributes('href')!)).toBe('data:text/plain,code1\ncode2\ncode3\n')
	})

	it('prints the codes', async () => {
		const wrapper = mountDialog()

		await wrapper.findAll('button').find((button) => button.text() === 'Print')!.trigger('click')
		expect(print).toHaveBeenCalledWith(codes)
	})

	it('emits close when the dialog is closed', async () => {
		const wrapper = mountDialog()

		await wrapper.findAll('button').find((button) => button.text() === 'Close')!.trigger('click')
		expect(wrapper.emitted('close')).toHaveLength(1)
	})
})
