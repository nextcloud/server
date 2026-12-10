<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContactsInteraction\Tests\Service;

use OCA\ContactsInteraction\Service\ExistingContactFinder;
use OCP\Contacts\IManager;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ExistingContactFinderTest extends TestCase {
	private IManager&MockObject $contactsManager;
	private IUserSession&MockObject $userSession;
	private IAppConfig&MockObject $appConfig;
	private ExistingContactFinder $finder;
	private IUser&MockObject $actor;

	protected function setUp(): void {
		parent::setUp();

		$this->contactsManager = $this->createMock(IManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->finder = new ExistingContactFinder($this->contactsManager, $this->userSession, $this->appConfig);

		$this->actor = $this->createUser('actor');
	}

	private function createUser(string $uid): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}

	private function mockSystemAddressBookExposed(bool $exposed): void {
		$this->appConfig->method('getValueBool')
			->with('dav', 'system_addressbook_exposed', true)
			->willReturn($exposed);
	}

	public function testSearchesEachGivenPropertyExactly(): void {
		$this->userSession->method('getUser')->willReturn($this->actor);
		$this->mockSystemAddressBookExposed(true);
		$this->contactsManager->expects(self::exactly(2))
			->method('search')
			->willReturnCallback(function (string $pattern, array $properties, array $options): array {
				$this->assertSame(['strict_search' => true, 'fullmatch' => false], $options);
				$this->assertContains([$pattern, $properties], [
					['bob@example.com', ['EMAIL']],
					['bob@cloud.example.com', ['CLOUD']],
				]);
				return [];
			});

		$this->assertFalse($this->finder->exists($this->actor, null, 'bob@example.com', 'bob@cloud.example.com'));
	}

	public function testFindsContact(): void {
		$this->userSession->method('getUser')->willReturn($this->actor);
		$this->mockSystemAddressBookExposed(false);
		$this->contactsManager->method('search')
			->with('bob@example.com', ['EMAIL'])
			->willReturn([['URI' => 'bob.vcf', 'EMAIL' => ['bob@example.com']]]);

		$this->assertTrue($this->finder->exists($this->actor, null, 'bob@example.com', null));
	}

	public function testFindsSystemAddressBookContactWhenExposed(): void {
		$this->userSession->method('getUser')->willReturn($this->actor);
		$this->mockSystemAddressBookExposed(true);
		$this->contactsManager->method('search')
			->with('bob', ['UID'])
			->willReturn([['URI' => 'Database:bob.vcf', 'UID' => 'bob', 'isLocalSystemBook' => true]]);

		$this->assertTrue($this->finder->exists($this->actor, 'bob', null, null));
	}

	public function testIgnoresSystemAddressBookContactWhenNotExposed(): void {
		$this->userSession->method('getUser')->willReturn($this->actor);
		$this->mockSystemAddressBookExposed(false);
		$this->contactsManager->method('search')
			->willReturn([['URI' => 'Database:bob.vcf', 'UID' => 'bob', 'isLocalSystemBook' => true]]);

		$this->assertFalse($this->finder->exists($this->actor, 'bob', null, null));
	}

	public function testFindsNothingWhenActorIsNotSessionUser(): void {
		$this->userSession->method('getUser')->willReturn($this->createUser('admin'));
		$this->contactsManager->expects(self::never())->method('search');

		$this->assertFalse($this->finder->exists($this->actor, null, 'bob@example.com', null));
	}
}
