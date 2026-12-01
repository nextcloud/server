<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre\RequestTest;

use OC\Files\View;
use OCP\IAppConfig;
use OCP\Server;
use Test\Traits\EncryptionTrait;

/**
 * Class EncryptionUploadTest
 *
 *
 * @package OCA\DAV\Tests\Unit\Connector\Sabre\RequestTest
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class EncryptionUploadTest extends UploadTest {
	use EncryptionTrait;

	protected function setupUser($name, $password): View {
		Server::get(IAppConfig::class)->setValueBool('encryption', 'useMasterKey', false);
		return parent::setupUser($name, $password);
	}

	protected function loginUser(string $name, string $password): void {
		$this->loginWithEncryption($name);
		$this->setupForUser($name, $password);
	}
}
