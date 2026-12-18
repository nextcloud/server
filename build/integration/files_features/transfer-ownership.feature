# SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
# SPDX-FileCopyrightText: 2016 ownCloud, Inc.
# SPDX-License-Identifier: AGPL-3.0-only
Feature: transfer-ownership

	Scenario: transferring ownership of a file
		Given user "user0" exists
		And user "user1" exists
		And User "user0" uploads file "data/textfile.txt" to "/somefile.txt"
		When transferring ownership from "user0" to "user1"
		And the command was successful
		And As an "user1"
		And using received transfer folder of "user1" as dav path
		Then Downloaded content when downloading file "/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the file "/somefile.txt" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the file "/somefile.txt" exists

	Scenario: transferring ownership of a folder
		Given user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		When transferring ownership from "user0" to "user1"
		And the command was successful
		And As an "user1"
		And using received transfer folder of "user1" as dav path
		Then Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists

	Scenario: transferring ownership from user with risky display name
		Given user "user0" with displayname "user0 \"risky\"? ヂspḷay 'na|\/|e':.#" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		When transferring ownership from "user0" to "user1"
		And the command was successful
		And As an "user1"
		And using received transfer folder of "user1" as dav path
		Then Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And transfer folder name contains "Transferred from user0 -risky- ヂspḷay -na|-|e- on"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists

	Scenario: transferring ownership of file shares
		Given user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And User "user0" uploads file "data/textfile.txt" to "/somefile.txt"
		And file "/somefile.txt" of user "user0" is shared with user "user2" with permissions 19
		And user "user2" accepts last share
		When transferring ownership from "user0" to "user1"
		And the command was successful
		And As an "user2"
		Then Downloaded content when downloading file "/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the file "/somefile.txt" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the file "/somefile.txt" exists
		And As an "user1"
		And Getting info of last share
		And the OCS status code should be "100"
		And Share fields of last share match with
			| uid_owner | user1 |
			| uid_file_owner | user1 |
			| share_with | user2 |

	Scenario: transferring ownership of folder shared with third user
		Given user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user0" is shared with user "user2" with permissions 31
		And user "user2" accepts last share
		When transferring ownership from "user0" to "user1"
		And the command was successful
		And As an "user2"
		Then Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists
		And As an "user1"
		And Getting info of last share
		And the OCS status code should be "100"
		And Share fields of last share match with
			| uid_owner | user1 |
			| uid_file_owner | user1 |
			| share_with | user2 |

	Scenario: transferring ownership of folder shared with transfer recipient
		Given user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user0" is shared with user "user1" with permissions 31
		And user "user1" accepts last share
		When transferring ownership from "user0" to "user1"
		And the command was successful
		And As an "user1"
		Then as "user1" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists
		And Getting info of last share
		And the OCS status code should be "404"

	Scenario: transferring ownership of folder doubly shared with third user
		Given group "group1" exists
		And user "user0" exists
		And user "user1" exists
		And user "user2" exists
    	And user "user2" belongs to group "group1"
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user0" is shared with group "group1" with permissions 31
		And user "user2" accepts last share
		And folder "/test" of user "user0" is shared with user "user2" with permissions 31
		And user "user2" accepts last share
		When transferring ownership from "user0" to "user1"
		And the command was successful
		And As an "user2"
		Then Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists
		And As an "user1"
		And Getting info of last share
		And the OCS status code should be "100"
		And Share fields of last share match with
			| uid_owner | user1 |
			| uid_file_owner | user1 |
			| share_with | user2 |

	Scenario: transferring ownership of file shares to user with the same id as the group
		Given user "user0" exists
		And user "test" exists
		And user "user2" exists
		And group "test" exists
		And user "user2" belongs to group "test"
		And User "user0" uploads file "data/textfile.txt" to "/somefile.txt"
		And file "/somefile.txt" of user "user0" is shared with group "test"
		And user "user2" accepts last share
		When transferring ownership from "user0" to "test"
		And the command was successful
		And As an "user2"
		Then Downloaded content when downloading file "/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the file "/somefile.txt" does not exist
		And using received transfer folder of "user1" as dav path
		And as "test" the file "/somefile.txt" exists
		And As an "test"
		And Getting info of last share
		And the OCS status code should be "100"
		And Share fields of last share match with
			| uid_owner | test |
			| uid_file_owner | test |
			| share_with | test |

	Scenario: transferring ownership of folder reshared with another user
		Given user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And user "user3" exists
		And User "user3" created a folder "/test"
		And User "user3" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user3" is shared with user "user0" with permissions 31
		And user "user0" accepts last share
		And folder "/test" of user "user0" is shared with user "user2" with permissions 31
		And user "user2" accepts last share
		When transferring ownership from "user0" to "user1"
		And the command was successful
		And As an "user2"
		Then Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists
		And As an "user1"
		And Getting info of last share
		And the OCS status code should be "100"
		And Share fields of last share match with
			| uid_owner | user0 |
			| uid_file_owner | user3 |
			| share_with | user2 |

	Scenario: transferring ownership of folder reshared with group to a user in the group
		Given user "user0" exists
		And user "user1" exists
		And user "user3" exists
		And group "group1" exists
		And user "user1" belongs to group "group1"
		And User "user3" created a folder "/test"
		And User "user3" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user3" is shared with user "user0" with permissions 31
		And user "user0" accepts last share
		And folder "/test" of user "user0" is shared with group "group1" with permissions 31
		And user "user1" accepts last share
		When transferring ownership from "user0" to "user1"
		And the command was successful
		And using old dav path
		Then as "user0" the folder "/test" does not exist
		When As an "user1"
		And using received transfer folder of "user1" as dav path
		Then as "user1" the folder "/test" exists
		And Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And Getting info of last share
		And the OCS status code should be "100"
		And Share fields of last share match with
			| uid_owner | user1 |
			| uid_file_owner | user3 |
			| share_with | group1 |

	Scenario: transferring ownership of folder reshared with group to a user not in the group
		Given user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And user "user3" exists
		And group "group1" exists
		And user "user2" belongs to group "group1"
		And User "user3" created a folder "/test"
		And User "user3" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user3" is shared with user "user0" with permissions 31
		And user "user0" accepts last share
		And folder "/test" of user "user0" is shared with group "group1" with permissions 31
		And user "user2" accepts last share
		When transferring ownership from "user0" to "user1"
		And the command was successful
		And As an "user2"
		Then Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists
		And As an "user1"
		And Getting info of last share
		And the OCS status code should be "100"
		And Share fields of last share match with
			| uid_owner | user0 |
			| uid_file_owner | user3 |
			| share_with | group1 |

	Scenario: transferring ownership of folder shared with transfer recipient who created a link share
		Given user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user0" is shared with user "user1" with permissions 31
		And user "user1" accepts last share
		And as "user1" creating a share with
			| path | test/somefile.txt |
			| shareType | 3 |
		And the OCS status code should be "100"
		When transferring ownership from "user0" to "user1"
		And the command was successful
		Then last link share can be downloaded

	Scenario: transferring ownership of folder shared with transfer recipient who created a mail share
		Given dummy mail server is listening
		And user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user0" is shared with user "user1" with permissions 31
		And user "user1" accepts last share
		And as "user1" creating a share with
			| path | test/somefile.txt |
			| shareType | 4 |
			| shareWith | dumy@test.com |
		And the OCS status code should be "100"
		When transferring ownership from "user0" to "user1"
		And the command was successful
		Then last share can be downloaded

	Scenario: transferring ownership of folder owned by transfer recipient with a link share created by the source
		Given user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And User "user1" created a folder "/test"
		And User "user1" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user1" is shared with user "user2" with permissions 31
		And user "user2" accepts last share
		And folder "/test" of user "user2" is shared with user "user0" with permissions 31
		And user "user0" accepts last share
		And as "user0" creating a share with
			| path | test/somefile.txt |
			| shareType | 3 |
		And the OCS status code should be "100"
		When transferring ownership from "user0" to "user1"
		And the command was successful
		Then last link share can be downloaded

	Scenario: transferring ownership of folder shared directly by transfer recipient with a link share created by the source
		Given user "user0" exists
		And user "user1" exists
		And User "user1" created a folder "/test"
		And User "user1" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user1" is shared with user "user0" with permissions 31
		And user "user0" accepts last share
		And as "user0" creating a share with
			| path | test/somefile.txt |
			| shareType | 3 |
		And the OCS status code should be "100"
		When transferring ownership from "user0" to "user1"
		And the command was successful
		Then last link share can be downloaded

	Scenario: transferring ownership of folder shared with source and destination independently with a link share created by destination
		Given user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And User "user2" created a folder "/test"
		And User "user2" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user2" is shared with user "user0" with permissions 31
		And user "user0" accepts last share
		And save the last share data as "survivor"
		And folder "/test" of user "user2" is shared with user "user1" with permissions 17
		And user "user1" accepts last share
		And as "user1" creating a share with
			| path | test/somefile.txt |
			| shareType | 3 |
		And the OCS status code should be "100"
		And save the last share data as "link"
		When transferring ownership from "user0" to "user1"
		And the command was successful
		Then last link share can be downloaded
		When restore the last share data from "survivor"
		And Deleting last share
		And restore the last share data from "link"
		Then last link share can not be downloaded with status "404"

	Scenario: transferring ownership transfers received shares
		Given user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And User "user2" created a folder "/test"
		And folder "/test" of user "user2" is shared with user "user0" with permissions 31
		And user "user0" accepts last share
		When transferring ownership from "user0" to "user1"
		And the command was successful
		And As an "user1"
		And using received transfer folder of "user1" as dav path
		Then as "user1" the folder "/test" exists
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And As an "user2"
		And Getting info of last share
		And the OCS status code should be "100"
		And Share fields of last share match with
			| uid_owner | user2 |
			| uid_file_owner | user2 |
			| share_with | user1 |

	@local_storage
	Scenario: transferring ownership does not transfer external storage
		Given user "user0" exists
		And user "user1" exists
		When transferring ownership from "user0" to "user1"
		And the command was successful
		And As an "user1"
		And using received transfer folder of "user1" as dav path
		Then as "user1" the folder "/local_storage" does not exist

	Scenario: transferring ownership does not fail with shared trashed files
		Given user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And User "user0" created a folder "/sub"
		And User "user0" created a folder "/sub/test"
		And folder "/sub/test" of user "user0" is shared with user "user2" with permissions 31
		And user "user2" accepts last share
		And User "user0" deletes folder "/sub"
		When transferring ownership from "user0" to "user1"
		Then the command was successful

	Scenario: transferring ownership fails with invalid source user
		Given user "user0" exists
		When transferring ownership from "invalid_user" to "user0"
		Then the command output contains the text "Unknown source user"
		And the command failed with exit code 1

	Scenario: transferring ownership fails with invalid target user
		Given user "user0" exists
		When transferring ownership from "user0" to "invalid_user"
		Then the command output contains the text "Unknown destination user invalid_user"
		And the command failed with exit code 1

	Scenario: transferring ownership of a file
		Given user "user0" exists
		And user "user1" exists
		And User "user0" uploads file "data/textfile.txt" to "/somefile.txt"
		When transferring ownership of path "somefile.txt" from "user0" to "user1"
		And the command was successful
		And As an "user1"
		And using received transfer folder of "user1" as dav path
		Then Downloaded content when downloading file "/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the file "/somefile.txt" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the file "/somefile.txt" exists

	Scenario: transferring ownership of a folder
		Given user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		When transferring ownership of path "test" from "user0" to "user1"
		And the command was successful
		And As an "user1"
		And using received transfer folder of "user1" as dav path
		Then Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists

	Scenario: transferring ownership from user with risky display name
		Given user "user0" with displayname "user0 \"risky\"? ヂspḷay 'na|\/|e':.#" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		When transferring ownership of path "test" from "user0" to "user1"
		And the command was successful
		And As an "user1"
		And using received transfer folder of "user1" as dav path
		Then Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And transfer folder name contains "Transferred from user0 -risky- ヂspḷay -na|-|e- on"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists

	Scenario: transferring ownership of path does not affect other files
		Given user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And User "user0" created a folder "/test2"
		And User "user0" uploads file "data/textfile.txt" to "/test2/somefile.txt"
		When transferring ownership of path "test" from "user0" to "user1"
		And the command was successful
		And As an "user1"
		And using received transfer folder of "user1" as dav path
		Then Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And as "user0" the folder "/test2" exists
		And as "user0" the file "/test2/somefile.txt" exists
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists
		And as "user1" the folder "/test2" does not exist

	Scenario: transferring ownership of path does not affect other shares
		Given user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And User "user0" created a folder "/test2"
		And User "user0" uploads file "data/textfile.txt" to "/test2/sharedfile.txt"
		And file "/test2/sharedfile.txt" of user "user0" is shared with user "user1" with permissions 19
		And user "user1" accepts last share
		When transferring ownership of path "test" from "user0" to "user1"
		And the command was successful
		And As an "user1"
		And using received transfer folder of "user1" as dav path
		Then Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And as "user0" the folder "/test2" exists
		And as "user0" the file "/test2/sharedfile.txt" exists
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists
		And as "user1" the folder "/test2" does not exist
		And using old dav path
		And as "user1" the file "/sharedfile.txt" exists
		And As an "user1"
		And Getting info of last share
		And the OCS status code should be "100"
		And Share fields of last share match with
			| uid_owner | user0 |
			| uid_file_owner | user0 |
			| share_with | user1 |

	Scenario: transferring ownership of file shares
		Given user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And file "/test/somefile.txt" of user "user0" is shared with user "user2" with permissions 19
		And user "user2" accepts last share
		When transferring ownership of path "test" from "user0" to "user1"
		And the command was successful
		And As an "user2"
		Then Downloaded content when downloading file "/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists
		And As an "user1"
		And Getting info of last share
		And the OCS status code should be "100"
		And Share fields of last share match with
			| uid_owner | user1 |
			| uid_file_owner | user1 |
			| share_with | user2 |

	Scenario: transferring ownership of folder shared with third user
		Given user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user0" is shared with user "user2" with permissions 31
		And user "user2" accepts last share
		When transferring ownership of path "test" from "user0" to "user1"
		And the command was successful
		And As an "user2"
		Then Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists
		And As an "user1"
		And Getting info of last share
		And the OCS status code should be "100"
		And Share fields of last share match with
			| uid_owner | user1 |
			| uid_file_owner | user1 |
			| share_with | user2 |

	Scenario: transferring ownership of folder shared with transfer recipient
		Given user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user0" is shared with user "user1" with permissions 31
		And user "user1" accepts last share
		When transferring ownership of path "test" from "user0" to "user1"
		And the command was successful
		And As an "user1"
		Then as "user1" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists
		And Getting info of last share
		And the OCS status code should be "404"

	Scenario: transferring ownership of folder doubly shared with third user
		Given group "group1" exists
		And user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And user "user2" belongs to group "group1"
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user0" is shared with group "group1" with permissions 31
		And user "user2" accepts last share
		And folder "/test" of user "user0" is shared with user "user2" with permissions 31
		And user "user2" accepts last share
		When transferring ownership of path "test" from "user0" to "user1"
		And the command was successful
		And As an "user2"
		Then Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists
		And As an "user1"
		And Getting info of last share
		And the OCS status code should be "100"
		And Share fields of last share match with
			| uid_owner | user1 |
			| uid_file_owner | user1 |
			| share_with | user2 |

	Scenario: transferring ownership of path fails for reshares
		Given user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And user "user3" exists
		And User "user3" created a folder "/test"
		And User "user3" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And folder "/test" of user "user3" is shared with user "user0" with permissions 31
		And user "user0" accepts last share
		And folder "/test" of user "user0" is shared with user "user2" with permissions 31
		And user "user2" accepts last share
		When transferring ownership of path "test" from "user0" to "user1"
		Then the command failed with exit code 1
		And the command error output contains the text "Moving a storage (user0/files/test) into another storage (user1) is not allowed"

	Scenario: transferring ownership transfers received shares into subdir when requested
		Given user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And User "user2" created a folder "/transfer-share"
		And User "user2" created a folder "/do-not-transfer"
		And User "user0" created a folder "/sub"
		And folder "/transfer-share" of user "user2" is shared with user "user0" with permissions 31
		And user "user0" accepts last share
		And User "user0" moved folder "/transfer-share" to "/sub/transfer-share"
		And folder "/do-not-transfer" of user "user2" is shared with user "user0" with permissions 31
		And user "user0" accepts last share
		When transferring ownership of path "sub" from "user0" to "user1"
		And the command was successful
		And As an "user1"
		And using received transfer folder of "user1" as dav path
		Then as "user1" the folder "/sub" exists
		And as "user1" the folder "/do-not-transfer" does not exist
		And as "user1" the folder "/sub/do-not-transfer" does not exist
		And as "user1" the folder "/sub/transfer-share" exists
		And using old dav path
		And as "user1" the folder "/transfer-share" does not exist
		And as "user1" the folder "/do-not-transfer" does not exist
		And using old dav path
		And as "user0" the folder "/sub" does not exist
		And as "user0" the folder "/do-not-transfer" exists
		And Getting info of last share
		And the OCS status code should be "404"

	Scenario: transferring ownership does not transfer external storage
		Given user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/sub"
		When transferring ownership of path "sub" from "user0" to "user1"
		And the command was successful
		And As an "user1"
		And using received transfer folder of "user1" as dav path
		Then as "user1" the folder "/local_storage" does not exist

	Scenario: transferring ownership fails with invalid source user
		Given user "user0" exists
		And User "user0" created a folder "/sub"
		When transferring ownership of path "sub" from "invalid_user" to "user0"
		Then the command output contains the text "Unknown source user"
		And the command failed with exit code 1

	Scenario: transferring ownership fails with invalid target user
		Given user "user0" exists
		And User "user0" created a folder "/sub"
		When transferring ownership of path "sub" from "user0" to "invalid_user"
		Then the command output contains the text "Unknown destination user invalid_user"
		And the command failed with exit code 1

	Scenario: transferring ownership fails with invalid path
		Given user "user0" exists
		And user "user1" exists
		When transferring ownership of path "test" from "user0" to "user1"
		Then the command output contains the text "Unknown path provided: test"
		And the command failed with exit code 1

	Scenario: transferring ownership requested by the user
		Given using api version "2"
		And user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And User "user0" uploads file "data/textfile.txt" to "/test/somefile.txt"
		And As an "user0"
		When sending "POST" to "/apps/files/api/v1/transferownership" with
			| path | /test |
			| recipient | user1 |
		And the HTTP status code should be "200"
		And user "user1" accepts the ownership transfer from "user0"
		And the HTTP status code should be "200"
		And the ownership transfer from "user0" to "user1" is carried out
		Then As an "user1"
		And using received transfer folder of "user1" as dav path
		And Downloaded content when downloading file "/test/somefile.txt" with range "bytes=0-6" should be "This is"
		And using old dav path
		And as "user0" the folder "/test" does not exist

	Scenario: transferring ownership requested by the user is only allowed to group members if sharing is restricted to them
		Given using api version "2"
		And user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And As an "admin"
		And group "group0" exists
		And Add user "user0" to the group "group0"
		And Add user "user2" to the group "group0"
		And parameter "shareapi_only_share_with_group_members" of app "core" is set to "yes"
		And User "user0" created a folder "/test"
		And As an "user0"
		When sending "POST" to "/apps/files/api/v1/transferownership" with
			| path | /test |
			| recipient | user1 |
		Then the HTTP status code should be "403"
		And As an "user0"
		And sending "POST" to "/apps/files/api/v1/transferownership" with
			| path | /test |
			| recipient | user2 |
		And the HTTP status code should be "200"

	Scenario: transferring ownership requested by the user is not allowed if sharing is disabled for the user
		Given using api version "2"
		And user "user0" exists
		And user "user1" exists
		And As an "admin"
		And group "nosharing" exists
		And Add user "user0" to the group "nosharing"
		And parameter "shareapi_exclude_groups" of app "core" is set to "yes"
		And parameter "shareapi_exclude_groups_list" of app "core" is set to "nosharing"
		And User "user0" created a folder "/test"
		And As an "user0"
		When sending "POST" to "/apps/files/api/v1/transferownership" with
			| path | /test |
			| recipient | user1 |
		Then the HTTP status code should be "403"

	Scenario: accepting an ownership transfer is not allowed if sharing got restricted since it was requested
		Given using api version "2"
		And user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And As an "user0"
		And sending "POST" to "/apps/files/api/v1/transferownership" with
			| path | /test |
			| recipient | user1 |
		And the HTTP status code should be "200"
		And parameter "shareapi_only_share_with_group_members" of app "core" is set to "yes"
		When user "user1" accepts the ownership transfer from "user0"
		Then the HTTP status code should be "403"

	Scenario: an accepted ownership transfer is not carried out if sharing got restricted since
		Given using api version "2"
		And user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And As an "user0"
		And sending "POST" to "/apps/files/api/v1/transferownership" with
			| path | /test |
			| recipient | user1 |
		And the HTTP status code should be "200"
		And user "user1" accepts the ownership transfer from "user0"
		And the HTTP status code should be "200"
		And parameter "shareapi_only_share_with_group_members" of app "core" is set to "yes"
		When the ownership transfer from "user0" to "user1" is carried out
		Then user "user1" did not receive files transferred from "user0"

	Scenario: transferring ownership requested by the user is allowed if the share API is disabled
		Given using api version "2"
		And user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And parameter "shareapi_enabled" of app "core" is set to "no"
		And As an "user0"
		When sending "POST" to "/apps/files/api/v1/transferownership" with
			| path | /test |
			| recipient | user1 |
		And the HTTP status code should be "200"
		And user "user1" accepts the ownership transfer from "user0"
		And the HTTP status code should be "200"
		And the ownership transfer from "user0" to "user1" is carried out
		Then As an "user1"
		And using received transfer folder of "user1" as dav path
		And as "user1" the folder "/test" exists

	Scenario: transferring ownership requested by the user does not hand over received shares without share permission
		Given using api version "2"
		And user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And User "user0" created a folder "/secret"
		And User "user0" uploads file "data/textfile.txt" to "/secret/plan.txt"
		And folder "/secret" of user "user0" is shared with user "user1" with permissions 1
		And user "user1" accepts last share
		And User "user1" created a folder "/wrap"
		And User "user1" moved folder "/secret" to "/wrap/secret"
		And As an "user1"
		And sending "POST" to "/apps/files/api/v1/transferownership" with
			| path | /wrap |
			| recipient | user2 |
		And the HTTP status code should be "200"
		And user "user2" accepts the ownership transfer from "user1"
		And the HTTP status code should be "200"
		When the ownership transfer from "user1" to "user2" is carried out
		Then As an "user0"
		And Getting info of last share
		And Share fields of last share match with
			| share_with | user1 |
			| permissions | 1 |
		And As an "user2"
		And using received transfer folder of "user2" as dav path
		And as "user2" the folder "/wrap" exists
		And as "user2" the folder "/wrap/secret" does not exist
		And using old dav path
		And As an "user1"
		And Downloaded content when downloading file "/secret/plan.txt" with range "bytes=0-6" should be "This is"

	Scenario: transferring ownership requested by the user does not hand over received shares if resharing is disabled
		Given using api version "2"
		And user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And User "user0" created a folder "/secret"
		And folder "/secret" of user "user0" is shared with user "user1" with permissions 31
		And user "user1" accepts last share
		And User "user1" created a folder "/wrap"
		And User "user1" moved folder "/secret" to "/wrap/secret"
		And parameter "shareapi_allow_resharing" of app "core" is set to "no"
		And As an "user1"
		And sending "POST" to "/apps/files/api/v1/transferownership" with
			| path | /wrap |
			| recipient | user2 |
		And the HTTP status code should be "200"
		And user "user2" accepts the ownership transfer from "user1"
		And the HTTP status code should be "200"
		When the ownership transfer from "user1" to "user2" is carried out
		Then As an "user0"
		And Getting info of last share
		And Share fields of last share match with
			| share_with | user1 |

	Scenario: transferring ownership requested by the user hands over received shares with share permission
		Given using api version "2"
		And user "user0" exists
		And user "user1" exists
		And user "user2" exists
		And User "user0" created a folder "/secret"
		And folder "/secret" of user "user0" is shared with user "user1" with permissions 17
		And user "user1" accepts last share
		And User "user1" created a folder "/wrap"
		And User "user1" moved folder "/secret" to "/wrap/secret"
		And As an "user1"
		And sending "POST" to "/apps/files/api/v1/transferownership" with
			| path | /wrap |
			| recipient | user2 |
		And the HTTP status code should be "200"
		And user "user2" accepts the ownership transfer from "user1"
		And the HTTP status code should be "200"
		When the ownership transfer from "user1" to "user2" is carried out
		Then As an "user0"
		And Getting info of last share
		And Share fields of last share match with
			| share_with | user2 |
		And As an "user2"
		And using received transfer folder of "user2" as dav path
		And as "user2" the folder "/wrap/secret" exists

	Scenario: accepting an ownership transfer requested by a user who got disabled since is not allowed
		Given using api version "2"
		And user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And As an "user0"
		And sending "POST" to "/apps/files/api/v1/transferownership" with
			| path | /test |
			| recipient | user1 |
		And the HTTP status code should be "200"
		And As an "admin"
		And assure user "user0" is disabled
		When user "user1" accepts the ownership transfer from "user0"
		Then the HTTP status code should be "403"

	Scenario: an accepted ownership transfer is not carried out if the requesting user got disabled since
		Given using api version "2"
		And user "user0" exists
		And user "user1" exists
		And User "user0" created a folder "/test"
		And As an "user0"
		And sending "POST" to "/apps/files/api/v1/transferownership" with
			| path | /test |
			| recipient | user1 |
		And the HTTP status code should be "200"
		And user "user1" accepts the ownership transfer from "user0"
		And the HTTP status code should be "200"
		And As an "admin"
		And assure user "user0" is disabled
		When the ownership transfer from "user0" to "user1" is carried out
		Then user "user1" did not receive files transferred from "user0"
