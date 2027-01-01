<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Sharing\Tests\External;

use OCA\Files_Sharing\External\ExternalShare;
use OCA\Files_Sharing\External\ExternalShareMapper;
use OCP\IDBConnection;
use OCP\Server;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class ExternalShareMapperTest extends TestCase {
	private ExternalShareMapper $mapper;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = Server::get(ExternalShareMapper::class);
	}

	protected function tearDown(): void {
		Server::get(IDBConnection::class)->getQueryBuilder()->delete('share_external')->executeStatement();
		parent::tearDown();
	}

	private function insert(string $user, string $parent = '-1'): ExternalShare {
		$share = new ExternalShare();
		$share->generateId();
		$share->setParent($parent);
		$share->setShareType(IShare::TYPE_GROUP);
		$share->setRemote('https://remote.example/');
		$share->setRemoteId('42');
		$share->setRefreshToken('secret');
		$share->setName('Folder');
		$share->setOwner('alice');
		$share->setUser($user);
		$share->setMountpoint('/Folder');
		$share->setAccepted(IShare::STATUS_ACCEPTED);
		return $this->mapper->insert($share);
	}

	public function testGroupShareIsFoundOnceAMemberAccepted(): void {
		$groupShare = $this->insert('group1');
		$this->insert('member', (string)$groupShare->getId());

		$byToken = $this->mapper->getShareByRemoteIdAndToken('42', 'secret');
		$this->assertSame($groupShare->getId(), $byToken?->getId());
		$byId = $this->mapper->getSharesByRemoteId('42');
		$this->assertSame([$groupShare->getId()], array_map(static fn (ExternalShare $share) => $share->getId(), $byId));

		$this->mapper->delete($groupShare);
		$this->assertNull($this->mapper->getShareByRemoteIdAndToken('42', 'secret'));
	}
}
