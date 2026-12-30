/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IToken } from '../store/authtoken.ts'

import { createTestingPinia } from '@pinia/testing'
import { fireEvent, getByRole, queryByRole } from '@testing-library/vue'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import AuthTokenAccessDialog from './AuthTokenAccessDialog.vue'
import AuthTokenExpirySelect from './AuthTokenExpirySelect.vue'
import { TokenType, useAuthTokenStore } from '../store/authtoken.ts'

enableAutoUnmount(afterEach)

const getCapabilities = vi.hoisted(() => vi.fn(() => ({})))
vi.mock('@nextcloud/capabilities', () => ({ getCapabilities }))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (app: string, key: string, fallback: unknown) => key === 'grantable_apps'
		? [
				{ id: 'spreed', name: 'Talk', icon: '', scopes: [{ id: 'spreed:rooms:read', name: 'Read conversations' }, { id: 'spreed:rooms:write', name: 'Send messages' }] },
				{ id: 'deck', name: 'Deck', icon: '', scopes: [{ id: 'deck:cards:read', name: 'Read cards' }] },
				{ id: 'text', name: 'Text', icon: '', scopes: [] },
			]
		: fallback,
}))

const NcDialog = {
	props: ['buttons'],
	template: '<form @submit.prevent><slot /><button v-for="button in buttons" :key="button.label" :type="button.type ?? \'button\'" @click="button.callback?.()">{{ button.label }}</button></form>',
}

function makeToken(scope: IToken['scope']): IToken {
	return {
		id: 1,
		name: 'Phone',
		type: TokenType.PERMANENT_TOKEN,
		lastActivity: 1700000000,
		canDelete: true,
		canRename: true,
		scope,
	}
}

function mountDialog(token?: IToken) {
	return mount(AuthTokenAccessDialog, {
		props: { token, open: true },
		attachTo: document.body,
		global: {
			stubs: { NcDialog },
			plugins: [createTestingPinia({ createSpy: vi.fn })],
		},
	})
}

