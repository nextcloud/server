<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OC\Files\ObjectStore\HomeObjectStoreStorage;
use OC\Files\ObjectStore\PrimaryObjectStoreConfig;
use OCA\Files\Service\ObjectStoreStorageResolver;
use OCP\Files\ObjectStore\IObjectStore;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ObjectStoreStorageResolverTest extends TestCase {
	private PrimaryObjectStoreConfig&MockObject $objectStoreConfig;
	private IUserManager&MockObject $userManager;
	private IObjectStore&MockObject $objectStore;
	private ObjectStoreStorageResolver $resolver;

	protected function setUp(): void {
		parent::setUp();
		$this->objectStoreConfig = $this->createMock(PrimaryObjectStoreConfig::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->objectStore = $this->createMock(IObjectStore::class);
		$this->objectStore->method('getStorageId')->willReturn('bucket0');
		$this->objectStoreConfig->method('buildObjectStore')->willReturn($this->objectStore);
		$this->resolver = new ObjectStoreStorageResolver($this->objectStoreConfig, $this->userManager);
	}

	private static function config(array $arguments = []): array {
		return ['class' => IObjectStore::class, 'arguments' => $arguments + ['multibucket' => false]];
	}

	public function testHomeStorage(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userManager->method('get')->with('alice')->willReturn($user);
		$this->objectStoreConfig->method('getObjectStoreConfigForUser')->with($user)
			->willReturn(self::config(['objectPrefix' => 'prefix:']));

		$storage = $this->resolver->getStorage('object::user:alice');

		$this->assertInstanceOf(HomeObjectStoreStorage::class, $storage);
		$this->assertSame('object::user:alice', $storage->getId());
		$this->assertSame($this->objectStore, $storage->getObjectStore());
		$this->assertSame('prefix:42', $storage->getURN(42));
	}

	public function testHomeStorageOfDeletedUser(): void {
		$this->userManager->method('get')->willReturn(null);
		$this->objectStoreConfig->expects($this->never())->method('getObjectStoreConfigForUser');

		$this->assertNull($this->resolver->getStorage('object::user:alice'));
	}

	public function testRootStorage(): void {
		$this->objectStoreConfig->method('getObjectStoreConfigForRoot')->willReturn(self::config());

		$storage = $this->resolver->getStorage('object::store:bucket0');

		$this->assertNotNull($storage);
		$this->assertSame('object::store:bucket0', $storage->getId());
		$this->assertSame('urn:oid:42', $storage->getURN(42));
	}

	public function testRootStorageOfAnotherStore(): void {
		$this->objectStoreConfig->method('getObjectStoreConfigForRoot')->willReturn(self::config());

		$this->assertNull($this->resolver->getStorage('object::store:other'));
	}

	public function testWithoutObjectStore(): void {
		$this->objectStoreConfig->method('getObjectStoreConfigForRoot')->willReturn(null);

		$this->assertNull($this->resolver->getStorage('object::store:bucket0'));
	}

	public function testOtherStorage(): void {
		$this->objectStoreConfig->expects($this->never())->method('buildObjectStore');

		$this->assertNull($this->resolver->getStorage('object::appdata::preview:1'));
		$this->assertNull($this->resolver->getStorage('local::/data/'));
	}
}
