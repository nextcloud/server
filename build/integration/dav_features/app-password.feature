# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
Feature: WebDAV app password authentication

	@BruteforceProtection
	Scenario: A revoked app password is rejected and counted as a failed login
		Given the admin has a WebDAV app password
		When the admin makes a WebDAV request with that app password
		Then the WebDAV app password request returns 207
		When the admin's WebDAV app password is revoked
		And the admin makes a WebDAV request with that app password
		Then the WebDAV app password request returns 401
		And one failed WebDAV login is recorded
