<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Listener;

use OC\Files\Node\HookConnector;
use OCA\Files\Listener\CreatorMetadataListener;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;
use Test\Traits\UserTrait;

#[Group('DB')]
final class CreatorMetadataListenerTest extends TestCase {
	use UserTrait;

	private const string ALICE = 'creator-test-alice';
	private const string BOB = 'creator-test-bob';

	private IUser $alice;
	private IUser $bob;
	private IUserSession $userSession;
	private Folder $aliceFolder;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->createUser(self::ALICE, 'password');
		$this->createUser(self::BOB, 'password');
		$userManager = Server::get(IUserManager::class);
		$this->alice = $userManager->get(self::ALICE);
		$this->bob = $userManager->get(self::BOB);

		self::loginAsUser(self::ALICE);
		// The test bootstrap clears the hooks that dispatch the node events
		Server::get(HookConnector::class)->viewToNode();

		$this->userSession = Server::get(IUserSession::class);
		$this->aliceFolder = Server::get(IRootFolder::class)->getUserFolder(self::ALICE);
	}

	#[\Override]
	protected function tearDown(): void {
		\OC_Hook::clear();
		self::logout();

		parent::tearDown();
	}

	public function testCreatorIsKeptWhenAnotherUserEditsTheFile(): void {
		$file = $this->aliceFolder->newFile('created-by-alice.txt', 'original');

		$this->userSession->setUser($this->bob);
		$file->putContent('edited');

		$this->assertSame(self::ALICE, $file->getMetadata()[CreatorMetadataListener::METADATA_CREATOR_KEY]);
	}

	public function testCreatorIsTheActingUserAndNotTheOwner(): void {
		$this->userSession->setUser($this->bob);
		$file = $this->aliceFolder->newFile('created-by-bob.txt', 'content');

		$this->assertSame(self::ALICE, $file->getOwner()?->getUID());
		$this->assertSame(self::BOB, $file->getMetadata()[CreatorMetadataListener::METADATA_CREATOR_KEY]);
	}

	public function testEditingAFileWithoutCreatorDoesNotSetOne(): void {
		$this->userSession->setUser(null);
		$file = $this->aliceFolder->newFile('created-anonymously.txt', 'original');

		$this->userSession->setUser($this->alice);
		$file->putContent('edited');

		$this->assertArrayNotHasKey(CreatorMetadataListener::METADATA_CREATOR_KEY, $file->getMetadata());
	}
}
