/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IToken } from '../store/authtoken.ts'

import { createTestingPinia } from '@pinia/testing'
import { getByRole } from '@testing-library/vue'
import { enableAutoUnmount, mount } from '@vue/test-utils'
import { useQRCode } from '@vueuse/integrations/useQRCode'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'

// Mock @nextcloud/dialogs so the wipe action's showConfirmation call resolves
// synchronously in tests. Hoisted so it's installed before AuthToken.vue imports.
const showConfirmationMock = vi.hoisted(() => vi.fn())
vi.mock('@nextcloud/dialogs', () => ({
	showConfirmation: showConfirmationMock,
}))

const navEntries = vi.hoisted(() => ({ value: { logout: { href: '/logout?requesttoken=abc' } } as Record<string, { href: string }> }))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (_app: string, key: string, fallback?: unknown) => (key === 'settingsNavEntries' ? navEntries.value : fallback),
}))

vi.mock('@vueuse/integrations/useQRCode', async () => {
	const { computed, toValue } = await import('vue')
	return { useQRCode: vi.fn((text: string) => computed(() => `qr:${toValue(text)}`)) }
})

import NcActionCheckbox from '@nextcloud/vue/components/NcActionCheckbox'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import AuthToken from './AuthToken.vue'
import AuthTokenAccessDialog from './AuthTokenAccessDialog.vue'
import AuthTokenDeleteDialog from './AuthTokenDeleteDialog.vue'
import AuthTokenSetupDialog from './AuthTokenSetupDialog.vue'
import { TokenType, useAuthTokenStore } from '../store/authtoken.ts'
import { detect } from '../utils/userAgentDetect.ts'

// AuthToken.vue reads window.OC.theme.productName, which the test window lacks
;(window as unknown as { OC: { theme: { productName: string } } }).OC.theme = { productName: 'Nextcloud' }

enableAutoUnmount(afterEach)

function makeToken(overrides: Partial<IToken> = {}): IToken {
	return {
		id: 1,
		name: 'Test device',
		type: TokenType.PERMANENT_TOKEN,
		lastActivity: 1700000000,
		canDelete: true,
		canRename: true,
		scope: { filesystem: true },
		...overrides,
	}
}

function mountAuthToken(token: IToken, { stubs = {}, attachTo }: { stubs?: Record<string, object | boolean>, attachTo?: HTMLElement } = {}) {
	return mount(AuthToken, {
		props: { token },
		attachTo,
		global: {
			stubs: {
				NcActions: true,
				NcActionButton: true,
				NcActionCheckbox: true,
				NcButton: true,
				NcDateTime: true,
				NcIconSvgWrapper: true,
				NcTextField: true,
				...stubs,
			},
			plugins: [createTestingPinia({
				createSpy: vi.fn,
				initialState: { 'auth-token': { tokens: [token] } },
			})],
		},
	})
}

function mountDeleteDialog(token: IToken, open = true) {
	return mount(AuthTokenDeleteDialog, {
		props: { token, open },
		global: {
			stubs: {
				NcDialog: { template: '<div><slot /></div>' },
			},
		},
	})
}

describe('AuthToken revoke flow', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	it('does not call deleteToken when the revoke action is triggered (dialog opens first)', async () => {
		const token = makeToken()
		const wrapper = mountAuthToken(token)
		const store = useAuthTokenStore()

		;(wrapper.vm as unknown as { revoke: () => void }).revoke()
		await nextTick()

		const dialog = wrapper.findComponent(AuthTokenDeleteDialog)
		expect(dialog.exists()).toBe(true)
		expect(dialog.props('open')).toBe(true)
		expect(store.deleteToken).not.toHaveBeenCalled()
	})

	it('calls deleteToken only after the dialog emits confirm', async () => {
		const token = makeToken()
		const wrapper = mountAuthToken(token)
		const store = useAuthTokenStore()

		;(wrapper.vm as unknown as { revoke: () => void }).revoke()
		await nextTick()

		const dialog = wrapper.findComponent(AuthTokenDeleteDialog)
		dialog.vm.$emit('confirm')
		dialog.vm.$emit('update:open', false)
		await nextTick()

		expect(store.deleteToken).toHaveBeenCalledTimes(1)
		expect(store.deleteToken).toHaveBeenCalledWith(token)
	})

	it('does not call deleteToken when the dialog is dismissed without confirming', async () => {
		const token = makeToken()
		const wrapper = mountAuthToken(token)
		const store = useAuthTokenStore()

		;(wrapper.vm as unknown as { revoke: () => void }).revoke()
		await nextTick()

		const dialog = wrapper.findComponent(AuthTokenDeleteDialog)
		dialog.vm.$emit('update:open', false)
		await nextTick()

		// Dialog is v-if'd off the tree once closed
		expect(wrapper.findComponent(AuthTokenDeleteDialog).exists()).toBe(false)
		expect(store.deleteToken).not.toHaveBeenCalled()
	})

	it('passes the wipe-pending token to the dialog when revoke is triggered', async () => {
		const token = makeToken({ type: TokenType.WIPING_TOKEN, canRename: false })
		const wrapper = mountAuthToken(token)

		;(wrapper.vm as unknown as { revoke: () => void }).revoke()
		await nextTick()

		const dialog = wrapper.findComponent(AuthTokenDeleteDialog)
		expect(dialog.exists()).toBe(true)
		expect(dialog.props('open')).toBe(true)
		expect((dialog.props('token') as IToken).type).toBe(TokenType.WIPING_TOKEN)
	})
})

