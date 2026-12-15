/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import 'cypress-axe'
import './commands.ts'

// Remove with Node 22
// Ensure that we can use `Promise.withResolvers` - works in browser but on Node we need Node 22+
import 'core-js/actual/promise/with-resolvers.js'

// Fix ResizeObserver loop limit exceeded happening in Cypress only
// @see https://github.com/cypress-io/cypress/issues/20341
Cypress.on('uncaught:exception', err => !err.message.includes('ResizeObserver loop limit exceeded'))
Cypress.on('uncaught:exception', err => !err.message.includes('ResizeObserver loop completed with undelivered notifications'))

// Disable service workers: the files app registers one for the previews, whose requests can
// outlive the page Cypress cleared between tests. A late response then sets a session cookie
// while the next user logs in, and that user ends up logged out (401).
Cypress.on('window:before:load', (win) => {
	delete Object.getPrototypeOf(win.navigator).serviceWorker
})
