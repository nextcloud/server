<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CardDAV;

use OCA\DAV\AppInfo\PluginManager;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\UserAddressBooks;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\CardDAV\IAddressBook;
use Test\TestCase;

/**
 * @group DB
 */
class UserAddressBooksTest extends TestCase {
	private CardDavBackend&MockObject $backend;
	private PluginManager&MockObject $pluginManager;
	private IConfig&MockObject $config;

	protected function setUp(): void {
		parent::setUp();

		$this->backend = $this->createMock(CardDavBackend::class);
		$this->pluginManager = $this->createMock(PluginManager::class);
		$this->pluginManager->method('getAddressBookPlugins')->willReturn([]);
	}

	protected function tearDown(): void {
		$this->restoreService(IUserSession::class);

		parent::tearDown();
	}

	private function setUpEnvironment(bool $exposed, bool $loggedIn): void {
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getAppValue')
			->willReturnCallback(static fn (string $app, string $key, string $default = ''): string => $app === 'dav'
				&& $key === 'system_addressbook_exposed'
				? ($exposed ? 'yes' : 'no')
				: $default);

		$user = null;
		if ($loggedIn) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('alice');
		}
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$this->overwriteService(IUserSession::class, $userSession);
	}

	private function createHome(string $principalUri): UserAddressBooks {
		$home = new UserAddressBooks($this->backend, $principalUri, $this->pluginManager, null, null);
		self::invokePrivate($home, 'config', [$this->config]);
		return $home;
	}

	private static function addressBook(int $id, string $uri): array {
		return [
			'id' => $id,
			'uri' => $uri,
			'principaluri' => 'principals/system/system',
			'{DAV:}displayname' => $uri,
		];
	}

	public static function dataSystemPrincipalHome(): array {
		return [
			'exposed, user' => [true, true, ['system', 'other-server']],
			'exposed, trusted server' => [true, false, ['system', 'other-server']],
			'not exposed, user' => [false, true, ['other-server']],
			'not exposed, trusted server' => [false, false, ['system', 'other-server']],
		];
	}

	/**
	 * @dataProvider dataSystemPrincipalHome
	 */
	public function testSystemAddressBookInSystemPrincipalHome(bool $exposed, bool $loggedIn, array $expected): void {
		$this->setUpEnvironment($exposed, $loggedIn);
		$this->backend->method('getAddressBooksForUser')
			->with('principals/system/system')
			->willReturn([
				self::addressBook(1, 'system'),
				self::addressBook(2, 'other-server'),
			]);

		$home = $this->createHome('principals/system/system');

		$this->assertSame(
			$expected,
			array_map(static fn (IAddressBook $addressBook): string => $addressBook->getName(), $home->getChildren()),
		);
	}

	public function testSystemAddressBookInSystemPrincipalHomeIsNotFoundForUsers(): void {
		$this->setUpEnvironment(false, true);
		$this->backend->method('getAddressBooksForUser')
			->willReturn([self::addressBook(1, 'system')]);

		$home = $this->createHome('principals/system/system');

		$this->assertFalse($home->childExists('system'));
	}

	public function testOtherHomesAreNotFiltered(): void {
		$this->setUpEnvironment(false, true);
		$this->backend->method('getAddressBooksForUser')
			->with('principals/users/alice')
			->willReturn([[
				'id' => 3,
				'uri' => 'system',
				'principaluri' => 'principals/users/alice',
				'{DAV:}displayname' => 'My book called system',
			]]);

		$home = $this->createHome('principals/users/alice');

		$this->assertTrue($home->childExists('system'));
	}
}
