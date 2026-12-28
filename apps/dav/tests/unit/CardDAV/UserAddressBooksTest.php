<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CardDAV;

use OCA\DAV\AppInfo\Application;
use OCA\DAV\AppInfo\PluginManager;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\UserAddressBooks;
use OCA\DAV\ConfigLexicon;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\CardDAV\IAddressBook;
use Test\TestCase;

#[Group('DB')]
class UserAddressBooksTest extends TestCase {
	private CardDavBackend&MockObject $backend;
	private PluginManager&MockObject $pluginManager;

	protected function setUp(): void {
		parent::setUp();

		$this->backend = $this->createMock(CardDavBackend::class);
		$this->pluginManager = $this->createMock(PluginManager::class);
		$this->pluginManager->method('getAddressBookPlugins')->willReturn([]);
	}

	protected function tearDown(): void {
		$this->restoreService(IAppConfig::class);
		$this->restoreService(IUserSession::class);

		parent::tearDown();
	}

	private function setUpEnvironment(bool $exposed, bool $loggedIn): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')
			->willReturnCallback(static fn (string $app, string $key): bool => $app === Application::APP_ID
				&& $key === ConfigLexicon::SYSTEM_ADDRESSBOOK_EXPOSED
				&& $exposed);
		$this->overwriteService(IAppConfig::class, $appConfig);

		$user = null;
		if ($loggedIn) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('alice');
		}
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		$this->overwriteService(IUserSession::class, $userSession);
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

	#[DataProvider('dataSystemPrincipalHome')]
	public function testSystemAddressBookInSystemPrincipalHome(bool $exposed, bool $loggedIn, array $expected): void {
		$this->setUpEnvironment($exposed, $loggedIn);
		$this->backend->method('getAddressBooksForUser')
			->with('principals/system/system')
			->willReturn([
				self::addressBook(1, 'system'),
				self::addressBook(2, 'other-server'),
			]);

		$home = new UserAddressBooks($this->backend, 'principals/system/system', $this->pluginManager, null, null);

		$this->assertSame(
			$expected,
			array_map(static fn (IAddressBook $addressBook): string => $addressBook->getName(), $home->getChildren()),
		);
	}

	public function testSystemAddressBookInSystemPrincipalHomeIsNotFoundForUsers(): void {
		$this->setUpEnvironment(false, true);
		$this->backend->method('getAddressBooksForUser')
			->willReturn([self::addressBook(1, 'system')]);

		$home = new UserAddressBooks($this->backend, 'principals/system/system', $this->pluginManager, null, null);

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

		$home = new UserAddressBooks($this->backend, 'principals/users/alice', $this->pluginManager, null, null);

		$this->assertTrue($home->childExists('system'));
	}
}