describe('AuthToken rename focus', () => {
	function mountRenamable(token: IToken) {
		return mountAuthToken(token, {
			attachTo: document.body,
			stubs: {
				NcActions: { template: '<div><button>Device settings</button><slot /></div>' },
				NcTextField: { template: '<input>', methods: { select() {} } },
			},
		})
	}

	function actionsButton(wrapper: ReturnType<typeof mountRenamable>) {
		return getByRole(wrapper.element, 'button', { name: 'Device settings' })
	}

	it('returns focus to the actions button after cancelling with Escape', async () => {
		const wrapper = mountRenamable(makeToken())

		;(wrapper.vm as unknown as { startRename: () => void }).startRename()
		await nextTick()
		await wrapper.find('input').trigger('keyup', { key: 'Escape' })
		await nextTick()

		expect(wrapper.find('form').exists()).toBe(false)
		expect(actionsButton(wrapper)).toHaveFocus()
	})

	it('returns focus to the actions button after saving the new name', async () => {
		const token = makeToken()
		const wrapper = mountRenamable(token)
		const store = useAuthTokenStore()

		;(wrapper.vm as unknown as { startRename: () => void }).startRename()
		await nextTick()
		await wrapper.find('form').trigger('submit')
		await nextTick()

		expect(store.renameToken).toHaveBeenCalledWith(token, token.name)
		expect(actionsButton(wrapper)).toHaveFocus()
	})

	it('returns focus to the actions button once the password confirmation closes', async () => {
		const token = makeToken()
		const wrapper = mountRenamable(token)
		const store = useAuthTokenStore()
		const dialogField = document.createElement('input')
		document.body.appendChild(dialogField)
		const dialog = Promise.withResolvers<void>()
		vi.mocked(store.renameToken).mockImplementation(async () => {
			await new Promise((resolve) => setTimeout(resolve))
			dialogField.focus()
			await dialog.promise
			dialogField.remove()
			return true
		})

		;(wrapper.vm as unknown as { startRename: () => void }).startRename()
		await nextTick()
		await wrapper.find('form').trigger('submit')
		await vi.waitFor(() => expect(dialogField).toHaveFocus(), { interval: 1 })
		dialog.resolve()

		await vi.waitFor(() => expect(actionsButton(wrapper)).toHaveFocus(), { interval: 1 })
	})
})

describe('AuthToken action labels', () => {
	it('labels each action with its own text', () => {
		const wrapper = mountAuthToken(makeToken(), {
			stubs: {
				NcActions: { template: '<ul><slot /></ul>' },
				NcActionButton: false,
				NcButton: false,
			},
		})

		const labels = wrapper.findAll('button').map((button) => button.text())
		expect(labels).toEqual(expect.arrayContaining(['Rename', 'Revoke', 'Wipe device']))
	})
})

