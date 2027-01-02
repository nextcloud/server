<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre\RequestTest;

use OC\Files\View;
use OCA\Encryption\Listeners\UserEventsListener;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\Server;
use OCP\User\Events\UserLoggedInEvent;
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

	/** @var callable */
	private $loginListener;

	protected function setUp(): void {
		parent::setUp();

		// Restore the user's keys on DAV login, as the encryption app does in production
		$this->loginListener = [$this->encryptionApp->getContainer()->get(UserEventsListener::class), 'handle'];
		Server::get(IEventDispatcher::class)->addListener(UserLoggedInEvent::class, $this->loginListener);
	}

	protected function tearDown(): void {
		Server::get(IEventDispatcher::class)->removeListener(UserLoggedInEvent::class, $this->loginListener);
		parent::tearDown();
	}

	protected function setupUser($name, $password): View {
		Server::get(IAppConfig::class)->setValueBool('encryption', 'useMasterKey', false);
		return parent::setupUser($name, $password);
	}

	protected function loginUser(string $name, string $password): void {
		$this->loginWithEncryption($name);
		$this->setupForUser($name, $password);
	}

	/**
	 * The primary storage case needs the plain user setup of UploadTest.
	 */
	public static function storageProvider(): array {
		return ['local storage' => [false]];
	}
}
