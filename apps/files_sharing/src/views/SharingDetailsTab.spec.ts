/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SharingDetailsTab from './SharingDetailsTab.vue'
import SharesMixin from '../mixins/SharesMixin.js'
import Config from '../services/ConfigService.ts'

type Ctx = ReturnType<typeof buildContext>

function buildContext(overrides: Partial<Ctx> = {}) {
	const ctx = {
		passwordError: false,
		creating: false,
		writeNoteToRecipientIsChecked: true,
		sharingPermission: '31',
		setCustomPermissions: false,

		fileInfo: { path: '/foo', name: 'foo' },
		share: {
			_share: { id: null },
			id: null,
			permissions: 31,
			type: 3,
			shareWith: '',
			attributes: null,
			note: '',
			newPassword: undefined as string | undefined,
		},

		config: { allowCustomTokens: false },
		bundledPermissions: { ALL: 31, ALL_FILE: 15 },
		hasUnsavedPassword: false,
		hasExpirationDate: false,
		isFolder: false,
		isNewShare: true,
		isPasswordProtected: false,
		isPublicShare: true,

		isValidShareAttribute: (v: unknown) => typeof v === 'string' && v.length > 0,
		updateAtomicPermissions: vi.fn(),
		addShare: vi.fn().mockResolvedValue({ id: 42, _share: { id: 42 } }),
		queueUpdate: vi.fn().mockResolvedValue(undefined),
		getNode: vi.fn().mockResolvedValue(undefined),

		$emit: vi.fn(),
		$refs: { externalShareActions: [] as unknown[], externalLinkActions: [] as unknown[] },

		...overrides,
	}
	return ctx
}

async function callSaveShare(ctx: Ctx) {
	return SharingDetailsTab.methods.saveShare.call(ctx)
}

describe('SharingDetailsTab.saveShare — password guard', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	describe('new public share with invalid password', () => {
		it('blocks when newPassword is empty string', async () => {
			const ctx = buildContext({
				isPublicShare: true,
				isNewShare: true,
				isPasswordProtected: true,
				hasUnsavedPassword: true,
				share: { ...buildContext().share, newPassword: '' },
			})

			await callSaveShare(ctx)

			expect(ctx.passwordError).toBe(true)
			expect(ctx.addShare).not.toHaveBeenCalled()
			expect(ctx.queueUpdate).not.toHaveBeenCalled()
		})

		it('blocks when newPassword is undefined', async () => {
			const ctx = buildContext({
				isPublicShare: true,
				isNewShare: true,
				isPasswordProtected: true,
				hasUnsavedPassword: false,
				share: { ...buildContext().share, newPassword: undefined },
			})

			await callSaveShare(ctx)

			expect(ctx.passwordError).toBe(true)
			expect(ctx.addShare).not.toHaveBeenCalled()
			expect(ctx.queueUpdate).not.toHaveBeenCalled()
		})
	})

	describe('new public share with valid password', () => {
		it('creates the share with the password in the payload', async () => {
			const ctx = buildContext({
				isPublicShare: true,
				isNewShare: true,
				isPasswordProtected: true,
				hasUnsavedPassword: true,
				share: { ...buildContext().share, newPassword: 'myPass123' },
			})

			await callSaveShare(ctx)

			expect(ctx.passwordError).toBe(false)
			expect(ctx.addShare).toHaveBeenCalledTimes(1)
			expect(ctx.addShare).toHaveBeenCalledWith(expect.objectContaining({ password: 'myPass123' }))
		})
	})

	describe('new non-public share (regression guard for #59254)', () => {
		it('never blocks on the password guard, even when isPasswordProtected leaks true', async () => {
			const ctx = buildContext({
				isPublicShare: false,
				isNewShare: true,
				isPasswordProtected: true,
				hasUnsavedPassword: false,
				share: { ...buildContext().share, type: 0, newPassword: undefined },
			})

			await callSaveShare(ctx)

			expect(ctx.passwordError).toBe(false)
			expect(ctx.addShare).toHaveBeenCalledTimes(1)
		})
	})

	describe('existing public share (update path)', () => {
		it('does not run the new-share password guard', async () => {
			const ctx = buildContext({
				isPublicShare: true,
				isNewShare: false,
				isPasswordProtected: true,
				hasUnsavedPassword: false,
				share: { ...buildContext().share, id: 42, _share: { id: 42 }, newPassword: undefined },
			})

			await callSaveShare(ctx)

			expect(ctx.passwordError).toBe(false)
			expect(ctx.addShare).not.toHaveBeenCalled()
			expect(ctx.queueUpdate).toHaveBeenCalledTimes(1)
		})
	})

	describe('password checkbox unchecked', () => {
		it('omits password from the create payload', async () => {
			const ctx = buildContext({
				isPublicShare: true,
				isNewShare: true,
				isPasswordProtected: false,
				hasUnsavedPassword: false,
			})

			await callSaveShare(ctx)

			expect(ctx.passwordError).toBe(false)
			expect(ctx.addShare).toHaveBeenCalledTimes(1)
			const payload = ctx.addShare.mock.calls[0][0] as Record<string, unknown>
			expect(payload).not.toHaveProperty('password')
		})
	})
})

