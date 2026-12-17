<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContactsInteraction\Tests\Listeners;

use OCA\ContactsInteraction\Db\RecentContact;
use OCA\ContactsInteraction\Db\RecentContactMapper;
use OCA\ContactsInteraction\Listeners\ContactInteractionListener;
use OCA\ContactsInteraction\Service\ExistingContactFinder;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Contacts\Events\ContactInteractedWithEvent;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ContactInteractionListenerTest extends TestCase {
	private RecentContactMapper&MockObject $mapper;
	private IUserManager&MockObject $userManager;
	private ContactInteractionListener $listener;
	private IUser&MockObject $actor;

	protected function setUp(): void {
		parent::setUp();

		$this->mapper = $this->createMock(RecentContactMapper::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1000);
		$this->listener = new ContactInteractionListener(
			$this->mapper,
			$this->createMock(ExistingContactFinder::class),
			$this->userManager,
			$this->createMock(IDBConnection::class),
			$timeFactory,
			$this->createMock(IL10N::class),
			$this->createMock(LoggerInterface::class),
		);

		$this->actor = $this->createUser('actor', 'actor@example.com');
	}

	private function createUser(string $uid, ?string $email): IUser&MockObject {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getEMailAddress')->willReturn($email);
		return $user;
	}

	private function expectUpdateOfExistingMatch(?string $uid, ?string $email, ?string $cloudId): void {
		$existing = new RecentContact();
		$this->mapper->expects(self::once())
			->method('findMatch')
			->with($this->actor, $uid, $email, $cloudId)
			->willReturn([$existing]);
		$this->mapper->expects(self::once())->method('update')->with($existing);
		$this->mapper->expects(self::never())->method('insert');
	}

	public function testEmailMatchesRecentContactOfUserWithThatEmail(): void {
		$this->userManager->method('getByEmail')
			->with('user2@example.com')
			->willReturn([$this->createUser('user2', 'user2@example.com')]);
		$this->expectUpdateOfExistingMatch('user2', 'user2@example.com', null);

		$this->listener->handle((new ContactInteractedWithEvent($this->actor))->setEmail('user2@example.com'));
	}

	public function testEmailOfSeveralUsersOnlyMatchesByEmail(): void {
		$this->userManager->method('getByEmail')
			->willReturn([
				$this->createUser('user2', 'shared@example.com'),
				$this->createUser('user3', 'shared@example.com'),
			]);
		$this->expectUpdateOfExistingMatch(null, 'shared@example.com', null);

		$this->listener->handle((new ContactInteractedWithEvent($this->actor))->setEmail('shared@example.com'));
	}

	public function testUidMatchesRecentContactWithEmailOfThatUser(): void {
		$this->userManager->method('get')
			->with('user2')
			->willReturn($this->createUser('user2', 'user2@example.com'));
		$this->expectUpdateOfExistingMatch('user2', 'user2@example.com', 'user2@cloud.example.com');

		$this->listener->handle((new ContactInteractedWithEvent($this->actor))
			->setUid('user2')
			->setFederatedCloudId('user2@cloud.example.com'));
	}

	public function testNewRecentContactOnlyStoresEventIdentifiers(): void {
		$this->userManager->method('get')
			->with('user2')
			->willReturn($this->createUser('user2', 'user2@example.com'));
		$this->mapper->method('findMatch')->willReturn([]);
		$this->mapper->expects(self::once())
			->method('insert')
			->with(self::callback(fn (RecentContact $contact): bool => $contact->getUid() === 'user2'
				&& $contact->getEmail() === null
				&& !str_contains($contact->getCard(), 'user2@example.com')));

		$this->listener->handle((new ContactInteractedWithEvent($this->actor))->setUid('user2'));
	}
}
