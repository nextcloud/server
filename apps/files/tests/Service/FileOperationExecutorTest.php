<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OCA\Files\Service\FileOperationExecutor;
use OCA\Files\Service\FileOperationIdentity;
use OCA\Files\Service\FileOperationRequiresClientSession;
use OCA\Files_External\Config\ExternalMountPoint;
use OCA\Files_External\Lib\Auth\AuthMechanism;
use OCA\Files_External\Lib\Backend\Backend;
use OCA\Files_External\Lib\StorageConfig;
use OCA\Files_Trashbin\Sabre\ITrash;
use OCA\Files_Trashbin\Trash\LegacyTrashBackend;
use OCA\Files_Trashbin\Trash\TrashItem;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\Config\IUserConfig;
use OCP\Encryption\IManager as EncryptionManager;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\ISetupManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use OCP\IConfig;
use OCP\IRequestId;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use OCP\Lockdown\ILockdownManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FileOperationExecutorTest extends TestCase {
	private FileOperationExecutor $executor;
	private IRootFolder $root;
	private IAppConfig $appConfig;
	private EncryptionManager $encryption;

	protected function setUp(): void {
		parent::setUp();
		$this->root = $this->createStub(IRootFolder::class);
		$folder = $this->createStub(Folder::class);
		$folder->method('isCreatable')->willReturn(true);
		$userRoot = $this->createStub(IUserFolder::class);
		$userRoot->method('isCreatable')->willReturn(true);
		$userRoot->method('get')->willReturnCallback(function (string $path) use ($folder): Node {
			if (in_array($path, ['directory', 'remote'], true)) {
				return $folder;
			}
			$file = $this->createStub(Node::class);
			$file->method('getId')->willReturn($path === 'a file' ? 41 : 42);
			$file->method('getPath')->willReturn($path);
			$file->method('isReadable')->willReturn(true);
			$file->method('isDeletable')->willReturn(true);
			return $file;
		});
		$this->root->method('getUserFolder')->willReturn($userRoot);
		$this->appConfig = $this->createStub(IAppConfig::class);
		$this->encryption = $this->createStub(EncryptionManager::class);
		$session = $this->createStub(IUserSession::class);
		$alice = $this->createStub(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$alice->method('isEnabled')->willReturn(true);
		$session->method('getUser')->willReturn($alice);
		$this->executor = $this->makeExecutor($this->createStub(IUserManager::class), $session);
	}

	private function makeExecutor(IUserManager $manager, IUserSession $session, bool $filesystemAllowed = true): FileOperationExecutor {
		$lockdown = $this->createStub(ILockdownManager::class);
		$lockdown->method('canAccessFilesystem')->willReturn($filesystemAllowed);
		$config = $this->createStub(IUserConfig::class);
		$config->method('getValueBool')->willReturn(true);
		$identity = $this->createStub(FileOperationIdentity::class);
		$identity->method('forNode')->willReturnCallback(static fn (Node $node): array => [
			'storage' => 101,
			'fileId' => $node->getId(),
			'path' => $node->getPath(),
		]);
		$identity->method('forDestination')->willReturnCallback(static fn (Folder $folder, string $path): array => [
			'storage' => 101,
			'fileId' => null,
			'path' => $path,
		]);
		return new FileOperationExecutor(
			$manager,
			$session,
			$this->root,
			$this->createStub(ISetupManager::class),
			$this->createStub(IAppManager::class),
			$this->appConfig,
			$this->encryption,
			$lockdown,
			$config,
			$this->createStub(IRequestId::class),
			$this->createStub(IConfig::class),
			$this->createStub(LoggerInterface::class),
			$identity,
		);
	}

	public function testRejectsSubmissionFromATokenWithoutFilesystemAccess(): void {
		$session = $this->createStub(IUserSession::class);
		$alice = $this->createStub(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$alice->method('isEnabled')->willReturn(true);
		$session->method('getUser')->willReturn($alice);
		$executor = $this->makeExecutor($this->createStub(IUserManager::class), $session, false);

		$this->expectException(\InvalidArgumentException::class);
		$executor->validate('alice', 'delete', ['source' => 'files/alice/item', 'fileId' => 42]);
	}

	#[DataProvider('sessionMountProvider')]
	public function testSessionOnlyStorageFallsBackBeforeQueueing(string $path, string $operation): void {
		$sessionMount = $this->createStub(IMountPoint::class);
		$sessionMount->method('getMountType')->willReturn('external-session');
		$home = $this->createStub(IMountPoint::class);
		$home->method('getMountType')->willReturn('home');
		$this->root->method('getMount')->willReturnCallback(fn (string $fullPath) => $fullPath === $path ? $sessionMount : $home);

		$this->expectException(FileOperationRequiresClientSession::class);
		$this->executor->validate('alice', $operation, [
			'source' => 'files/alice/source',
			'destination' => 'files/alice/destination',
			'fileId' => 42,
		]);
	}

	public static function sessionMountProvider(): array {
		return [
			'copy source' => ['/alice/files/source', 'copy'],
			'copy destination' => ['/alice/files/destination', 'copy'],
			'rename' => ['/alice/files/source', 'move'],
		];
	}

	#[DataProvider('externalChangeProvider')]
	public function testCapturesAnExternalMountAndRejectsReconfiguration(string $change, string $operation): void {
		$home = $this->createStub(IMountPoint::class);
		$home->method('getMountType')->willReturn('home');
		$remote = $this->createStub(ExternalMountPoint::class);
		$remote->method('getMountType')->willReturn('external');
		$remote->method('getMountId')->willReturn(7);
		$remote->method('getMountPoint')->willReturn('/alice/files/remote/');
		$backend = $this->createStub(Backend::class);
		$backend->method('getIdentifier')->willReturn('amazons3');
		$auth = $this->createStub(AuthMechanism::class);
		$auth->method('getIdentifier')->willReturn('amazons3::accesskey');
		$config = new StorageConfig(7);
		$config->setBackend($backend);
		$config->setAuthMechanism($auth);
		$config->setBackendOption('port', 18181);
		$remote->method('getStorageConfig')->willReturn($config);
		$storageId = 101;
		$remote->method('getNumericStorageId')->willReturnCallback(function () use (&$storageId) {
			return $storageId;
		});
		$this->root->method('getMount')->willReturnCallback(fn (string $path) => str_starts_with($path, '/alice/files/remote/') ? $remote : $home);
		$alice = $this->createStub(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$alice->method('isEnabled')->willReturn(true);
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($alice);
		$users = $this->createMock(IUserManager::class);
		$users->expects(self::once())->method('get')->with('alice')->willReturn($alice);
		$executor = $this->makeExecutor($users, $session);
		$entry = $executor->validate('alice', $operation, [
			'source' => $operation === 'move' ? 'files/alice/remote/item' : 'files/alice/item',
			'destination' => 'files/alice/remote/renamed',
			'fileId' => 42,
			'externalMounts' => 'untrusted',
		]);

		self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $entry['externalMounts'] ?? '');
		self::assertArrayNotHasKey('admissionError', $entry);
		self::assertCount(2, $entry['reservations']);
		if ($change === 'storage') {
			$storageId = 102;
		} else {
			$config->setBackendOption('port', 18182);
		}
		self::assertSame([
			'status' => 'conflict',
			'error' => 'external_storage_changed',
		], $executor->execute('alice', $operation, $entry));
	}

	public static function externalChangeProvider(): array {
		return [
			'copy to mount after storage identity changes' => ['storage', 'copy'],
			'copy to mount after endpoint changes' => ['port', 'copy'],
			'rename on mount after storage identity changes' => ['storage', 'move'],
			'rename on mount after endpoint changes' => ['port', 'move'],
		];
	}

	public function testSessionEncryptionKeyNeverEntersTheQueue(): void {
		$this->encryption->method('isEnabled')->willReturn(true);
		$this->encryption->method('getDefaultEncryptionModuleId')->willReturn('OC_DEFAULT_MODULE');
		$this->appConfig->method('getValueBool')->willReturn(false);

		$this->expectException(FileOperationRequiresClientSession::class);
		$this->executor->validate('alice', 'delete', ['source' => 'files/alice/source', 'fileId' => 42]);
	}

	public function testPreservesTheExplicitReplacementCondition(): void {
		$entry = $this->executor->validate('alice', 'copy', [
			'source' => 'files/alice/item',
			'destination' => 'files/alice/other',
			'overwrite' => true,
			'destinationEtag' => '"destination-a3b9"',
			'fileId' => 42,
		]);

		self::assertTrue($entry['overwrite']);
		self::assertSame('"destination-a3b9"', $entry['destinationEtag']);
	}

	public function testCanonicalizesRelativeFileResourcesAndPreservesOverwriteIntent(): void {
		$entry = $this->executor->validate('alice', 'move', [
			'source' => 'files/alice/a%20file',
			'destination' => '/files/alice/directory/a%20file',
			'fileId' => 41,
		]);

		self::assertSame([
			'source' => 'files/alice/a%20file',
			'destination' => 'files/alice/directory/a%20file',
			'overwrite' => false,
			'fileId' => 41,
			'reservations' => [
				['storage' => 101, 'fileId' => 41, 'path' => 'a file'],
				['storage' => 101, 'fileId' => null, 'path' => 'directory/a file'],
			],
		], $entry);
	}

	public function testRejectsAReplacedSourceAtAdmission(): void {
		$entry = $this->executor->validate('alice', 'delete', [
			'source' => 'files/alice/item',
			'fileId' => 41,
		]);
		self::assertSame('source_changed', $entry['admissionError']);
		self::assertArrayNotHasKey('reservations', $entry);
	}

	public function testOnlyTrashEntriesAreAcceptedForPermanentDelete(): void {
		self::assertSame([
			'source' => 'trashbin/alice/trash/archive.d1700000000',
			'fileId' => 42,
			'reservations' => [FileOperationIdentity::forTrash('trashbin/alice/trash/archive.d1700000000')],
		], $this->executor->validate('alice', 'delete', [
			'source' => 'trashbin/alice/trash/archive.d1700000000',
			'fileId' => 42,
		]));
	}

	public function testPreservesTrashRecordIdentityForASnapshotEntry(): void {
		$entry = [
			'source' => 'trashbin/alice/trash/archive.d1700000000',
			'fileId' => 42,
			'trashRecordId' => 99,
		];
		self::assertSame(
			$entry + ['reservations' => [FileOperationIdentity::forTrash($entry['source'])]],
			$this->executor->validate('alice', 'delete', $entry),
		);
	}

	public function testSnapshotIdentityRejectsAReplacementWithTheSameDavNameAndFileId(): void {
		$file = $this->createStub(FileInfo::class);
		$file->method('getId')->willReturn(42);
		$item = new TrashItem(
			$this->createStub(LegacyTrashBackend::class),
			'archive',
			1700000000,
			'/archive.d1700000000',
			$file,
			$this->createStub(IUser::class),
			null,
			99,
		);
		$node = $this->createStub(ITrash::class);
		$node->method('getFileId')->willReturn(42);
		$node->method('getFileInfo')->willReturn($item);
		$matches = new \ReflectionMethod($this->executor, 'matchesTrashRecord');

		self::assertTrue($matches->invoke($this->executor, $node, 99));
		self::assertFalse($matches->invoke($this->executor, $node, 98));
	}

	public function testSnapshotWithoutGenerationFailsBeforeSettingUpAWorkerSession(): void {
		self::assertSame([
			'status' => 'failed',
			'error' => 'trash_snapshot_identity_unavailable',
		], $this->executor->execute('alice', 'delete', [
			'source' => 'trashbin/alice/trash/archive.d1700000000',
			'fileId' => 42,
			'trashRecordId' => null,
		]));
	}

	#[DataProvider('invalidEntryProvider')]
	public function testRejectsInvalidOrOutOfScopeResources(string $operation, array $entry): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->executor->validate('alice', $operation, $entry + ['fileId' => 42]);
	}

	public static function invalidEntryProvider(): array {
		return [
			'other user' => ['delete', ['source' => 'files/bob/item']],
			'other destination' => ['move', ['source' => 'files/alice/item', 'destination' => 'files/bob/item']],
			'encoded traversal' => ['delete', ['source' => 'files/alice/%2e%2e/bob/item']],
			'encoded separator' => ['delete', ['source' => 'files/alice/directory%2fitem']],
			'encoded backslash' => ['delete', ['source' => 'files/alice/directory%5citem']],
			'malformed escape' => ['delete', ['source' => 'files/alice/item%']],
			'encoded null' => ['delete', ['source' => 'files/alice/item%00']],
			'double leading slash' => ['delete', ['source' => '//files/alice/item']],
			'foreign URL' => ['delete', ['source' => 'https://external.example/files/alice/item']],
			'DAV query' => ['delete', ['source' => 'files/alice/item?x=y']],
			'home' => ['delete', ['source' => 'files/alice']],
			'trash root' => ['delete', ['source' => 'trashbin/alice/trash']],
			'trash record on live file' => ['delete', ['source' => 'files/alice/item', 'trashRecordId' => 99]],
			'invalid trash record' => ['delete', ['source' => 'trashbin/alice/trash/item', 'trashRecordId' => -1]],
			'special endpoint' => ['delete', ['source' => 'uploads/alice/workspace/item']],
			'trash restore route' => ['move', ['source' => 'trashbin/alice/trash/item', 'destination' => 'files/alice/item']],
			'not an operation' => ['propfind', ['source' => 'files/alice/item']],
			'string overwrite' => ['copy', ['source' => 'files/alice/item', 'destination' => 'files/alice/other', 'overwrite' => 'true']],
			'copy into itself' => ['copy', ['source' => 'files/alice/item', 'destination' => 'files/alice/item/other']],
			'copy over ancestor' => ['copy', ['source' => 'files/alice/item/file', 'destination' => 'files/alice/item', 'overwrite' => true]],
			'ETag without explicit overwrite' => ['copy', ['source' => 'files/alice/item', 'destination' => 'files/alice/other', 'destinationEtag' => '"etag"']],
			'ETag with conditional syntax' => ['copy', ['source' => 'files/alice/item', 'destination' => 'files/alice/other', 'overwrite' => true, 'destinationEtag' => '"etag]"']],
		];
	}

	public function testReportsAnUnmodifiedLockedResource(): void {
		$owner = $this->createStub(IUser::class);
		$owner->method('getUID')->willReturn('alice');
		$owner->method('isEnabled')->willReturn(true);
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturn($owner);
		$executor = $this->makeExecutor($users, $this->createStub(IUserSession::class));
		$this->root->method('getMount')->willThrowException(new LockedException('/alice/files/locked.txt'));

		self::assertSame([
			'status' => 'failed',
			'error' => 'operation_locked',
		], $executor->execute('alice', 'delete', ['source' => 'files/alice/locked.txt', 'fileId' => 42]));
	}

	public function testRefusesToRunForADisabledAccount(): void {
		$owner = $this->createStub(IUser::class);
		$owner->method('getUID')->willReturn('alice');
		$owner->method('isEnabled')->willReturn(false);
		$users = $this->createMock(IUserManager::class);
		$users->expects(self::once())->method('get')->with('alice')->willReturn($owner);
		$session = $this->createMock(IUserSession::class);
		$session->expects(self::never())->method('setVolatileActiveUser');
		$executor = $this->makeExecutor($users, $session);

		self::assertSame('failed', $executor->execute('alice', 'delete', [
			'source' => 'files/alice/item',
			'fileId' => 42,
		])['status']);
	}
}
