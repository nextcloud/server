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
    And invoking occ with "config:app:delete encryption encryptHomeStorage"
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

  Scenario: Copying a received file copies only the keys of that file
    Given user "user0" exists
    And user "user1" exists
    And User "user0" uploads file with content "never shared" to "/never-shared.txt"
    And User "user0" uploads file with content "shared" to "/shared.txt"
    And file "/shared.txt" of user "user0" is shared with user "user1" with permissions 1
    When User "user1" copies file "/shared.txt" to "/copy.txt"
    Then the HTTP status code should be "201"
    And the encryption keys of file "/never-shared.txt" of user "user0" should not be in the key storage of user "user1"
    And As an "user1"
    When Downloading file "/copy.txt"
    Then the HTTP status code should be "200"
    And Downloaded content should be "shared"

  Scenario: Versions of a file moved out of a received folder stay readable
    Given user "user0" exists
    And user "user1" exists
    And User "user0" created a folder "/shared"
    And user "user0" uploads file with content "first version" and mtime "1111111111" to "/shared/report.txt"
    And user "user0" uploads file with content "second version" and mtime "2222222222" to "/shared/report.txt"
    And folder "/shared" of user "user0" is shared with user "user1"
    When User "user1" moves file "/shared/report.txt" to "/report.txt"
    Then the HTTP status code should be "201"
    When user "user1" downloads version "1111111111" of file "/report.txt"
    Then the HTTP status code should be "200"
    And Downloaded content should be "first version"

  Scenario: Versions of a copied file stay readable
    Given user "user0" exists
    And user "user0" uploads file with content "first version" and mtime "1111111111" to "/source.txt"
    And user "user0" uploads file with content "second version" and mtime "2222222222" to "/source.txt"
    When User "user0" copies file "/source.txt" to "/copy.txt"
    Then the HTTP status code should be "201"
    When user "user0" downloads version "1111111111" of file "/copy.txt"
    Then the HTTP status code should be "200"
    And Downloaded content should be "first version"

  # The signature of a block does not cover the file it belongs to, so a copy
  # must not share the file key of its source.
  @local_storage
  Scenario: A file on an external storage can not be exchanged with its copy
    Given user "user0" exists
    And As an "user0"
    And User "user0" uploads file with content "the offer" to "/local_storage/offer-a.txt"
    And User "user0" copies file "/local_storage/offer-a.txt" to "/local_storage/offer-b.txt"
    And User "user0" uploads file with content "offer for A" to "/local_storage/offer-a.txt"
    And User "user0" uploads file with content "offer for B" to "/local_storage/offer-b.txt"
    When the stored file "offer-a.txt" in local storage is overwritten with the stored file "offer-b.txt"
    And Downloading file "/local_storage/offer-a.txt"
    Then the HTTP status code should be "500"

  # A file moved to another storage keeps its file key, so the signatures of its
  # blocks must not start over at the version of the first write.
  @local_storage
  Scenario: An earlier state is refused after the file was moved to another storage and back
    Given user "user0" exists
    And As an "user0"
    And User "user0" uploads file with content "draft 1" to "/local_storage/contract.txt"
    And the stored file "contract.txt" in local storage is saved as "first write"
    And User "user0" uploads file with content "draft 2" to "/local_storage/contract.txt"
    And User "user0" uploads file with content "final 3" to "/local_storage/contract.txt"
    And User "user0" moves file "/local_storage/contract.txt" to "/contract.txt"
    And User "user0" moves file "/contract.txt" to "/local_storage/contract.txt"
    And Downloading file "/local_storage/contract.txt"
    And the HTTP status code should be "200"
    And Downloaded content should be "final 3"
    When the stored file "contract.txt" in local storage is overwritten with the saved "first write"
    And Downloading file "/local_storage/contract.txt"
    Then the HTTP status code should be "500"

  @local_storage
  Scenario: An earlier state is refused after the file was deleted and restored
    Given user "user0" exists
    And As an "user0"
    And User "user0" uploads file with content "draft 1" to "/local_storage/contract.txt"
    And the stored file "contract.txt" in local storage is saved as "first write"
    And User "user0" uploads file with content "draft 2" to "/local_storage/contract.txt"
    And User "user0" uploads file with content "final 3" to "/local_storage/contract.txt"
    And User "user0" deletes file "/local_storage/contract.txt"
    And user "user0" in restores "/contract.txt" from trash
    And Downloading file "/local_storage/contract.txt"
    And the HTTP status code should be "200"
    And Downloaded content should be "final 3"
    When the stored file "contract.txt" in local storage is overwritten with the saved "first write"
    And Downloading file "/local_storage/contract.txt"
    Then the HTTP status code should be "500"

  @local_storage
  Scenario: An earlier state is refused after the file was deleted and restored while the home storage is not encrypted
    Given invoking occ with "config:app:set encryption encryptHomeStorage --value 0"
    And the command was successful
    And user "user0" exists
    And As an "user0"
    And User "user0" uploads file with content "draft 1" to "/local_storage/contract.txt"
    And the stored file "contract.txt" in local storage is saved as "first write"
    And User "user0" uploads file with content "draft 2" to "/local_storage/contract.txt"
    And User "user0" uploads file with content "final 3" to "/local_storage/contract.txt"
    And User "user0" deletes file "/local_storage/contract.txt"
    And user "user0" in restores "/contract.txt" from trash
    And Downloading file "/local_storage/contract.txt"
    And the HTTP status code should be "200"
    And Downloaded content should be "final 3"
    When the stored file "contract.txt" in local storage is overwritten with the saved "first write"
    And Downloading file "/local_storage/contract.txt"
    Then the HTTP status code should be "500"

  @local_storage
  Scenario: Versions stay readable after the file was moved through a storage that is not encrypted
    Given the local storage is not encrypted
    And user "user0" exists
    And As an "user0"
    And user "user0" uploads file with content "first version" and mtime "1111111111" to "/report.txt"
    And user "user0" uploads file with content "second version" and mtime "2222222222" to "/report.txt"
    And User "user0" moves file "/report.txt" to "/local_storage/report.txt"
    And User "user0" moves file "/local_storage/report.txt" to "/report.txt"
    When user "user0" downloads version "1111111111" of file "/report.txt"
    Then the HTTP status code should be "200"
    And Downloaded content should be "first version"
