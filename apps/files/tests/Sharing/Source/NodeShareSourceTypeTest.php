<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use NCU\Sharing\Icon\ShareIconURL;
use NCU\Sharing\ISharingManager;
use NCU\Sharing\ISharingRegistry;
use NCU\Sharing\ShareAccessContext;
use NCU\Sharing\Source\ShareSource;
use OC\Sharing\SharingManager;
use OCA\Files\Sharing\Source\NodeShareSourceType;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\Node;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;
use Test\Traits\UserTrait;

#[Group(name: 'DB')]
final class NodeShareSourceTypeTest extends TestCase {
	use UserTrait;

	private IDBConnection $dbConnection;

	private ISharingManager $manager;

	private IUser $user1;

	private IUser $user2;

	private Node $node;

	private NodeShareSourceType $sourceType;

	#[\Override]
	public function setUp(): void {
		parent::setUp();

		$this->dbConnection = Server::get(IDBConnection::class);

		$this->manager = Server::get(ISharingManager::class);

		$this->user1 = $this->createUser('user1', 'password');
		$this->user2 = $this->createUser('user2', 'password');

		$userFolder = Server::get(IRootFolder::class)->getUserFolder($this->user1->getUID());
		$this->node = $userFolder->newFile('foo.txt', 'bar');

		$this->sourceType = new NodeShareSourceType(
			Server::get(IEventDispatcher::class),
			$this->dbConnection,
			Server::get(IRootFolder::class),
			Server::get(IURLGenerator::class),
			$this->manager,
			Server::get(IFileAccess::class),
		);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->user1->delete();

		Server::get(ISetupManager::class)->tearDown();

		parent::tearDown();
	}

	public function testValidateSource(): void {
		$this->assertTrue($this->sourceType->validateSource($this->user1, (string)$this->node->getId()));
		$this->assertFalse($this->sourceType->validateSource($this->user2, (string)$this->node->getId()));
		$this->assertFalse($this->sourceType->validateSource($this->user1, '-1'));
		$this->assertFalse($this->sourceType->validateSource($this->user1, '000123'));
		$this->assertFalse($this->sourceType->validateSource($this->user1, '123abcdef'));
		$this->assertFalse($this->sourceType->validateSource($this->user1, '000123abcdef'));
	}

	public function testGetSourceDisplayName(): void {
		$this->assertEquals('foo.txt', $this->sourceType->getSourceMetadata((string)$this->node->getId())?->getDisplayName());
	}

	public function testGetSourceIcon(): void {
		$source = (string)$this->node->getId();

		$icon = $this->sourceType->getSourceMetadata($source)?->getIcon();
		if (!$icon instanceof ShareIconURL) {
			$this->fail('Unexpected share icon for ' . $source);
		}

		foreach ([$icon->light, $icon->dark] as $url) {
			$this->assertStringStartsWith('http://localhost/index.php/core/preview?', $url);
			// The order of query parameters in the IURLGenerator is not deterministic, so we have to resort to manually checking the query parameters while ignoring the order.
			$query = parse_url($url, PHP_URL_QUERY);
			$this->assertIsString($query);
			$this->assertEqualsCanonicalizing(['fileId=' . $source, 'x=64', 'y=64'], explode('&', $query));
		}
	}

	public function testDelete(): void {
		$registry = Server::get(ISharingRegistry::class);
		$registry->clear();
		$registry->registerSourceType($this->sourceType);

		$accessContext = new ShareAccessContext(currentUser: $this->user1);

		$this->dbConnection->beginTransaction();
		$share = $this->manager->createShare($accessContext);
		$this->manager->addShareSource($accessContext, $share, new ShareSource($this->sourceType::class, (string)$this->node->getId()));
		$this->dbConnection->commit();

		$before = $this->manager->getTime();
		$this->node->delete();
		$after = $this->manager->getTime();

		$this->dbConnection->beginTransaction();
		$share = $this->manager->getShare($accessContext, $share->id);
		$this->assertGreaterThanOrEqual(SharingManager::timeToMs($before), SharingManager::timeToMs($share->lastUpdated));
		$this->assertLessThanOrEqual(SharingManager::timeToMs($after), SharingManager::timeToMs($share->lastUpdated));
		$this->assertEquals([], $share->sources);

		$this->manager->deleteShare($accessContext, $share);
		$this->dbConnection->commit();
		$registry->clear();
	}

	public function testHandleBeginTransactionFails(): void {
		$exception = new \RuntimeException('The transaction could not be started');
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('beginTransaction')
			->willThrowException($exception);
		$connection->expects($this->never())
			->method('rollBack');

		$sourceType = new NodeShareSourceType(
			Server::get(IEventDispatcher::class),
			$connection,
			Server::get(IRootFolder::class),
			Server::get(IURLGenerator::class),
			$this->manager,
			Server::get(IFileAccess::class),
		);

		$this->expectExceptionObject($exception);
		$sourceType->handle(new NodeDeletedEvent($this->node));
	}
}
