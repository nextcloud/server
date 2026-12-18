# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

Feature: file-versions
	Background:
		Given using new dav path

  # Regression test for file version downloads returning "404 File not found: versions in 'root'".
  # The versions/trash bin collections are attached to the DAV root lazily during beforeMethod,
  # so an early GET handler that resolved the request path too eagerly aborted the request.
  # This exercises the full plugin stack: a real previous version must be downloadable via DAV.
	Scenario: Download a previous version of a file via the versions DAV endpoint
		Given user "admin" uploads file with content "first version" and mtime "1111111111" to "/versioned.txt"
		And user "admin" uploads file with content "second version" and mtime "2222222222" to "/versioned.txt"
		When user "admin" downloads version "1111111111" of file "/versioned.txt"
		Then the HTTP status code should be "200"
		And Downloaded content should be "first version"

	Scenario: Restoring a version that does not fit into the free space is refused
		Given As an "admin"
		And user "user0" exists
		And user "user0" has a quota of "1 MB"
		And the HTTP status code should be "200"
		And user "user0" uploads a file of "400000" bytes with mtime "1111111111" to "/report.bin"
		And user "user0" uploads file with content "x" and mtime "2222222222" to "/report.bin"
		And user "user0" uploads a file of "700000" bytes with mtime "2222222222" to "/filler.bin"
		When user "user0" restores version "1111111111" of file "/report.bin"
		Then the HTTP status code should be "507"
		And as "user0" gets properties of file "/report.bin" with
			| {DAV:}getcontentlength |
		And the single response should contain a property "{DAV:}getcontentlength" with value "1"

	Scenario: Restoring a smaller version of a file in a full account is allowed
		Given As an "admin"
		And user "user0" exists
		And user "user0" has a quota of "1 MB"
		And the HTTP status code should be "200"
		And user "user0" uploads file with content "x" and mtime "1111111111" to "/report.bin"
		And user "user0" uploads a file of "400000" bytes with mtime "2222222222" to "/report.bin"
		And user "user0" uploads a file of "600000" bytes with mtime "2222222222" to "/filler.bin"
		When user "user0" restores version "1111111111" of file "/report.bin"
		Then the HTTP status code should be "201"
		And as "user0" gets properties of file "/report.bin" with
			| {DAV:}getcontentlength |
		And the single response should contain a property "{DAV:}getcontentlength" with value "1"

	Scenario: Restoring a version updates the size of the parent folders
		Given user "user0" exists
		And user "user0" created a folder "/one"
		And user "user0" uploads a file of "3000" bytes with mtime "1111111111" to "/one/data.bin"
		And user "user0" uploads file with content "x" and mtime "2222222222" to "/one/data.bin"
		When user "user0" restores version "1111111111" of file "/one/data.bin"
		Then the HTTP status code should be "201"
		And as "user0" gets properties of folder "/one" with
			| {http://owncloud.org/ns}size |
		And the single response should contain a property "{http://owncloud.org/ns}size" with value "3000"