describe('AuthTokenAccessDialog', () => {
	const button = (wrapper: ReturnType<typeof mountDialog>, name: string) => getByRole(wrapper.element as HTMLElement, 'button', { name })
	const checkbox = (wrapper: ReturnType<typeof mountDialog>, name: string) => getByRole(wrapper.element as HTMLElement, 'checkbox', { name }) as HTMLInputElement

	it('saves nothing when the access is unchanged', async () => {
		const dialog = mountDialog(makeToken({ filesystem: false }))
		const store = useAuthTokenStore()

		await fireEvent.click(button(dialog, 'Save'))
		await flushPromises()

		expect(store.setTokenScopes).not.toHaveBeenCalled()
	})

	it('shows a partly granted area as mixed', () => {
		const dialog = mountDialog(makeToken({ filesystem: true, scopes: ['dav:calendar:read', 'dav:contacts:read', 'dav:contacts:write'] }))

		expect(checkbox(dialog, 'Calendar').indeterminate).toBe(true)
		expect(checkbox(dialog, 'View calendars').checked).toBe(true)
		expect(checkbox(dialog, 'Can edit calendars').checked).toBe(false)
		expect(checkbox(dialog, 'Contacts').checked).toBe(true)
		expect(checkbox(dialog, 'Contacts').indeterminate).toBe(false)
	})

	it('shows part of an app as mixed, and the whole app once every part is ticked', async () => {
		const dialog = mountDialog(makeToken({ filesystem: true, scopes: ['spreed:rooms:read'] }))
		expect(checkbox(dialog, 'Talk').indeterminate).toBe(true)

		await fireEvent.click(checkbox(dialog, 'Send messages'))

		expect(checkbox(dialog, 'Talk').checked).toBe(true)
		expect(checkbox(dialog, 'Talk').indeterminate).toBe(false)
	})

	it('groups the options under their area or app', () => {
		const dialog = mountDialog(makeToken({ filesystem: true, scopes: ['dav:calendar:read'] }))
		const group = (name: string) => getByRole(dialog.element as HTMLElement, 'group', { name })

		expect(getByRole(group('Calendar'), 'checkbox', { name: 'View calendars' })).toBeTruthy()
		expect(getByRole(group('Talk'), 'checkbox', { name: 'Send messages' })).toBeTruthy()
	})

	it('lists no parts for an app with only one', () => {
		const dialog = mountDialog(makeToken({ filesystem: true, scopes: ['dav:calendar:read'] }))

		expect(queryByRole(dialog.element as HTMLElement, 'checkbox', { name: 'Read cards' })).toBeNull()
	})

	it.each([
		[{ notifications: {} }, true],
		[{}, false],
	])('offers notifications with capabilities %o: %s', (capabilities, shown) => {
		getCapabilities.mockReturnValue(capabilities)
		const dialog = mountDialog(makeToken({ filesystem: true, scopes: ['dav:calendar:read'] }))

		expect(queryByRole(dialog.element as HTMLElement, 'checkbox', { name: 'Notifications across all apps' }) !== null).toBe(shown)
	})

	it('unticks the whole area with its own grant', async () => {
		const dialog = mountDialog(makeToken({ filesystem: true, scopes: ['dav:calendar:read', 'dav:calendar:write'] }))

		await fireEvent.click(checkbox(dialog, 'View calendars'))

		expect(checkbox(dialog, 'Calendar').checked).toBe(false)
		expect(checkbox(dialog, 'Calendar').indeterminate).toBe(false)
		expect(checkbox(dialog, 'Can edit calendars').checked).toBe(false)
	})

	it('needs at least one area in Custom', async () => {
		const dialog = mountDialog(makeToken({ filesystem: true, scopes: ['dav:calendar:read', 'dav:calendar:write'] }))
		const store = useAuthTokenStore()

		await fireEvent.click(checkbox(dialog, 'Calendar'))
		await fireEvent.click(button(dialog, 'Save'))
		await flushPromises()

		expect(checkbox(dialog, 'Files').validity.valid).toBe(false)
		expect(store.setTokenScopes).not.toHaveBeenCalled()
	})

	it('needs editable files for an editor', async () => {
		const dialog = mountDialog(makeToken({ filesystem: true, scopes: ['files:files:read', 'files:dav:read', 'deck'] }))
		const store = useAuthTokenStore()

		await fireEvent.click(checkbox(dialog, 'Text'))
		await fireEvent.click(button(dialog, 'Save'))
		await flushPromises()

		expect(checkbox(dialog, 'Files').validationMessage).toBe('Text needs "Can edit files"')
		expect(store.setTokenScopes).not.toHaveBeenCalled()

		await fireEvent.click(checkbox(dialog, 'Can edit files'))
		await fireEvent.click(button(dialog, 'Save'))
		await flushPromises()

		expect(store.setTokenScopes).toHaveBeenCalledOnce()
	})

	it('allows an editor without files', async () => {
		const dialog = mountDialog(makeToken({ filesystem: false, scopes: ['deck'] }))
		const store = useAuthTokenStore()

		await fireEvent.click(checkbox(dialog, 'Text'))
		await fireEvent.click(button(dialog, 'Save'))
		await flushPromises()

		expect(store.setTokenScopes).toHaveBeenCalledOnce()
	})

	it('saves the new scopes and keeps the ones it can not show', async () => {
		const token = makeToken({ filesystem: false, scopes: ['dav:contacts:read', 'dav:contacts:write', 'app:deck'] })
		const dialog = mountDialog(token)
		const store = useAuthTokenStore()
		vi.mocked(store.setTokenScopes).mockResolvedValue(true)

		expect(dialog.text()).toContain('access set outside of Settings')
		await fireEvent.click(checkbox(dialog, 'Calendar'))
		await fireEvent.click(button(dialog, 'Save'))
		await flushPromises()

		expect(store.setTokenScopes).toHaveBeenCalledWith(token, ['dav:contacts:read', 'dav:contacts:write', 'dav:calendar:read', 'dav:calendar:write', 'app:deck'])
	})

	it('saves the kept scopes alone when every area is unticked', async () => {
		const token = makeToken({ filesystem: false, scopes: ['dav:calendar:read', 'dav:calendar:write', 'app:deck'] })
		const dialog = mountDialog(token)
		const store = useAuthTokenStore()
		vi.mocked(store.setTokenScopes).mockResolvedValue(true)

		await fireEvent.click(checkbox(dialog, 'Calendar'))
		await fireEvent.click(button(dialog, 'Save'))
		await flushPromises()

		expect(store.setTokenScopes).toHaveBeenCalledWith(token, ['app:deck'])
	})

	it('needs a name to create a token', async () => {
		const dialog = mountDialog()
		const store = useAuthTokenStore()

		await fireEvent.click(button(dialog, 'Create'))
		await flushPromises()

		expect(store.addToken).not.toHaveBeenCalled()
		expect((dialog.find('input[type="text"]').element as HTMLInputElement).validationMessage).toBe('Enter a name for the app password')
	})

	it('does not mark the empty name invalid before creating', () => {
		const dialog = mountDialog()

		expect((dialog.find('input[type="text"]').element as HTMLInputElement).validity.valid).toBe(true)
	})

	it('tells screen readers that the name is required', () => {
		const dialog = mountDialog()

		expect(dialog.find('input[type="text"]').attributes('aria-required')).toBe('true')
	})

	it('accepts the name again once it is typed', async () => {
		const dialog = mountDialog()
		const store = useAuthTokenStore()
		vi.mocked(store.addToken).mockResolvedValue({ token: 'secret', loginName: 'alice', deviceToken: makeToken({ filesystem: true }) })

		await fireEvent.click(button(dialog, 'Create'))
		await dialog.find('input[type="text"]').setValue('Thunderbird')
		await fireEvent.click(button(dialog, 'Create'))
		await flushPromises()

		expect(store.addToken).toHaveBeenCalledWith('Thunderbird', null, null)
	})

	it('creates a token with the chosen preset', async () => {
		const dialog = mountDialog()
		const store = useAuthTokenStore()
		const response = { token: 'secret', loginName: 'alice', deviceToken: makeToken({ filesystem: true }) }
		vi.mocked(store.addToken).mockResolvedValue(response)

		await dialog.find('input[type="text"]').setValue('Thunderbird')
		await dialog.find('input[value="calendarContacts"]').setValue(true)
		await fireEvent.click(button(dialog, 'Create'))
		await flushPromises()

		expect(store.addToken).toHaveBeenCalledWith('Thunderbird', ['dav:calendar:read', 'dav:calendar:write', 'dav:contacts:read', 'dav:contacts:write'], null)
		expect(dialog.emitted('created')).toEqual([[response]])
	})

	it('creates a token with the chosen lifetime', async () => {
		const dialog = mountDialog()
		const store = useAuthTokenStore()
		vi.mocked(store.addToken).mockResolvedValue({ token: 'secret', loginName: 'alice', deviceToken: makeToken({ filesystem: true }) })

		await dialog.find('input[type="text"]').setValue('CI')
		await dialog.findComponent(AuthTokenExpirySelect).vm.$emit('update:modelValue', 90)
		await fireEvent.click(button(dialog, 'Create'))
		await flushPromises()

		expect(store.addToken).toHaveBeenCalledWith('CI', null, 90)
	})

	it('does not offer a lifetime when editing', () => {
		const dialog = mountDialog(makeToken({ filesystem: true }))

		expect(dialog.findComponent(AuthTokenExpirySelect).exists()).toBe(false)
	})
})