describe('AuthTokenSetupDialog QR code', () => {
	beforeEach(() => {
		vi.mocked(useQRCode).mockClear()
	})

	it('only generates the login QR code when requested', async () => {
		const wrapper = mount(AuthTokenSetupDialog, {
			props: { token: { token: 'app-password', loginName: 'admin', deviceToken: makeToken() } },
			global: {
				stubs: {
					NcDialog: { template: '<div><slot /></div>' },
					NcIconSvgWrapper: true,
				},
			},
		})

		expect(useQRCode).not.toHaveBeenCalled()

		getByRole(wrapper.element, 'button', { name: 'Show QR code for mobile apps' }).click()
		await vi.waitFor(() => expect(wrapper.find('img').exists()).toBe(true))

		expect(wrapper.find('img').attributes('src')).toBe('qr:nc://login/user:admin&password:app-password&server:http://nextcloud.local')
	})

	// The credentials are shown as text, so the QR code is redundant for screen readers
	it('hides the QR code from assistive technology', async () => {
		const wrapper = mount(AuthTokenSetupDialog, {
			props: { token: { token: 'app-password', loginName: 'admin', deviceToken: makeToken() } },
			global: {
				stubs: {
					NcDialog: { template: '<div><slot /></div>' },
					NcIconSvgWrapper: true,
				},
			},
		})

		getByRole(wrapper.element, 'button', { name: 'Show QR code for mobile apps' }).click()
		await vi.waitFor(() => expect(wrapper.find('img').exists()).toBe(true))

		expect(wrapper.find('img').element).toHaveAttribute('alt', '')
	})
})

describe('AuthToken wipe flow', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	it('does not call wipeToken when the user rejects the confirmation', async () => {
		showConfirmationMock.mockResolvedValueOnce(false)
		const token = makeToken()
		const wrapper = mountAuthToken(token)
		const store = useAuthTokenStore()

		await (wrapper.vm as unknown as { wipe: () => Promise<void> }).wipe()

		expect(showConfirmationMock).toHaveBeenCalledTimes(1)
		expect(store.wipeToken).not.toHaveBeenCalled()
	})

	it('calls wipeToken when the user accepts the confirmation', async () => {
		showConfirmationMock.mockResolvedValueOnce(true)
		const token = makeToken()
		const wrapper = mountAuthToken(token)
		const store = useAuthTokenStore()

		await (wrapper.vm as unknown as { wipe: () => Promise<void> }).wipe()

		expect(showConfirmationMock).toHaveBeenCalledTimes(1)
		expect(store.wipeToken).toHaveBeenCalledTimes(1)
		expect(store.wipeToken).toHaveBeenCalledWith(token)
	})
})

describe('AuthTokenDeleteDialog wipe-pending warning', () => {
	it('omits the warning for a normal token', () => {
		const token = makeToken({ type: TokenType.PERMANENT_TOKEN })
		const wrapper = mountDeleteDialog(token)
		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
	})

	it('renders an accessible error NcNoteCard for a wipe-pending token', () => {
		const token = makeToken({ type: TokenType.WIPING_TOKEN })
		const wrapper = mountDeleteDialog(token)

		const noteCard = wrapper.findComponent(NcNoteCard)
		expect(noteCard.exists()).toBe(true)
		expect(noteCard.props('type')).toBe('error')
		expect(noteCard.text()).toMatch(/wipe/i)
	})
})

describe('Android Chrome detection', () => {
	it('modern Android Chrome (no Build/ string, post-2021) should match androidChrome', () => {
		const ua = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/132.0.0.0 Mobile Safari/537.36'
		expect(detect(ua)).toEqual({
			id: 'androidChrome',
			version: '132',
		})
	})

	it('legacy Android Chrome (with Build/ string, pre-2021) should match androidChrome', () => {
		const ua = 'Mozilla/5.0 (Linux; Android 10; SM-G973F Build/QP1A) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36'
		expect(detect(ua)).toEqual({
			id: 'androidChrome',
			version: '130',
		})
	})

	it('Android Chrome on tablet (no "Mobile" in UA) should match androidChrome', () => {
		const ua = 'Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'
		expect(detect(ua)).toEqual({
			id: 'androidChrome',
			version: '131',
		})
	})
})

describe('Desktop Chrome regression tests', () => {
	it('Desktop Chrome on Linux should still match chrome', () => {
		const ua = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/132.0.0.0 Safari/537.36'
		expect(detect(ua)).toEqual({
			id: 'chrome',
			version: '132',
			os: 'Linux',
		})
	})
})

describe('Desktop Firefox regression tests', () => {
	it('Desktop Firefox on Linux should still match firefox', () => {
		const ua = 'Mozilla/5.0 (X11; Linux x86_64; rv:124.0) Gecko/20100101 Firefox/124.0'
		expect(detect(ua)).toEqual({
			id: 'firefox',
			version: '124',
			os: 'Linux',
		})
	})
})

