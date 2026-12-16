/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { AuthenticationResponseJSON, PublicKeyCredentialRequestOptionsJSON } from '@simplewebauthn/browser'

import Axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { startAuthentication as startWebauthnAuthentication } from '@simplewebauthn/browser'
import { logger } from '../utils/logger.ts'

export class NoValidCredentials extends Error {}

/**
 * Start webautn authentication
 * This loads the challenge, connects to the authenticator and returns the repose that needs to be sent to the server.
 *
 * @param loginName Name to login
 */
export async function startAuthentication(loginName: string) {
	const url = generateUrl('/login/webauthn/start')

	const { data } = await Axios.post<PublicKeyCredentialRequestOptionsJSON>(url, { loginName })
	if (!data.allowCredentials || data.allowCredentials.length === 0) {
		logger.error('No valid credentials returned for webauthn')
		throw new NoValidCredentials()
	}
	return await startWebauthnAuthentication({ optionsJSON: data })
}

/**
 * Verify webauthn authentication
 *
 * @param authData The authentication data to sent to the server
 * @param redirectUrl The URL the login form was asked to redirect to after the login
 */
export async function finishAuthentication(authData: AuthenticationResponseJSON, redirectUrl?: string) {
	const url = generateUrl('/login/webauthn/finish')

	const { data } = await Axios.post(url, { data: JSON.stringify(authData), redirect_url: redirectUrl })
	return data
}
