# SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
Feature: dav-v2-public
	Background:
		Given using api version "1"

	Scenario: See note to recipient in public shares
		Given using new dav path
		And As an "admin"
		And user "user0" exists
		And user "user1" exists
		And As an "user1"
		And user "user1" created a folder "/testshare"
		And as "user1" creating a share with
		  | path | testshare |
		  | shareType | 3 |
		  | permissions | 1 |
		  | note | Hello |
		And As an "user0"
		Given using new public dav path
		When Requesting share note on dav endpoint
		Then the single response should contain a property "{http://nextcloud.org/ns}note" with value "Hello"

	Scenario: Downloading a file from public share with Ajax header
		Given using new dav path
		And As an "admin"
		And user "user0" exists
		And user "user1" exists
		And As an "user1"
		And user "user1" created a folder "/testshare"
		When User "user1" uploads file "data/green-square-256.png" to "/testshare/image.png"
		And as "user1" creating a share with
		  | path | testshare |
		  | shareType | 3 |
		  | permissions | 1 |
		And As an "user0"
		Given using new public dav path
		When Downloading public file "/image.png"
		Then the downloaded file has the content of "/testshare/image.png" from "user1" data

	# Test that downloading files work to ensure e.g. the viewer works or files can be downloaded
	Scenario: Downloading a file from public share without Ajax header and disabled s2s share
		Given using new dav path
		And As an "admin"
		And user "user0" exists
		And user "user1" exists
		And As an "user1"
		And user "user1" created a folder "/testshare"
		When User "user1" uploads file "data/green-square-256.png" to "/testshare/image.png"
		And as "user1" creating a share with
		  | path | testshare |
		  | shareType | 3 |
		  | permissions | 1 |
		And As an "user0"
		Given parameter "outgoing_server2server_share_enabled" of app "files_sharing" is set to "no"
		Given using new public dav path
		When Downloading public file "/image.png" without ajax header
		Then the downloaded file has the content of "/testshare/image.png" from "user1" data

	Scenario: Downloading a zip file from public share using POST with requesttoken and disabled s2s share
		Given using new dav path
		And As an "admin"
		And user "user1" exists
		And As an "user1"
		And user "user1" created a folder "/testshare"
		And User "user1" uploads file "data/green-square-256.png" to "/testshare/image.png"
		And User "user1" uploads file with content "text" to "/testshare/text.txt"
		And as "user1" creating a share with
		  | path | testshare |
		  | shareType | 3 |
		  | permissions | 1 |
		And parameter "outgoing_server2server_share_enabled" of app "files_sharing" is set to "no"
		Given using new public dav path
		When Downloading public zip file for entries '"image.png","text.txt"' using POST with requesttoken
		Then the HTTP status code should be "200"
		And the downloaded file is a zip file
		And the downloaded zip file contains a file named "image.png" with the contents of "/testshare/image.png" from "user1" data
		And the downloaded zip file contains a file named "text.txt" with the contents of "/testshare/text.txt" from "user1" data

	Scenario: Downloading a zip file from public share using POST without requesttoken and disabled s2s share
		Given using new dav path
		And As an "admin"
		And user "user1" exists
		And As an "user1"
		And user "user1" created a folder "/testshare"
		And User "user1" uploads file with content "text" to "/testshare/text.txt"
		And as "user1" creating a share with
		  | path | testshare |
		  | shareType | 3 |
		  | permissions | 1 |
		And parameter "outgoing_server2server_share_enabled" of app "files_sharing" is set to "no"
		Given using new public dav path
		When Downloading public zip file for entries '"text.txt"' using POST
		Then the HTTP status code should be "401"

	Scenario: Listing a public share without ajax header and disabled s2s share
		Given using new dav path
		And As an "admin"
		And user "user1" exists
		And As an "user1"
		And user "user1" created a folder "/testshare"
		And as "user1" creating a share with
		  | path | testshare |
		  | shareType | 3 |
		  | permissions | 1 |
		And parameter "outgoing_server2server_share_enabled" of app "files_sharing" is set to "no"
		Given using new public dav path
		When Listing public folder with OCS-APIRequest header
		Then the HTTP status code should be "401"

	Scenario: Finalizing a public chunked upload with COPY is not allowed
		Given using new dav path
		And user "user0" exists
		And As an "user0"
		And user "user0" created a folder "/public-upload"
		And User "user0" uploads file with content "original content" to "/public-upload/target.txt"
		And as "user0" creating a share with
			| path         | public-upload |
			| shareType    | 3             |
			| publicUpload | true          |
		And creating a new public chunking upload with id "chunking-public-copy"
		And uploading new public chunk file "1" with "AAAAA" to id "chunking-public-copy"
		When copying new public chunk file with id "chunking-public-copy" to "/target.txt"
		Then the HTTP status code should be "405"
		And Downloading file "/public-upload/target.txt" as "user0"
		Then Downloaded content should be "original content"

	Scenario: Finalizing a public chunked upload with MOVE overwrites the target
		Given using new dav path
		And user "user0" exists
		And As an "user0"
		And user "user0" created a folder "/public-upload"
		And User "user0" uploads file with content "original content" to "/public-upload/target.txt"
		And as "user0" creating a share with
			| path         | public-upload |
			| shareType    | 3             |
			| publicUpload | true          |
		And creating a new public chunking upload with id "chunking-public-move"
		And uploading new public chunk file "1" with "AAAAA" to id "chunking-public-move"
		When moving new public chunk file with id "chunking-public-move" to "/target.txt"
		Then the HTTP status code should be "204"
		And Downloading file "/public-upload/target.txt" as "user0"
		Then Downloaded content should be "AAAAA"

	Scenario: Finalizing a public chunked upload with MOVE overwrites the target without delete permission
		Given using new dav path
		And user "user0" exists
		And As an "user0"
		And user "user0" created a folder "/public-upload"
		And User "user0" uploads file with content "original content" to "/public-upload/target.txt"
		And as "user0" creating a share with
			| path        | public-upload |
			| shareType   | 3             |
			| permissions | 7             |
		And creating a new public chunking upload with id "chunking-public-update"
		And uploading new public chunk file "1" with "AAAAA" to id "chunking-public-update"
		When moving new public chunk file with id "chunking-public-update" to "/target.txt"
		Then the HTTP status code should be "204"
		And Downloading file "/public-upload/target.txt" as "user0"
		Then Downloaded content should be "AAAAA"

	Scenario: Moving a public upload chunk onto a file of a read-only share does not delete it
		Given using new dav path
		And user "user0" exists
		And As an "user0"
		And user "user0" created a folder "/public-readonly"
		And User "user0" uploads file with content "original content" to "/public-readonly/target.txt"
		And as "user0" creating a share with
			| path        | public-readonly |
			| shareType   | 3               |
			| permissions | 1               |
		And creating a new public chunking upload with id "chunking-public-readonly"
		And uploading new public chunk file "1" with "AAAAA" to id "chunking-public-readonly"
		When moving public chunk "1" of upload "chunking-public-readonly" to "/target.txt"
		Then the HTTP status code should be "403"
		And Downloading file "/public-readonly/target.txt" as "user0"
		Then Downloaded content should be "original content"

	Scenario: Copying a public upload folder onto a folder of a read-only share does not delete it
		Given using new dav path
		And user "user0" exists
		And As an "user0"
		And user "user0" created a folder "/public-readonly"
		And user "user0" created a folder "/public-readonly/sub"
		And User "user0" uploads file with content "original content" to "/public-readonly/sub/target.txt"
		And as "user0" creating a share with
			| path        | public-readonly |
			| shareType   | 3               |
			| permissions | 1               |
		And creating a new public chunking upload with id "chunking-public-copy-folder"
		When copying public upload folder "chunking-public-copy-folder" to "/sub"
		Then the HTTP status code should be "405"
		And Downloading file "/public-readonly/sub/target.txt" as "user0"
		Then Downloaded content should be "original content"

	Scenario: Moving a public upload chunk onto a file of a share without update permission does not replace it
		Given using new dav path
		And user "user0" exists
		And As an "user0"
		And user "user0" created a folder "/public-create"
		And User "user0" uploads file with content "original content" to "/public-create/target.txt"
		And as "user0" creating a share with
			| path        | public-create |
			| shareType   | 3             |
			| permissions | 5             |
		And creating a new public chunking upload with id "chunking-public-create"
		And uploading new public chunk file "1" with "AAAAA" to id "chunking-public-create"
		When moving public chunk "1" of upload "chunking-public-create" to "/target.txt"
		Then the HTTP status code should be "403"
		And Downloading file "/public-create/target.txt" as "user0"
		Then Downloaded content should be "original content"

	Scenario: Download a folder
		Given using new dav path
		And As an "admin"
		And user "user0" exists
		And user "user0" created a folder "/testshare"
		And user "user0" created a folder "/testshare/testFolder"
		When User "user0" uploads file "data/textfile.txt" to "/testshare/testFolder/text.txt"
		When User "user0" uploads file "data/green-square-256.png" to "/testshare/testFolder/image.png"
		And as "user0" creating a share with
		  | path | testshare |
		  | shareType | 3 |
		  | permissions | 1 |
		And As an "user1"
		Given using new public dav path
		When Downloading public folder "testFolder"
		Then the downloaded file is a zip file
		Then the downloaded zip file contains a folder named "testFolder/"
		And the downloaded zip file contains a file named "testFolder/text.txt" with the contents of "/testshare/testFolder/text.txt" from "user0" data
		And the downloaded zip file contains a file named "testFolder/image.png" with the contents of "/testshare/testFolder/image.png" from "user0" data

	# After the link share was created the initiator gets a second, read-only path to the
	# shared folder. Nodes are ordered by path descending, so "/z-child" is found before
	# "/parent/z-child" and the shareable path has to be picked explicitly.
	Scenario: Downloading a file from a public share of a folder the initiator can also reach without share permission
		Given using new dav path
		And As an "admin"
		And user "user0" exists
		And user "user1" exists
		And As an "user0"
		And user "user0" created a folder "/parent"
		And user "user0" created a folder "/parent/z-child"
		And User "user0" uploads file with content "shared content" to "/parent/z-child/text.txt"
		And folder "/parent" of user "user0" is shared with user "user1" with permissions 31
		And user "user1" accepts last share
		And as "user1" creating a share with
		  | path | parent/z-child |
		  | shareType | 3 |
		  | permissions | 1 |
		Then the OCS status code should be "100"
		And the HTTP status code should be "200"
		And save the last share data as "publicLink"
		And folder "/parent/z-child" of user "user0" is shared with user "user1" with permissions 1
		And user "user1" accepts last share
		And restore the last share data from "publicLink"
		And As an "user0"
		Given using new public dav path
		When Downloading public file "/text.txt"
		Then the HTTP status code should be "200"
		And Downloaded content should be "shared content"
