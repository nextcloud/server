/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { cleanup, fireEvent, render } from '@testing-library/vue'
import { AxiosError, AxiosHeaders } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const initialState = vi.hoisted(() => ({
	'cors-allowed-origins': ['https://app.example.com'] as string[],
	'cors-public-shares': false,
}))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (_app: string, key: keyof typeof initialState) => initialState[key],
}))

const put = vi.hoisted(() => vi.fn())
vi.mock('@nextcloud/axios', async (importActual) => ({
	...(await importActual<object>()),
	default: { put },
}))

const showError = vi.hoisted(() => vi.fn())
vi.mock('@nextcloud/dialogs', () => ({ showError, showSuccess: vi.fn() }))

import CorsSettings from './CorsSettings.vue'

describe('CorsSettings', () => {
	beforeEach(() => {
		initialState['cors-allowed-origins'] = ['https://app.example.com']
		put.mockReset()
		showError.mockReset()
	})
	afterEach(cleanup)

	it('shows the allowed origins one per line', () => {
		initialState['cors-allowed-origins'] = ['https://a.test', 'https://*.b.test']
		const { getByRole } = render(CorsSettings)

		expect(getByRole('textbox', { name: 'Allowed origins' })).toHaveValue('https://a.test\nhttps://*.b.test')
	})

	it('warns when any origin is allowed', async () => {
		const { getByRole, findByText, queryByText } = render(CorsSettings)
		expect(queryByText(/With \* any website/)).toBeNull()

		await fireEvent.update(getByRole('textbox', { name: 'Allowed origins' }), 'https://a.test\n*')

		expect(await findByText(/With \* any website/)).toBeInTheDocument()
	})

	it('saves the trimmed origins and the public share switch', async () => {
		put.mockResolvedValue({ data: { origins: ['https://a.test'], publicShares: true } })
		const { getByRole } = render(CorsSettings)

		await fireEvent.update(getByRole('textbox', { name: 'Allowed origins' }), ' https://a.test/ \n\n')
		await fireEvent.click(getByRole('switch', { name: 'Allow cross-origin access to public shares' }))
		await fireEvent.click(getByRole('button', { name: 'Save' }))

		expect(put).toHaveBeenCalledWith(
			expect.stringContaining('/settings/api/admin/cors'),
			{ origins: ['https://a.test/'], publicShares: true },
			expect.any(Object),
		)
		await vi.waitFor(() => expect(getByRole('textbox', { name: 'Allowed origins' })).toHaveValue('https://a.test'))
	})

	it('shows an invalid origin at the field', async () => {
		const response = { status: 400, data: { message: 'Invalid origin: null' }, statusText: '', headers: {}, config: { headers: new AxiosHeaders() } }
		put.mockRejectedValue(new AxiosError('Bad Request', '400', undefined, undefined, response))
		const { getByRole, findByText } = render(CorsSettings)

		await fireEvent.click(getByRole('button', { name: 'Save' }))

		expect(await findByText('Invalid origin: null')).toBeInTheDocument()
		expect(showError).not.toHaveBeenCalled()
	})
})
