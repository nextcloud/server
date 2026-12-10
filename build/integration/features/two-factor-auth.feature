# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
Feature: two-factor-auth

	Background:
		Given user "user0" exists
		And As an "admin"
		And creating the group "twofactor"
		And user "user0" belongs to group "twofactor"
		And two-factor authentication is enforced for group "twofactor"
		And the cookie jar is reset

	Scenario: a login is redirected to the challenge selection
		When submitting the login form as "user0" using the browser session
		Then the response redirects to "/index.php/login/selectchallenge"
		And the browser session has no access to the account of "user0"

	Scenario: a user outside the enforced group logs in without a second factor
		Given user "user1" exists
		When submitting the login form as "user1" using the browser session
		Then the HTTP status code should be "303"
		And the browser session has access to the account of "user1"

	Scenario: a user in an excluded group logs in without a second factor
		Given user "user1" exists
		And creating the group "notwofactor"
		And user "user1" belongs to group "notwofactor"
		And two-factor authentication is enforced for all users except group "notwofactor"
		When submitting the login form as "user1" using the browser session
		Then the HTTP status code should be "303"
		And the browser session has access to the account of "user1"

	Scenario: a user outside an excluded group has to pass a second factor
		Given user "user1" exists
		And creating the group "notwofactor"
		And two-factor authentication is enforced for all users except group "notwofactor"
		When submitting the login form as "user1" using the browser session
		Then the response redirects to "/index.php/login/selectchallenge"
		And the browser session has no access to the account of "user1"

	Scenario: a login is complete when two-factor authentication is no longer enforced
		Given two-factor authentication is not enforced
		When submitting the login form as "user0" using the browser session
		Then the HTTP status code should be "303"
		And the browser session has access to the account of "user0"

	Scenario: WebDAV refuses the login password of a user who has to pass a second factor
		When requesting "/remote.php/dav/files/user0/" with "PROPFIND" using basic auth
		Then the HTTP status code should be "401"

	Scenario: WebDAV accepts an app password of a user who has to pass a second factor
		Given user "user0" has an app password
		When requesting "/remote.php/dav/files/user0/" with "PROPFIND" using the app password of "user0"
		Then the HTTP status code should be "207"

	Scenario: a login whose session could not be saved still needs its second factor
		When logging in using web as "user0" with a timezone offset that is not valid UTF-8
		Then the HTTP status code should be "500"
		And the browser session has no access to the account of "user0"

	Scenario: the app password of another user in the session does not replace the second factor
		Given user "user1" exists
		And user "user1" has an app password
		And requesting "/ocs/v2.php/cloud/user" with "GET" using the app password of "user1" and the browser session
		And the HTTP status code should be "200"
		When submitting the login form as "user0" using the browser session
		Then the HTTP status code should be "303"
		And the browser session has no access to the account of "user0"

	Scenario: a session whose session token belongs to another user is logged out
		Given user "user1" exists
		And Logging in using web as "user1"
		When logging in using web as "user0" with a timezone offset that is not valid UTF-8
		Then the HTTP status code should be "500"
		And the browser session has no access to the account of "user1"

	Scenario: renewing the session token of a login keeps its pending second factor
		Given user "user1" exists
		And User "user1" uploads file with content "shared note" to "/note.txt"
		And as "user1" creating a share with
			| path      | note.txt               |
			| shareType | 3                      |
			| password  | Link-password-2fa-test |
		And logging in using web as "user0" with a timezone offset that is not valid UTF-8
		And the HTTP status code should be "500"
		When the password "Link-password-2fa-test" of the last link share is sent as an anonymous request using the browser session
		Then the HTTP status code should be "303"
		And the browser session has no access to the account of "user0"
