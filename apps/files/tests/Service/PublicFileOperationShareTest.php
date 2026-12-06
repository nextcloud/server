<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use InvalidArgumentException;
use OCA\DAV\Files\Sharing\PublicFileOperationShareView;
use OCA\Files\Service\FileOperationIdentity;
use OCA\Files\Service\FileOperationRequiresClientSession;
use OCA\Files\Service\PublicFileOperationShare;
use OCP\Config\IUserConfig;
use OCP\Constants;
use OCP\Encryption\IManager as EncryptionManager;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PublicFileOperationShareTest extends TestCase {
	private IManager $shares;
	private Folder $root;
	private IRootFolder $files;
	private PublicFileOperationShare $service;
	private array $shareState;
	private bool $sourceDeletable = true;
	private bool $sourceUpdateable = true;
	private bool $parentCreatable = true;
	private bool $parentUpdateable = true;
	private ?string $disabledUser = null;

	protected function setUp(): void {
		parent::setUp();
		$this->shareState = [
			'getFullId' => 'ocinternal:123',
			'getToken' => 'sensitive-link-token',
			'getPassword' => 'sensitive-password-hash',
			'isPasswordProtected' => true,
			'isPasswordHashed' => true,
			'getNodeId' => 45,
			'getShareOwner' => 'owner',
			'getSharedBy' => 'sharer',
			'getPermissions' => Constants::PERMISSION_ALL,
			'getShareType' => IShare::TYPE_LINK,
			'getNodeType' => 'folder',
			'canDownload' => true,
		];
		$this->shares = $this->createStub(IManager::class);
		$this->files = $this->createStub(IRootFolder::class);
		$this->root = $this->createStub(Folder::class);
		$this->root->method('getId')->willReturn(45);
		$this->root->method('getPath')->willReturn('/sharer/files/shared');
		$this->root->method('isShareable')->willReturn(true);
		$source = $this->createStub(Node::class);
		$source->method('getId')->willReturn(70);
		$source->method('isReadable')->willReturn(true);
		$source->method('isDeletable')->willReturnCallback(fn () => $this->sourceDeletable);
		$source->method('isUpdateable')->willReturnCallback(fn () => $this->sourceUpdateable);
		$parent = $this->createStub(Folder::class);
		$parent->method('getId')->willReturn(76);
		$parent->method('isCreatable')->willReturnCallback(fn () => $this->parentCreatable);
		$parent->method('isUpdateable')->willReturnCallback(fn () => $this->parentUpdateable);
		$this->root->method('get')->willReturnMap([
			['source & name', $source],
			['target', $parent],
			['target/source & name', $source],
		]);
		$userFolder = $this->createStub(IUserFolder::class);
		$userFolder->method('getFirstNodeById')->willReturnMap([[45, $this->root]]);
		$this->files->method('getUserFolder')->willReturnMap([['sharer', $userFolder]]);
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(true);
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('test-server-key');
		$users = $this->createStub(IUserManager::class);
		$owner = $this->createStub(IUser::class);
		$owner->method('isEnabled')->willReturn(true);
		$sharer = $this->createStub(IUser::class);
		$sharer->method('isEnabled')->willReturn(true);
		$users->method('get')->willReturnMap([['owner', $owner], ['sharer', $sharer]]);
		$userConfig = $this->createStub(IUserConfig::class);
		$userConfig->method('getValueBool')->willReturnCallback(fn (string $uid) => $uid !== $this->disabledUser);
		$identity = $this->createStub(FileOperationIdentity::class);
		$identity->method('forNode')->willReturnMap([[$source, ['storage' => 3, 'fileId' => 70, 'path' => 'folder/source & name']]]);
		$identity->method('forDestination')->willReturnMap([[$this->root, 'target/file', ['storage' => 3, 'fileId' => null, 'path' => 'folder/target/file']]]);
		$this->service = new PublicFileOperationShare(
			$this->shares,
			$config,
			$appConfig,
			$this->files,
			new PublicFileOperationShareView($this->files),
			$this->createStub(EncryptionManager::class),
			$users,
			$userConfig,
			$identity,
		);
	}

	private function share(array $overrides = []): IShare {
		$share = $this->createStub(IShare::class);
		foreach ($overrides + $this->shareState as $method => $value) {
			$share->method($method)->willReturn($value);
		}
		return $share;
	}

	public function testBindsTheCurrentLinkWithoutStoringItsCredentials(): void {
		$share = $this->share();
		$this->shares->method('getShareById')->willReturnMap([['ocinternal:123', null, true, $share]]);
		$this->shares->method('getShareByToken')->willReturnMap([['sensitive-link-token', $share]]);
		$binding = $this->service->bind($share);
		self::assertSame('ocinternal:123', $binding['shareId']);
		self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $binding['seal']);
		self::assertGreaterThan(time(), $binding['expiresAt']);
		self::assertLessThanOrEqual(time() + 900, $binding['expiresAt']);
		self::assertStringNotContainsString('sensitive-', json_encode($binding, JSON_THROW_ON_ERROR));
		self::assertSame($share, $this->service->resolve($binding));
	}

	public function testBindsUnicodePublicAlias(): void {
		$alias = 'папка-資料-٢';
		$share = $this->share(['getToken' => $alias]);
		$this->shares->method('getShareById')->willReturn($share);
		$this->shares->method('getShareByToken')->willReturnMap([[$alias, $share]]);
		$binding = $this->service->bind($share);
		self::assertStringNotContainsString($alias, json_encode($binding, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
		self::assertSame($share, $this->service->resolve($binding));
	}

	#[DataProvider('bindingChanges')]
	public function testRejectsChangesToTheBoundPrincipal(array $changed, array $bindingChanges = []): void {
		$binding = $this->service->bind($this->share());
		$current = $this->share($changed);
		$this->shares->method('getShareById')->willReturn($current);
		$this->shares->method('getShareByToken')->willReturn($current);
		$this->expectException(ShareNotFound::class);
		$this->service->resolve($bindingChanges + $binding);
	}

	public static function bindingChanges(): array {
		return [
			'token' => [['getToken' => 'another-token']],
			'password' => [['getPassword' => 'another-password-hash']],
			'reset password' => [['getPassword' => null, 'isPasswordProtected' => false]],
			'password expired' => [['getPasswordExpirationTime' => new \DateTimeImmutable('@1')]],
			'root' => [['getNodeId' => 46]],
			'sharer' => [['getSharedBy' => 'different-sharer']],
			'owner' => [['getShareOwner' => 'different-owner']],
			'type' => [['getShareType' => IShare::TYPE_EMAIL]],
			'file share' => [['getNodeType' => 'file']],
			'expired binding' => [[], ['expiresAt' => 1]],
			'altered seal' => [[], ['seal' => str_repeat('0', 64)]],
		];
	}

	public function testRejectsARevokedShare(): void {
		$this->shares->method('getShareById')->willThrowException(new ShareNotFound());
		$binding = $this->service->bind($this->share());
		$this->expectException(ShareNotFound::class);
		$this->service->resolve($binding);
	}

	public function testUsesCurrentLinkPermissionsFromTheTokenLookup(): void {
		$share = $this->share();
		$this->shares->method('getShareById')->willReturn($share);
		$this->shares->method('getShareByToken')->willReturn($this->share(['getPermissions' => Constants::PERMISSION_READ]));
		$current = $this->service->resolve($this->service->bind($share));
		$this->expectException(InvalidArgumentException::class);
		$this->service->checkPermissions($current, 'delete', ['source' => 'a']);
	}

	#[DataProvider('publicPrincipals')]
	public function testChecksCurrentEnabledPreferenceEvenWhenTheUserObjectIsCached(string $uid): void {
		$share = $this->share();
		$this->shares->method('getShareById')->willReturn($share);
		$this->shares->method('getShareByToken')->willReturn($share);
		$binding = $this->service->bind($share);
		$this->disabledUser = $uid;
		$this->expectException(ShareNotFound::class);
		$this->service->resolve($binding);
	}

	public static function publicPrincipals(): array {
		return [['owner'], ['sharer']];
	}

	#[DataProvider('invalidPaths')]
	public function testRejectsEscapingOrAmbiguousPaths(string $path): void {
		$this->expectException(InvalidArgumentException::class);
		$this->service->validate($this->share(), 'delete', ['source' => $path]);
	}

	public static function invalidPaths(): array {
		return array_map(static fn (string $path) => [$path], ['', '/', '../other', 'a/%2e%2E/f', 'a%2Fb', 'a%5Cb', 'a/a//b', 'a%00', 'a?foo', 'a%zz']);
	}

	public function testCapturesSourceAndDestinationParentIdsWithinTheShare(): void {
		$mount = $this->createStub(IMountPoint::class);
		$this->files->method('getMount')->willReturn($mount);
		$entry = $this->service->validate($this->share(), 'copy', ['source' => 'source%20%26%20name', 'destination' => 'target/file']);
		self::assertSame([
			'source' => 'source%20%26%20name',
			'destination' => 'target/file',
			'overwrite' => false,
			'fileId' => 70,
			'destinationParentId' => 76,
			'reservations' => [
				['storage' => 3, 'fileId' => 70, 'path' => 'folder/source & name'],
				['storage' => 3, 'fileId' => null, 'path' => 'folder/target/file'],
			],
		], $entry);
	}

	public function testRejectsAnUnexpectedSubmissionSourceId(): void {
		$mount = $this->createStub(IMountPoint::class);
		$this->files->method('getMount')->willReturn($mount);
		$this->expectException(InvalidArgumentException::class);
		$this->service->validate($this->share(), 'delete', ['source' => 'source%20%26%20name', 'fileId' => 71]);
	}

	#[DataProvider('lowerPermissionChecks')]
	public function testRejectsSubmissionWhenTheShareMaskAllowsButTheStorageDenies(
		string $operation,
		array $entry,
		string $deniedPermission,
	): void {
		$this->{$deniedPermission} = false;
		$mount = $this->createStub(IMountPoint::class);
		$this->files->method('getMount')->willReturn($mount);

		$this->expectException(InvalidArgumentException::class);
		$this->service->validate($this->share(), $operation, $entry);
	}

	public static function lowerPermissionChecks(): array {
		return [
			'delete denied' => ['delete', ['source' => 'source%20%26%20name'], 'sourceDeletable'],
			'copy destination creation denied' => ['copy', ['source' => 'source%20%26%20name', 'destination' => 'target/file'], 'parentCreatable'],
			'cross-folder move source removal denied' => ['move', ['source' => 'source%20%26%20name', 'destination' => 'target/file'], 'sourceDeletable'],
			'rename parent update denied' => ['move', ['source' => 'target/source%20%26%20name', 'destination' => 'target/file'], 'parentUpdateable'],
		];
	}

	public function testCanOnlyReplaceThroughTheInteractiveDavRequest(): void {
		$this->expectException(FileOperationRequiresClientSession::class);
		$this->service->validate($this->share(), 'copy', ['source' => 'source', 'destination' => 'other', 'overwrite' => true]);
	}

	public function testNestedMountsRequireTheInteractiveDavRequest(): void {
		$root = $this->createStub(IMountPoint::class);
		$root->method('getMountPoint')->willReturn('/sharer/');
		$nested = $this->createStub(IMountPoint::class);
		$nested->method('getMountPoint')->willReturn('/sharer/files/shared/source & name/');
		$this->files->method('getMount')->willReturnMap([
			['/sharer/files/shared', $root],
			['/sharer/files/shared/source & name', $nested],
		]);
		$this->expectException(FileOperationRequiresClientSession::class);
		$this->service->validate($this->share(), 'delete', ['source' => 'source%20%26%20name']);
	}
}
