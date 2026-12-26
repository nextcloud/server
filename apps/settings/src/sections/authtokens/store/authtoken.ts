/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { n, t } from '@nextcloud/l10n'
import { addPasswordConfirmationInterceptors, confirmPassword, PwdConfirmationMode } from '@nextcloud/password-confirmation'
import { generateUrl } from '@nextcloud/router'
import { defineStore } from 'pinia'
import logger from '../../../logger.ts'

const BASE_URL = generateUrl('/settings/personal/authtokens')
addPasswordConfirmationInterceptors(axios)

export enum TokenType {
	TEMPORARY_TOKEN = 0,
	PERMANENT_TOKEN = 1,
	WIPING_TOKEN = 2,
	ONETIME_TOKEN = 3,
}

export interface ITokenScope {
	filesystem: boolean
	/**
	 * Scopes the app password is limited to, missing for all access
	 */
	scopes?: string[]
}

export interface IToken {
	id: number
	canDelete: boolean
	canRename: boolean
	current?: true
	/**
	 * Last activity as UNIX timestamp (in seconds)
	 */
	lastActivity: number
	/**
	 * Hard expiration date set by the server's maximum lifetime, as UNIX timestamp (in seconds)
	 */
	maxExpires?: number | null
	/**
	 * What created the token, such as "app_password" or "oauth2". Null for tokens from before it was recorded
	 */
	origin?: string | null
	name: string
	type: TokenType
	scope: ITokenScope
}

export interface IRevokeAllResponse {
	revoked: number[]
}

export interface ITokenResponse {
	/**
	 * The device token created
	 */
	deviceToken: IToken
	/**
	 * User who is assigned with this token
	 */
	loginName: string
	/**
	 * The token for authentication
	 */
	token: string
}

/**
 * Most recently active first
 *
 * @param tokens Tokens to sort in place
 */
function sortByActivity(tokens: IToken[]): IToken[] {
	return tokens.sort((t1, t2) => t2.lastActivity - t1.lastActivity)
}