describe('AuthToken access', () => {
	it('shows what an app password can reach', () => {
		const wrapper = mountAuthToken(makeToken({ scope: { filesystem: true, scopes: ['files:files:read', 'files:files:write', 'files:dav:read', 'files:dav:write', 'files_sharing:shares:write'] } }))

		expect(wrapper.text()).toContain('· Files')
	})

	it('keeps the filesystem toggle for tokens without scopes only', () => {
		const stubs = { NcActions: { template: '<div><slot /></div>' } }
		expect(mountAuthToken(makeToken(), { stubs }).findComponent(NcActionCheckbox).exists()).toBe(true)
		expect(mountAuthToken(makeToken({ scope: { filesystem: false, scopes: ['dav:calendar:read'] } }), { stubs }).findComponent(NcActionCheckbox).exists()).toBe(false)
	})

	it('opens the access dialog for the token', async () => {
		const token = makeToken()
		const wrapper = mountAuthToken(token, { stubs: { AuthTokenAccessDialog: true } })

		;(wrapper.vm as unknown as { editAccess: () => void }).editAccess()
		await nextTick()

		expect(wrapper.findComponent(AuthTokenAccessDialog).props('token')).toEqual(token)
	})
})

describe('AuthToken row menu', () => {
	it('opens the menu when the row is clicked', async () => {
		const wrapper = mountAuthToken(makeToken())
		expect(wrapper.findComponent(NcActions).props('open')).toBe(false)

		expect(wrapper.find('button').attributes('aria-expanded')).toBe('false')

		await wrapper.find('button').trigger('click')

		expect(wrapper.findComponent(NcActions).props('open')).toBe(true)
		expect(wrapper.find('button').attributes('aria-expanded')).toBe('true')
	})

	const menuStubs = {
		NcActions: { template: '<div><slot /></div>' },
		NcActionLink: { props: ['href'], template: '<a :href="href"><slot /></a>' },
	}

	it('only offers logging out for the current session', () => {
		const wrapper = mountAuthToken(makeToken({ current: true, type: TokenType.TEMPORARY_TOKEN, canDelete: false, canRename: false }), { stubs: menuStubs })

		expect(wrapper.find('a').attributes('href')).toBe('/logout?requesttoken=abc')
		expect(wrapper.find('a').text()).toBe('Log out')
		expect(wrapper.findAllComponents({ name: 'NcActionButton' })).toHaveLength(0)
		expect(wrapper.find('button').attributes('disabled')).toBeUndefined()
		// Log out alone is a navigation popup, not a menu
		expect(wrapper.find('button').attributes('aria-haspopup')).toBeUndefined()
	})

	it('disables only the current session row without a logout URL', () => {
		const saved = navEntries.value
		navEntries.value = {}
		try {
			const wrapper = mountAuthToken(makeToken({ current: true, type: TokenType.TEMPORARY_TOKEN, canDelete: false, canRename: false }))
			expect(wrapper.find('button').attributes('disabled')).toBeDefined()
			expect(mountAuthToken(makeToken()).find('button').attributes('disabled')).toBeUndefined()
		} finally {
			navEntries.value = saved
		}
	})

	it('does not offer logging out for other sessions', () => {
		const wrapper = mountAuthToken(makeToken(), { stubs: menuStubs })

		expect(wrapper.find('a').exists()).toBe(false)
	})
})

describe('AuthToken expiry', () => {
	const now = 1800000000
	const day = 24 * 60 * 60

	beforeEach(() => {
		vi.useFakeTimers({ toFake: ['Date'] })
		vi.setSystemTime(now * 1000)
	})

	afterEach(() => {
		vi.useRealTimers()
	})

	it('shows when the app password expires as one sentence', () => {
		const wrapper = mountAuthToken(makeToken({ maxExpires: now + 3 * day }))

		expect(wrapper.text()).toContain('Expires in 3 days')
	})

	it('shows when an expired app password gets removed', () => {
		const wrapper = mountAuthToken(makeToken({ maxExpires: now - day }))

		expect(wrapper.text()).toContain('Expired')
		expect(wrapper.text()).toContain('Removed in 6 days')
	})
})

describe('AuthToken regenerate', () => {
	const stubs = {
		NcActions: { template: '<div><slot /></div>' },
		NcActionButton: { template: '<button><slot /></button>' },
	}

	it.each([null, 'app_password'])('offers regenerating an app password with origin %s', (origin) => {
		const wrapper = mountAuthToken(makeToken({ origin }), { stubs })

		expect(wrapper.text()).toContain('Regenerate password')
	})

	it('does not offer regenerating a client token', () => {
		const wrapper = mountAuthToken(makeToken({ origin: 'client' }), { stubs })

		expect(wrapper.text()).not.toContain('Regenerate password')
	})
})
