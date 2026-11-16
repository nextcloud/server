# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
Feature: resumable-upload
	Background:
		Given using api version "1"
		And using new dav path
		And user "user0" exists

	Scenario: Upload a new file in several requests
		Given user "user0" creates a resumable upload of "7340032" bytes to "/resumable.bin"
		Then the HTTP status code should be "201"
		And the response should have the resumable upload location
		When user "user0" appends "3145728" bytes to the resumable upload
		Then the HTTP status code should be "204"
		And the resumable upload of user "user0" should have offset "3145728"
		When user "user0" completes the resumable upload
		Then the HTTP status code should be "201"
		And the resumable upload of user "user0" should not exist
		When As an "user0"
		And Downloading file "/resumable.bin"
		Then Downloaded content should be the resumable upload

	Scenario: Overwrite an existing file
		Given User "user0" uploads file with content "old content" to "/resumable.txt"
		And user "user0" creates a resumable upload of "1048576" bytes to "/resumable.txt"
		When user "user0" completes the resumable upload
		Then the HTTP status code should be "204"
		When As an "user0"
		And Downloading file "/resumable.txt"
		Then Downloaded content should be the resumable upload

	Scenario: Append at the wrong offset
		Given user "user0" creates a resumable upload of "1048576" bytes to "/resumable.bin"
		And user "user0" appends "1024" bytes to the resumable upload
		When user "user0" appends to the resumable upload at offset "1"
		Then the HTTP status code should be "409"
		And the resumable upload of user "user0" should have offset "1024"

	Scenario: Cancel an upload
		Given user "user0" creates a resumable upload of "1048576" bytes to "/resumable.bin"
		And user "user0" appends "1024" bytes to the resumable upload
		When user "user0" cancels the resumable upload
		Then the HTTP status code should be "204"
		And the resumable upload of user "user0" should not exist
		And as "user0" the file "/resumable.bin" does not exist

	Scenario: The upload of a user is not accessible by other users
		Given user "user1" exists
		And user "user0" creates a resumable upload of "1048576" bytes to "/resumable.bin"
		When user "user1" appends "1024" bytes to the resumable upload
		Then the HTTP status code should be "403"
		And the resumable upload of user "user0" should have offset "0"

	Scenario: Upload through a public link
		Given As an "user0"
		And user "user0" created a folder "/public"
		And as "user0" creating a share with
		  | path | public |
		  | shareType | 3 |
		  | permissions | 15 |
		And a resumable upload of "2097152" bytes is created on the last share at "/resumable.bin"
		Then the HTTP status code should be "201"
		And the response should have the resumable upload location
		When user "" appends "1048576" bytes to the resumable upload
		Then the HTTP status code should be "204"
		And the resumable upload of user "" should have offset "1048576"
		When user "" completes the resumable upload
		Then the HTTP status code should be "201"
		When As an "user0"
		And Downloading file "/public/resumable.bin"
		Then Downloaded content should be the resumable upload