export const useAuthTokenStore = defineStore('auth-token', {
	state() {
		return {
			tokens: loadState<IToken[]>('settings', 'app_tokens', []),
		}
	},
	getters: {
		/**
		 * Long-lived tokens: anything that is neither a session nor a one-time login,
		 * so an unknown type stays visible and revocable
		 *
		 * @param state Current store state
		 */
		appPasswords(state): IToken[] {
			return sortByActivity(state.tokens.filter((token) => token.type !== TokenType.TEMPORARY_TOKEN && token.type !== TokenType.ONETIME_TOKEN))
		},

		/**
		 * Logins with the account password, which expire on their own when idle
		 *
		 * @param state Current store state
		 */
		sessions(state): IToken[] {
			return sortByActivity(state.tokens.filter((token) => token.type === TokenType.TEMPORARY_TOKEN))
		},

		/**
		 * Must stay in step with `destroyOthers()` server side, or the confirmation
		 * count disagrees with what actually gets revoked.
		 *
		 * @param state Current store state
		 */
		revocableCount(state): number {
			return state.tokens.filter((token) => !token.current && token.type !== TokenType.WIPING_TOKEN).length
		},

		/**
		 * Left alone by a bulk revoke, because cancelling a pending wipe must stay deliberate.
		 *
		 * @param state Current store state
		 */
		wipePendingCount(state): number {
			return state.tokens.filter((token) => !token.current && token.type === TokenType.WIPING_TOKEN).length
		},
	},
	actions: {
		/**
		 * Update a token on server
		 *
		 * @param token Token to update, `scope` may carry only the changed keys
		 */
		async updateToken(token: Omit<IToken, 'scope'> & { scope: Partial<ITokenScope> | { scopes: string[] | null } }) {
			const { data } = await axios.put<{ scope: ITokenScope }>(`${BASE_URL}/${token.id}`, token, { confirmPassword: PwdConfirmationMode.Strict })
			return data
		},

		/**
		 * Add a new token
		 *
		 * @param name The token name
		 * @param scopes Scopes to limit the token to, null for all access
		 * @param expiresInDays Days until the token stops working, null for no own limit
		 */
		async addToken(name: string, scopes: string[] | null = null, expiresInDays: number | null = null) {
			logger.debug('Creating a new app token')

			// Let the failure reach the caller: AuthTokenAccessDialog is the one that
			// reports it, the same way updateToken leaves reporting to its callers.
			const { data } = await axios.post<ITokenResponse>(BASE_URL, { name, oneTime: true, scopes, expiresInDays }, { confirmPassword: PwdConfirmationMode.Strict })

			this.tokens.push(data.deviceToken)
			logger.debug('App token created')
			return data
		},

		/**
		 * Replace the secret of an app password, keeping its name and access
		 *
		 * @param token Token to regenerate
		 * @param expiresInDays Days until the new password stops working, null for no own limit
		 */
		async regenerateToken(token: IToken, expiresInDays: number | null = null) {
			logger.debug('Regenerating app token', { token })

			// Let the failure reach the caller, like addToken
			const { data } = await axios.post<ITokenResponse>(`${BASE_URL}/${token.id}/regenerate`, { expiresInDays }, { confirmPassword: PwdConfirmationMode.Strict })

			this.tokens = [...this.tokens.filter(({ id }) => id !== token.id), data.deviceToken]
			logger.debug('App token regenerated')
			return data
		},

		/**
		 * Delete a given app token
		 *
		 * @param token Token to delete
		 */
		async deleteToken(token: IToken) {
			logger.debug('Deleting app token', { token })

			this.tokens = this.tokens.filter(({ id }) => id !== token.id)

			try {
				await axios.delete(`${BASE_URL}/${token.id}`, { confirmPassword: PwdConfirmationMode.Strict })
				logger.debug('App token deleted')
				return true
			} catch (error) {
				logger.error('Could not delete app token', { error })
				showError(t('settings', 'Could not delete the app token'))
				// Restore
				this.tokens.push(token)
			}
			return false
		},

		/**
		 * Reconciles from the returned ids rather than clearing optimistically: the
		 * server keeps wipe-pending tokens, so it revokes fewer than we asked.
		 */
		async deleteAllOtherTokens() {
			logger.debug('Revoking all other app tokens')

			try {
				const { data } = await axios.delete<IRevokeAllResponse>(BASE_URL, { confirmPassword: PwdConfirmationMode.Strict })
				const revoked = new Set(data.revoked)
				this.tokens = this.tokens.filter(({ id }) => !revoked.has(id))
				logger.debug('Other app tokens revoked', { count: data.revoked.length })
				showSuccess(n('settings', 'Revoked %n other session or app password', 'Revoked %n other sessions and app passwords', data.revoked.length))
				return data
			} catch (error) {
				logger.error('Could not revoke the other app tokens', { error })
				showError(t('settings', 'Could not revoke the other sessions and app passwords'))
			}
			return null
		},

		/**
		 * Wipe a token and the connected device
		 *
		 * @param token Token to wipe
		 */
		async wipeToken(token: IToken) {
			logger.debug('Wiping app token', { token })

			try {
				await confirmPassword()

				await axios.post(`${BASE_URL}/wipe/${token.id}`)
				logger.debug('App token marked for wipe', { token })

				token.type = TokenType.WIPING_TOKEN
				token.canRename = false // wipe tokens can not be renamed
				return true
			} catch (error) {
				logger.error('Could not wipe app token', { error })
				showError(t('settings', 'Error while wiping the device with the token'))
			}
			return false
		},

		/**
		 * Rename an existing token
		 *
		 * @param token The token to rename
		 * @param newName The new name to set
		 */
		async renameToken(token: IToken, newName: string) {
			logger.debug(`renaming app token ${token.id} from ${token.name} to '${newName}'`)

			const oldName = token.name
			token.name = newName

			try {
				await this.updateToken(token)
				logger.debug('App token name updated')
				return true
			} catch (error) {
				logger.error('Could not update app token name', { error })
				showError(t('settings', 'Error while updating device token name'))
				// Restore
				token.name = oldName
			}
			return false
		},

		/**
		 * Set scope of the token
		 *
		 * @param token Token to set scope
		 * @param scope scope to set
		 * @param value value to set
		 */
		async setTokenScope(token: IToken, scope: 'filesystem', value: boolean) {
			logger.debug('Updating app token scope', { token, scope, value })

			const oldVal = token.scope[scope]
			token.scope[scope] = value

			try {
				await this.updateToken(token)
				logger.debug('app token scope updated')
				return true
			} catch (error) {
				logger.error('could not update app token scope', { error })
				showError(t('settings', 'Error while updating device token scope'))
				// Restore
				token.scope[scope] = oldVal
			}
			return false
		},

		/**
		 * Change what the token can reach
		 *
		 * @param token Token to change
		 * @param scopes Scopes to limit the token to, null for all access
		 */
		async setTokenScopes(token: IToken, scopes: string[] | null) {
			logger.debug('Updating app token scopes', { token, scopes })

			try {
				// `scopes: null` has to be sent explicitly, it is what clears the limit
				const data = await this.updateToken({ ...token, scope: { scopes } })
				token.scope = data.scope
				logger.debug('App token scopes updated')
				return true
			} catch (error) {
				logger.error('Could not update app token scopes', { error })
				showError(t('settings', 'Could not save the access'))
			}
			return false
		},
	},

})
