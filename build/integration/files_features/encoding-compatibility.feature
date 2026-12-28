# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
Feature: encoding-compatibility
  Files created outside of Nextcloud may use NFD normalized names (e.g. by macOS).
  With the "NFD compatibility" mount option such files must stay accessible
  and must not be duplicated in NFC form.

  Background:
    Given using new dav path
    And user "user0" exists
    And user "user0" has a local external storage "/nfd" with encoding compatibility
    And the local external storage contains the file "Ördner/Lügen.txt" with content "luegen" in NFD form
    And the local external storage contains the file "Hölle.txt" with content "hoelle" in NFD form
    And invoking occ with "files:scan --path /user0/files/nfd"
    And As an "user0"

  Scenario: NFD named files are listed and can be downloaded
    Then as "user0" the file "/nfd/Ördner/Lügen.txt" exists
    And as "user0" the file "/nfd/Hölle.txt" exists
    And Downloaded content when downloading file "/nfd/Hölle.txt" with range "bytes=0-5" should be "hoelle"

  Scenario: Copy an NFD named file out of the storage
    When User "user0" copies file "/nfd/Hölle.txt" to "/copied.txt"
    Then the HTTP status code should be "201"
    And Downloaded content when downloading file "/copied.txt" with range "bytes=0-5" should be "hoelle"

  Scenario: Move an NFD named file out of the storage
    When User "user0" moves file "/nfd/Ördner/Lügen.txt" to "/moved.txt"
    Then the HTTP status code should be "201"
    And as "user0" the file "/nfd/Ördner/Lügen.txt" does not exist
    And Downloaded content when downloading file "/moved.txt" with range "bytes=0-5" should be "luegen"

  Scenario: Delete an NFD named file moves it to the trash bin
    When User "user0" deletes file "/nfd/Hölle.txt"
    Then the HTTP status code should be "204"
    And as "user0" the file "/nfd/Hölle.txt" does not exist
    And as "user0" the file "/Hölle.txt" exists in trash

  Scenario: Create a folder inside an NFD named folder
    When User "user0" created a folder "/nfd/Ördner/sub"
    Then the HTTP status code should be "201"
    And invoking occ with "files:scan --path /user0/files/nfd"
    And as "user0" the folder "/nfd/Ördner/sub" exists
    And as "user0" the file "/nfd/Ördner/Lügen.txt" exists
    And the local external storage should contain 1 entry named "Ördner"

  Scenario: Upload a new file into an NFD named folder
    When User "user0" uploads file with content "new" to "/nfd/Ördner/new.txt"
    Then the HTTP status code should be "201"
    And as "user0" the file "/nfd/Ördner/Lügen.txt" exists
    And the local external storage should contain 1 entry named "Ördner"

  Scenario: Overwrite an NFD named file
    When User "user0" uploads file with content "changed" to "/nfd/Hölle.txt"
    Then the HTTP status code should be "204"
    And Downloaded content when downloading file "/nfd/Hölle.txt" with range "bytes=0-6" should be "changed"
    And the local external storage should contain 1 entry named "Hölle.txt"
