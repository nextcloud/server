<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre;

use OCA\DAV\Connector\Sabre\CommentPropertiesPlugin as CommentPropertiesPluginImplementation;
use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Connector\Sabre\File;
use OCP\Comments\ICommentsManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;

class CommentsPropertiesPluginTest extends \Test\TestCase {
	protected CommentPropertiesPluginImplementation $plugin;
	protected ICommentsManager&MockObject $commentsManager;
	protected IUserSession&MockObject $userSession;
	protected Server&MockObject $server;

	protected function setUp(): void {
		parent::setUp();

		$this->commentsManager = $this->createMock(ICommentsManager::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->server = $this->createMock(Server::class);

		$this->plugin = new CommentPropertiesPluginImplementation($this->commentsManager, $this->userSession);
		$this->plugin->initialize($this->server);
	}

	public static function nodeProvider(): array {
		return [
			[File::class, true],
			[Directory::class, true],
			[\Sabre\DAV\INode::class, false]
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'nodeProvider')]
	public function testHandleGetProperties(string $class, bool $expectedSuccessful): void {
		$propFind = $this->createMock(PropFind::class);

		if ($expectedSuccessful) {
			$propFind->expects($this->exactly(3))
				->method('handle');
		} else {
			$propFind->expects($this->never())
				->method('handle');
		}

		$node = $this->createMock($class);
		$this->plugin->handleGetProperties($propFind, $node);
	}

	public static function baseUriProvider(): array {
		return [
			['owncloud/remote.php/webdav/', 4567, 'owncloud/remote.php/dav/comments/files/4567'],
			['owncloud/remote.php/files/', 4567, 'owncloud/remote.php/dav/comments/files/4567'],
			['owncloud/wicked.php/files/', 4567, null]
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'baseUriProvider')]
	public function testGetCommentsLink(string $baseUri, int $fid, ?string $expectedHref): void {
		$node = $this->createMock(File::class);
		$node->expects($this->any())
			->method('getId')
			->willReturn($fid);

		$this->server->expects($this->once())
			->method('getBaseUri')
			->willReturn($baseUri);

		$href = $this->plugin->getCommentsLink($node);
		$this->assertSame($expectedHref, $href);
	}

	public static function userProvider(): array {
		return [
			[IUser::class],
			[null]
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'userProvider')]
	public function testGetUnreadCount(?string $user): void {
		$node = $this->createMock(File::class);
		$node->expects($this->any())
			->method('getId')
			->willReturn(4567);

		if ($user !== null) {
			$user = $this->createMock($user);
		}
		$this->userSession->expects($this->once())
			->method('getUser')
			->willReturn($user);

		$this->commentsManager->expects($this->any())
			->method('getNumberOfUnreadCommentsForObjects')
			->willReturn(['4567' => 42]);

		$unread = $this->plugin->getUnreadCount($node);
		if (is_null($user)) {
			$this->assertNull($unread);
		} else {
			$this->assertSame($unread, 42);
		}
	}

	public function testPreloadPropertiesBatchesCommentCounts(): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->method('getUser')->willReturn($user);

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(111);
		$folder = $this->createMock(Directory::class);
		$folder->method('getId')->willReturn(222);

		$this->commentsManager->expects($this->once())
			->method('getNumberOfCommentsForObjects')
			->with('files', ['111', '222'])
			->willReturn([111 => 3, 222 => 0]);
		$this->commentsManager->expects($this->once())
			->method('getNumberOfUnreadCommentsForObjects')
			->with('files', ['111', '222'], $user)
			->willReturn([111 => 2, 222 => 0]);
		$this->commentsManager->expects($this->never())
			->method('getNumberOfCommentsForObject');

		$server = new Server($this->createMock(\Sabre\DAV\Tree::class));
		$this->plugin->initialize($server);
		$properties = [
			CommentPropertiesPluginImplementation::PROPERTY_NAME_COUNT,
			CommentPropertiesPluginImplementation::PROPERTY_NAME_UNREAD,
		];
		$server->emit('preloadProperties', [[$file, $folder], $properties]);

		foreach ([[$file, 3, 2], [$folder, 0, 0]] as [$node, $count, $unread]) {
			$propFind = new PropFind('/file', $properties, 0);
			$this->plugin->handleGetProperties($propFind, $node);

			$this->assertSame($count, $propFind->get(CommentPropertiesPluginImplementation::PROPERTY_NAME_COUNT));
			$this->assertSame($unread, $propFind->get(CommentPropertiesPluginImplementation::PROPERTY_NAME_UNREAD));
		}
	}

	public static function requestedCommentPropertyProvider(): array {
		return [
			'count only' => [CommentPropertiesPluginImplementation::PROPERTY_NAME_COUNT, true, false],
			'unread only' => [CommentPropertiesPluginImplementation::PROPERTY_NAME_UNREAD, false, true],
			'neither' => ['{DAV:}getetag', false, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'requestedCommentPropertyProvider')]
	public function testPreloadOnlyRequestedCommentProperties(
		string $property,
		bool $expectCount,
		bool $expectUnread,
	): void {
		$user = $this->createMock(IUser::class);
		$this->userSession->method('getUser')->willReturn($user);
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(111);

		$this->commentsManager->expects($expectCount ? $this->once() : $this->never())
			->method('getNumberOfCommentsForObjects')
			->willReturn([111 => 0]);
		$this->commentsManager->expects($expectUnread ? $this->once() : $this->never())
			->method('getNumberOfUnreadCommentsForObjects')
			->willReturn([111 => 0]);

		$server = new Server($this->createMock(\Sabre\DAV\Tree::class));
		$this->plugin->initialize($server);
		$server->emit('preloadProperties', [[$file], [$property]]);
	}

	public function testPreloadUnreadCommentsWithoutUser(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(111);

		$this->commentsManager->expects($this->never())
			->method('getNumberOfUnreadCommentsForObjects');

		$server = new Server($this->createMock(\Sabre\DAV\Tree::class));
		$this->plugin->initialize($server);
		$property = CommentPropertiesPluginImplementation::PROPERTY_NAME_UNREAD;
		$server->emit('preloadProperties', [[$file], [$property]]);

		$propFind = new PropFind('/file', [$property], 0);
		$this->plugin->handleGetProperties($propFind, $file);
		$this->assertSame(404, $propFind->getStatus($property));
	}
}
