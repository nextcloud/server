<?php
/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */
namespace OCA\Files_Sharing\Tests;

use Test\Traits\EncryptionTrait;

/**
 * @group DB
 */
class EncryptedSizePropagationTest extends SizePropagationTest {
	use EncryptionTrait;

	protected function setUp(): void {
		parent::setUp();
		$this->config->setAppValue('encryption', 'useMasterKey', '0');
	}

	protected function loginUser(string $name): void {
		$this->loginWithEncryption($name);
		$this->setupForUser($name, '');
	}
}
