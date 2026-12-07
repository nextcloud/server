<?php

/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Sharing\Tests;

use OCP\ITempManager;
use OCP\Server;
use Test\Traits\EncryptionTrait;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class EncryptedSizePropagationTest extends SizePropagationTest {
	use EncryptionTrait;

	protected function setUp(): void {
		parent::setUp();
		$this->appConfig->setValueBool('encryption', 'useMasterKey', false);
	}

	protected function loginUser(string $name): void {
		$this->loginWithEncryption($name);
		$this->setupForUser($name, '');
	}

	private function registerMountForUser($user): void {
		$tmpFolder = Server::get(ITempManager::class)->getTemporaryFolder();
		$this->registerMount($user, '\OC\Files\Storage\Local', '/' . $user, ['datadir' => $tmpFolder]);
	}

	protected function loginHelper($user, $create = false, $password = false) {
		$this->registerMountForUser($user);
		$this->setupForUser($user, $password);
		parent::loginHelper($user, $create, $password);
	}
}
