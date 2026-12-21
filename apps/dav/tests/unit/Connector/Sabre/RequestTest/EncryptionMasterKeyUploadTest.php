<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre\RequestTest;

use OC\Files\View;
use OCP\IAppConfig;
use OCP\ITempManager;
use OCP\Server;
use Test\Traits\EncryptionTrait;

/**
 * Class EncryptionMasterKeyUploadTest
 *
 *
 * @package OCA\DAV\Tests\Unit\Connector\Sabre\RequestTest
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class EncryptionMasterKeyUploadTest extends UploadTest {
	use EncryptionTrait;

	protected function setupUser($name, $password): View {
		$this->createUser($name, $password);
		$tmpFolder = Server::get(ITempManager::class)->getTemporaryFolder();
		$this->registerMount($name, '\OC\Files\Storage\Local', '/' . $name, ['datadir' => $tmpFolder]);
		// we use the master key
		Server::get(IAppConfig::class)->setValueBool('encryption', 'useMasterKey', true);
		$this->setupForUser($name, $password);
		$this->loginWithEncryption($name);
		return new View('/' . $name . '/files');
	}

	/**
	 * The primary storage case needs the plain user setup of UploadTest.
	 */
	public static function storageProvider(): array {
		return ['local storage' => [false]];
	}
}