describe('SharingDetailsTab.saveShare — video verification on creation', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	/**
	 * @param type the share type
	 */
	function newProtectedShare(type: number) {
		return buildContext({
			isPublicShare: true,
			isNewShare: true,
			isPasswordProtected: true,
			isPasswordProtectedByTalk: true,
			isEmailShareType: type === 4,
			hasUnsavedPassword: true,
			share: { ...buildContext().share, type, newPassword: 'myPass123', sendPasswordByTalk: true },
		})
	}

	it('creates a mail share with video verification enabled', async () => {
		const ctx = newProtectedShare(4)

		await callSaveShare(ctx)

		expect(ctx.addShare).toHaveBeenCalledWith(expect.objectContaining({ password: 'myPass123', sendPasswordByTalk: true }))
	})

	it('leaves link share creation unchanged', async () => {
		const ctx = newProtectedShare(3)

		await callSaveShare(ctx)

		const payload = ctx.addShare.mock.calls[0][0] as Record<string, unknown>
		expect(payload).not.toHaveProperty('sendPasswordByTalk')
	})
})

describe('SharingDetailsTab.addShare', () => {
	it('sends sendPasswordByTalk the way the share API expects it', async () => {
		const createShare = vi.fn().mockResolvedValue({ id: 42 })
		const share = { shareType: 4, shareWith: 'a@example.com', password: 'myPass123', sendPasswordByTalk: true }

		await SharingDetailsTab.methods.addShare.call({ path: '/foo', createShare } as never, share)

		expect(createShare).toHaveBeenCalledWith(expect.objectContaining({ password: 'myPass123', sendPasswordByTalk: 'true' }))
	})
})

describe('SharingDetailsTab.allPermissions — capped by what the resharer holds', () => {
	/**
	 * @param sharePermissions what the current user received on the node
	 * @param isFolder whether the shared node is a folder
	 */
	function permissionsFor(sharePermissions: string | undefined, isFolder = true) {
		const ctx = {
			isFolder,
			fileInfo: { sharePermissions },
			bundledPermissions: { ALL: 31, ALL_FILE: 15 },
		} as never
		const grantable = SharingDetailsTab.computed.grantablePermissions.call(ctx)
		return SharingDetailsTab.computed.allPermissions.call({ ...(ctx as object), grantablePermissions: grantable })
	}

	it('keeps every bit when the user owns the node', () => {
		expect(permissionsFor('31')).toBe('31')
	})

	it('drops delete when the incoming share has no delete permission', () => {
		expect(permissionsFor('23')).toBe('23')
	})

	it('drops create and delete on a read-only reshare', () => {
		expect(permissionsFor('17')).toBe('17')
	})

	it('caps file shares against ALL_FILE', () => {
		expect(permissionsFor('31', false)).toBe('15')
	})

	it('falls back to full permissions when the DAV property is missing', () => {
		expect(permissionsFor(undefined)).toBe('31')
	})
})

describe('SharingDetailsTab.hasExpirationDate — default remote expiration', () => {
	beforeEach(() => {
		vi.useFakeTimers({ now: new Date('2026-01-01T12:00:00Z') })
		window.OC.appConfig = { core: { defaultRemoteExpireDateEnabled: true, defaultRemoteExpireDate: 7 } }
	})

	afterEach(() => {
		vi.useRealTimers()
		delete window.OC.appConfig
	})

	it('sets the default remote expiration date when re-enabled', () => {
		const ctx = {
			isUserShare: false,
			isGroupShare: false,
			isRemoteShare: true,
			isPublicShare: false,
			config: new Config(),
			share: { expireDate: '' },
			formatDateToString: SharesMixin.methods.formatDateToString,
		}
		const defaultExpiryDate = SharingDetailsTab.computed.defaultExpiryDate.call(ctx as never)

		expect(() => SharingDetailsTab.computed.hasExpirationDate.set.call({ ...ctx, defaultExpiryDate } as never, true)).not.toThrow()
		expect(ctx.share.expireDate).toBe('2026-01-08')
	})
})
