<?php

/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Traits;

use OC\Encryption\EncryptionWrapper;
use OC\Files\SetupManager;
use OC\Memcache\ArrayCache;
use OCA\Encryption\AppInfo\Application;
use OCA\Encryption\Crypto\Crypt;
use OCA\Encryption\Crypto\Encryption;
use OCA\Encryption\KeyManager;
use OCA\Encryption\Listeners\UserEventsListener;
use OCA\Encryption\Session;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use OCP\User\Events\UserLoggedInEvent;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Enables encryption
 */
trait EncryptionTrait {
	// from MountProviderTrait
	abstract protected function registerStorageWrapper($name, $wrapper);

	// from phpunit
	abstract protected static function markTestSkipped(string $message = ''): void;
	abstract protected static function assertTrue($condition, string $message = ''): void;
	abstract protected static function assertNotNull($actual, string $message = ''): void;

	private $encryptionWasEnabled;

	private $originalEncryptionModule;

	private IUserManager $userManagerEncTrait;
	private SetupManager $setupManagerEncTrait;

	/**
	 * @var IConfig
	 */
	private $config;

	private IAppConfig $appConfig;

	/**
	 * @var Application
	 */
	private $encryptionApp;

	/**
	 * Logs the user in and sets up their encryption keys the way the encryption app does on login
	 */
	protected function loginWithEncryption(string $user, string $password): void {
		$container = $this->encryptionApp->getContainer();
		// The cleanup after each test class deletes the system keys, but the encryption app only creates
		// missing ones once, when it boots.
		$keyManager = $container->get(KeyManager::class);
		$keyManager->validateShareKey();
		$keyManager->validateMasterKey();

		\OC_User::setUserId('');
		// needed for fully logout
		Server::get(IUserSession::class)->setUser(null);

		$this->setupManagerEncTrait->tearDown();

		\OC_User::setUserId($user);
		$this->postLogin();
		$userObject = $this->userManagerEncTrait->get($user);
		self::assertNotNull($userObject);
		$this->setupManagerEncTrait->setupForUser($userObject);
		Server::get(IRootFolder::class)->getUserFolder($user);

		$container->get(UserEventsListener::class)
			->handle(new UserLoggedInEvent($userObject, $user, $password, false));
		self::assertTrue($container->get(Session::class)->isPrivateKeySet(), 'No private key after the login');
	}

	protected function postLogin() {
		$encryptionWrapper = new EncryptionWrapper(
			new ArrayCache(),
			Server::get(\OCP\Encryption\IManager::class),
			Server::get(LoggerInterface::class)
		);

		$this->registerStorageWrapper('oc_encryption', [$encryptionWrapper, 'wrapStorage']);
	}

	protected function setUpEncryptionTrait() {
		$this->config = Server::get(IConfig::class);
		$this->appConfig = Server::get(IAppConfig::class);
		$this->encryptionWasEnabled = $this->appConfig->getValueBool('core', 'encryption_enabled');
		$this->originalEncryptionModule = $this->config->getAppValue('core', 'default_encryption_module');

		$this->appConfig->setValueBool('core', 'encryption_enabled', true);
		$this->assertTrue(Server::get(\OCP\Encryption\IManager::class)->isEnabled());

		$isReady = Server::get(\OCP\Encryption\IManager::class)->isReady();
		if (!$isReady) {
			$this->markTestSkipped('Encryption not ready');
		}

		$this->userManagerEncTrait = Server::get(IUserManager::class);
		$this->setupManagerEncTrait = Server::get(SetupManager::class);

		Server::get(IAppManager::class)->loadApp('encryption');
		$this->config->setAppValue('core', 'default_encryption_module', Encryption::ID);

		$this->encryptionApp = new Application([], $isReady);

		// Deriving the passwords of the private keys is deliberately slow and the
		// tests derive the same ones over and over, so remember them
		$this->encryptionApp->getContainer()->registerService(Crypt::class, fn (ContainerInterface $c) => new class($c->get(LoggerInterface::class), $c->get(IUserSession::class), $c->get(IConfig::class), $c->get(IL10N::class)) extends Crypt {
			private static array $passwordHashes = [];

			#[\Override]
			protected function generatePasswordHash(string $password, string $cipher, string $uid = '', int $iterations = 600000): string {
				return self::$passwordHashes[serialize([$cipher, $uid, $iterations, $password])] ??= parent::generatePasswordHash($password, $cipher, $uid, $iterations);
			}
		});
	}

	protected function tearDownEncryptionTrait() {
		if ($this->config) {
			$this->appConfig->setValueBool('core', 'encryption_enabled', $this->encryptionWasEnabled);
			$this->config->setAppValue('core', 'default_encryption_module', $this->originalEncryptionModule);
			$this->config->deleteAppValue('encryption', 'useMasterKey');
		}
	}
}
