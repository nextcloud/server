# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
Feature: encryption
  Background:
    Given using api version "1"
    And using new dav path
    And invoking occ with "app:enable encryption"
    And the command was successful
    And invoking occ with "encryption:enable-master-key" with input "y"
    And the command was successful
    And invoking occ with "encryption:enable"
    And the command was successful

  Scenario: Upload and download a file spanning several encrypted blocks
    Given user "user0" exists
    And As an "user0"
    When User "user0" adds a file of 20000 bytes to "/big.bin"
    Then the HTTP status code should be "201"
    And File "/big.bin" should have prop "d:getcontentlength" equal to "20000"
    When Downloading file "/big.bin"
    Then the HTTP status code should be "200"

  Scenario: Copy a file spanning several encrypted blocks
    Given user "user0" exists
    And As an "user0"
    And User "user0" adds a file of 20000 bytes to "/big.bin"
    When User "user0" copies file "/big.bin" to "/copy.bin"
    Then the HTTP status code should be "201"
    And File "/copy.bin" should have prop "d:getcontentlength" equal to "20000"
    When Downloading file "/copy.bin"
    Then the HTTP status code should be "200"

  Scenario: Copy a file over an existing file
    Given user "user0" exists
    And As an "user0"
    And User "user0" uploads file with content "the source content" to "/source.txt"
    And User "user0" uploads file with content "the target content" to "/target.txt"
    When User "user0" copies file "/source.txt" to "/target.txt"
    Then the HTTP status code should be "204"
    When Downloading file "/target.txt"
    Then the HTTP status code should be "200"
    And Downloaded content should be "the source content"

  Scenario: Copy a file that was written several times
    Given user "user0" exists
    And As an "user0"
    And User "user0" uploads file with content "the first content" to "/source.txt"
    And User "user0" uploads file with content "the second content" to "/source.txt"
    When User "user0" copies file "/source.txt" to "/copy.txt"
    Then the HTTP status code should be "201"
    When Downloading file "/copy.txt"
    Then the HTTP status code should be "200"
    And Downloaded content should be "the second content"

  # Files written by older versions use the base64 encoding and may have no
  # unencrypted size in the file cache, so it has to be recalculated from the
  # blocks of the file.
  Scenario: Download a base64 encoded file with an unknown unencrypted size
    Given invoking occ with "config:system:set encryption.use_legacy_base64_encoding --value true --type boolean"
    And the command was successful
    And user "user0" exists
    And As an "user0"
    And User "user0" adds a file of 20000 bytes to "/legacy.bin"
    And invoking occ with "config:system:delete encryption.use_legacy_base64_encoding"
    And the command was successful
    And invoking occ with "app:enable testing"
    And the command was successful
    And invoking occ with "testing:set-unencrypted-size user0 /legacy.bin 0"
    And the command was successful
    When Downloading file "/legacy.bin"
    Then the HTTP status code should be "200"
    And File "/legacy.bin" should have prop "d:getcontentlength" equal to "20000"

  # With "part_file_in_storage" disabled the part file is written to the user
  # home while the target lives on another storage, so the upload has to read the
  # part file back to move it over. A part file never has a file cache entry, so
  # both the encrypted version and the unencrypted size of the written blocks
  # have to be known without one.
  @local_storage
  Scenario: Upload to an external storage while the part file is kept in the user home
    Given invoking occ with "config:system:set part_file_in_storage --value false --type boolean"
    And the command was successful
    And user "user0" exists
    And As an "user0"
    When User "user0" uploads file "data/textfile.txt" to "/local_storage/textfile.txt"
    Then the HTTP status code should be "201"
    When Downloading file "/local_storage/textfile.txt"
    Then the HTTP status code should be "200"
    And Downloaded content should start with "This is a testfile."
    When User "user0" adds a file of 20000 bytes to "/local_storage/big.bin"
    Then the HTTP status code should be "201"
    And File "/local_storage/big.bin" should have prop "d:getcontentlength" equal to "20000"
    When Downloading file "/local_storage/big.bin"
    Then the HTTP status code should be "200"

  # All contents of a file share its file key, so the blocks of an earlier
  # content must not verify again after a version was restored.
  @local_storage
  Scenario: Earlier stored content of a file is refused after restoring a version
    Given user "user0" exists
    And As an "user0"
    And user "user0" uploads file with content "content of revision 1" and mtime "1111111111" to "/local_storage/contract.txt"
    And user "user0" uploads file with content "content of revision 2" and mtime "1111111112" to "/local_storage/contract.txt"
    And the stored content of "contract.txt" in local storage is copied
    And user "user0" uploads file with content "content of revision 3" and mtime "1111111113" to "/local_storage/contract.txt"
    And user "user0" restores version "1111111111" of file "/local_storage/contract.txt"
    And the HTTP status code should be "201"
    And Downloading file "/local_storage/contract.txt" as "user0"
    And Downloaded content should be "content of revision 1"
    And user "user0" uploads file with content "content of revision 4" and mtime "1111111114" to "/local_storage/contract.txt"
    When the stored content of "contract.txt" in local storage is replaced with the copy
    And Downloading file "/local_storage/contract.txt" as "user0"
    Then the HTTP status code should be "500"

  Scenario: Restore a version of a file whose name leaves no room for a part file
    Given user "user0" exists
    And As an "user0"
    And user "user0" uploads file with content "content of revision 1" and mtime "1111111111" to "/nnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnn.txt"
    And user "user0" uploads file with content "content of revision 2" and mtime "1111111112" to "/nnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnn.txt"
    When user "user0" restores version "1111111111" of file "/nnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnn.txt"
    Then the HTTP status code should be "201"
    And Downloading file "/nnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnn.txt" as "user0"
    And Downloaded content should be "content of revision 1"

  Scenario: Restore a version as a share recipient without create permission
    Given user "user0" exists
    And user "user1" exists
    And user "user0" created a folder "/folder"
    And user "user0" uploads file with content "content of revision 1" and mtime "1111111111" to "/folder/shared.txt"
    And user "user0" uploads file with content "content of revision 2" and mtime "1111111112" to "/folder/shared.txt"
    And as "user0" creating a share with
      | path        | folder |
      | shareType   | 0      |
      | shareWith   | user1  |
      | permissions | 3      |
    When user "user1" restores version "1111111111" of file "/folder/shared.txt"
    Then the HTTP status code should be "201"
    And Downloading file "/folder/shared.txt" as "user0"
    And Downloaded content should be "content of revision 1"
