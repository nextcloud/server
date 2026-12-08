<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Encryption\Tests\Crypto;

use OC\Encryption\Exceptions\DecryptionFailedException;
use OC\Files\View;
use OCA\Encryption\Crypto\Crypt;
use OCA\Encryption\Crypto\DecryptAll;
use OCA\Encryption\Crypto\EncryptAll;
use OCA\Encryption\Crypto\Encryption;
use OCA\Encryption\Exceptions\MultiKeyEncryptException;
use OCA\Encryption\Exceptions\PublicKeyMissingException;
use OCA\Encryption\KeyManager;
use OCA\Encryption\Session;
use OCA\Encryption\Util;
use OCP\Files\Storage\IStorage;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Test\TestCase;

class EncryptionTest extends TestCase {

	protected Encryption $instance;

	protected KeyManager&MockObject $keyManagerMock;
	protected EncryptAll&MockObject $encryptAllMock;
	protected DecryptAll&MockObject $decryptAllMock;
	protected Session&MockObject $sessionMock;
	protected Crypt&MockObject $cryptMock;
	protected Util&MockObject $utilMock;
	protected LoggerInterface&MockObject $loggerMock;
	protected IL10N&MockObject $l10nMock;
	protected IStorage&MockObject $storageMock;

	protected function setUp(): void {
		parent::setUp();

		$this->storageMock = $this->getMockBuilder(IStorage::class)
			->disableOriginalConstructor()->getMock();
		$this->cryptMock = $this->getMockBuilder(Crypt::class)
			->disableOriginalConstructor()
			->getMock();
		$this->utilMock = $this->getMockBuilder(Util::class)
			->disableOriginalConstructor()
			->getMock();
		$this->keyManagerMock = $this->getMockBuilder(KeyManager::class)
			->disableOriginalConstructor()
			->getMock();
		$this->sessionMock = $this->getMockBuilder(Session::class)
			->disableOriginalConstructor()
			->getMock();
		$this->encryptAllMock = $this->getMockBuilder(EncryptAll::class)
			->disableOriginalConstructor()
			->getMock();
		$this->decryptAllMock = $this->getMockBuilder(DecryptAll::class)
			->disableOriginalConstructor()
			->getMock();
		$this->loggerMock = $this->getMockBuilder(LoggerInterface::class)
			->disableOriginalConstructor()
			->getMock();
		$this->l10nMock = $this->getMockBuilder(IL10N::class)
			->disableOriginalConstructor()
			->getMock();
		$this->l10nMock->expects($this->any())
			->method('t')
			->with($this->anything())
			->willReturnArgument(0);

		$this->instance = new Encryption(
			$this->cryptMock,
			$this->keyManagerMock,
			$this->utilMock,
			$this->sessionMock,
			$this->encryptAllMock,
			$this->decryptAllMock,
			$this->loggerMock,
			$this->l10nMock
		);
	}

	/**
	 * test if public key from one of the recipients is missing
	 */
	public function testEndUser1(): void {
		$this->sessionMock->expects($this->once())
			->method('decryptAllModeActivated')
			->willReturn(false);

		$this->instance->begin('/foo/bar', 'user1', 'r', [], ['users' => ['user1', 'user2', 'user3']]);
		$this->endTest();
	}

	/**
	 * test if public key from owner is missing
	 *
	 */
	public function testEndUser2(): void {
		$this->sessionMock->expects($this->once())
			->method('decryptAllModeActivated')
			->willReturn(false);

		$this->expectException(PublicKeyMissingException::class);

		$this->instance->begin('/foo/bar', 'user2', 'r', [], ['users' => ['user1', 'user2', 'user3']]);
		$this->endTest();
	}

	/**
	 * common part of testEndUser1 and testEndUser2
	 *
	 * @throws PublicKeyMissingException
	 */
	public function endTest() {
		// prepare internal variables
		self::invokePrivate($this->instance, 'isWriteOperation', [true]);
		self::invokePrivate($this->instance, 'writeCache', ['']);

		$this->keyManagerMock->expects($this->any())
			->method('getPublicKey')
			->willReturnCallback([$this, 'getPublicKeyCallback']);
		$this->keyManagerMock->expects($this->any())
			->method('addSystemKeys')
			->willReturnCallback([$this, 'addSystemKeysCallback']);
		$this->cryptMock->expects($this->any())
			->method('multiKeyEncrypt')
			->willReturn([]);

		$this->instance->end('/foo/bar');
	}

	public function getPublicKeyCallback($uid) {
		if ($uid === 'user2') {
			throw new PublicKeyMissingException($uid);
		}
		return $uid;
	}

	public function addSystemKeysCallback($accessList, $publicKeys) {
		$this->assertSame(2, count($publicKeys));
		$this->assertArrayHasKey('user1', $publicKeys);
		$this->assertArrayHasKey('user3', $publicKeys);
		return $publicKeys;
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataProviderForTestGetPathToRealFile')]
	public function testGetPathToRealFile($path, $expected): void {
		$this->assertSame($expected,
			self::invokePrivate($this->instance, 'getPathToRealFile', [$path])
		);
	}

	public static function dataProviderForTestGetPathToRealFile(): array {
		return [
			['/user/files/foo/bar.txt', '/user/files/foo/bar.txt'],
			['/user/files/foo.txt', '/user/files/foo.txt'],
			['/user/files_versions/foo.txt.v543534', '/user/files/foo.txt'],
			['/user/files_versions/foo/bar.txt.v5454', '/user/files/foo/bar.txt'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestBegin')]
	public function testBegin($mode, $header, $legacyCipher, $defaultCipher, $fileKey, $expected): void {
		$this->sessionMock->expects($this->once())
			->method('decryptAllModeActivated')
			->willReturn(false);

		$this->sessionMock->expects($this->never())->method('getDecryptAllUid');
		$this->sessionMock->expects($this->never())->method('getDecryptAllKey');
		$this->keyManagerMock->expects($this->never())->method('getEncryptedFileKey');
		$this->keyManagerMock->expects($this->never())->method('getShareKey');
		$this->cryptMock->expects($this->never())->method('multiKeyDecrypt');

		$this->cryptMock->expects($this->any())
			->method('getCipher')
			->willReturn($defaultCipher);
		$this->cryptMock->expects($this->any())
			->method('getLegacyCipher')
			->willReturn($legacyCipher);
		if (empty($fileKey)) {
			$this->cryptMock->expects($this->once())
				->method('generateFileKey')
				->willReturn('fileKey');
		} else {
			$this->cryptMock->expects($this->never())
				->method('generateFileKey');
		}

		$this->keyManagerMock->expects($this->once())
			->method('getFileKey')
			->willReturn($fileKey);

		$result = $this->instance->begin('/user/files/foo.txt', 'user', $mode, $header, []);

		$this->assertArrayHasKey('cipher', $result);
		$this->assertSame($expected, $result['cipher']);
		if ($mode === 'w') {
			$this->assertTrue(self::invokePrivate($this->instance, 'isWriteOperation'));
		} else {
			$this->assertFalse(self::invokePrivate($this->instance, 'isWriteOperation'));
		}
	}

	public static function dataTestBegin(): array {
		return [
			['w', ['cipher' => 'myCipher'], 'legacyCipher', 'defaultCipher', 'fileKey', 'defaultCipher'],
			['r', ['cipher' => 'myCipher'], 'legacyCipher', 'defaultCipher', 'fileKey', 'myCipher'],
			['w', [], 'legacyCipher', 'defaultCipher', '', 'defaultCipher'],
			['r', [], 'legacyCipher', 'defaultCipher', 'file_key', 'legacyCipher'],
		];
	}

	/**
	 * test begin() if decryptAll mode was activated
	 */
	public function testBeginDecryptAll(): void {
		$path = '/user/files/foo.txt';
		$fileKey = 'fileKey';

		$this->sessionMock->expects($this->once())
			->method('decryptAllModeActivated')
			->willReturn(true);
		$this->keyManagerMock->expects($this->once())
			->method('getFileKey')
			->with($path, null, true)
			->willReturn($fileKey);

		$this->instance->begin($path, 'user', 'r', [], []);

		$this->assertSame($fileKey,
			$this->invokePrivate($this->instance, 'fileKey')
		);
	}

	/**
	 * test begin() if encryption is not initialized but the master key is enabled
	 * in this case we can initialize the encryption without a username/password
	 * and continue
	 */
	public function testBeginInitMasterKey(): void {
		$this->sessionMock->expects($this->once())
			->method('decryptAllModeActivated')
			->willReturn(false);

		$this->sessionMock->expects($this->once())->method('isReady')->willReturn(false);
		$this->utilMock->expects($this->once())->method('isMasterKeyEnabled')
			->willReturn(true);
		$this->keyManagerMock->expects($this->once())->method('init')->with('', '');

		$this->instance->begin('/user/files/welcome.txt', 'user', 'r', [], []);
	}

	public function testUpdateWithoutFileKeyReturnsFalseWithoutChangingKeys(): void {
		$this->keyManagerMock->expects($this->once())
			->method('getFileKey')
			->with('path', null)
			->willReturn('');
		$this->utilMock->expects($this->never())->method('getOwner');
		$this->keyManagerMock->expects($this->never())->method('getPublicKey');
		$this->keyManagerMock->expects($this->never())->method('addSystemKeys');
		$this->cryptMock->expects($this->never())->method('multiKeyEncrypt');
		$this->keyManagerMock->expects($this->never())->method('deleteAllFileKeys');
		$this->keyManagerMock->expects($this->never())->method('setShareKey');

		$this->assertFalse($this->instance->update(
			'path',
			'ignored',
			['users' => ['owner'], 'public' => false],
		));
	}

	public function testUpdateNoUsers(): void {
		$this->invokePrivate($this->instance, 'rememberVersion', [['path' => 2]]);

		$this->keyManagerMock->expects($this->never())->method('getFileKey');
		$this->keyManagerMock->expects($this->never())->method('getPublicKey');
		$this->keyManagerMock->expects($this->never())->method('addSystemKeys');
		$this->keyManagerMock->expects($this->once())->method('setVersion')
			->willReturnCallback(function ($path, $version, $view): void {
				$this->assertSame('path', $path);
				$this->assertSame(2, $version);
				$this->assertTrue($view instanceof View);
			});
		$this->keyManagerMock->expects($this->never())->method('deleteAllFileKeys');
		$this->keyManagerMock->expects($this->never())->method('setShareKey');

		$this->assertFalse($this->instance->update('path', 'ignored', []));
	}

	public function testUpdateReplacesShareKeysForAvailableRecipients(): void {
		$accessList = ['users' => ['owner', 'recipient'], 'public' => false];
		$publicKeys = ['owner' => 'owner-public-key', 'recipient' => 'recipient-public-key'];
		$shareKeys = ['owner' => 'owner-share-key', 'recipient' => 'recipient-share-key'];

		$this->keyManagerMock->expects($this->once())
			->method('getFileKey')
			->with('path', null)
			->willReturn('fileKey');
		$this->utilMock->expects($this->once())
			->method('getOwner')
			->with('path')
			->willReturn('owner');
		$this->keyManagerMock->expects($this->exactly(2))
			->method('getPublicKey')
			->willReturnMap([
				['owner', 'owner-public-key'],
				['recipient', 'recipient-public-key'],
			]);
		$this->keyManagerMock->expects($this->once())
			->method('addSystemKeys')
			->with($accessList, $publicKeys, 'owner')
			->willReturn($publicKeys);
		$this->cryptMock->expects($this->once())
			->method('multiKeyEncrypt')
			->with('fileKey', $publicKeys)
			->willReturn($shareKeys);
		$this->keyManagerMock->expects($this->once())
			->method('deleteAllFileKeys')
			->with('path')
			->willReturn(true);
		$this->keyManagerMock->expects($this->exactly(2))
			->method('setShareKey')
			->willReturnCallback(function ($path, $uid, $key) use ($shareKeys): bool {
				$this->assertSame('path', $path);
				$this->assertSame($shareKeys[$uid], $key);
				return true;
			});

		$this->assertTrue($this->instance->update('path', 'ignored', $accessList));
	}

	public function testUpdateMissingOwnerPublicKeyAbortsBeforeDeletingKeys(): void {
		$accessList = ['users' => ['owner', 'recipient'], 'public' => false];

		$this->keyManagerMock->expects($this->once())
			->method('getFileKey')
			->with('path', null)
			->willReturn('fileKey');
		$this->utilMock->expects($this->once())
			->method('getOwner')
			->with('path')
			->willReturn('owner');
		$this->keyManagerMock->expects($this->once())
			->method('getPublicKey')
			->with('owner')
			->willThrowException(new PublicKeyMissingException('owner'));
		$this->cryptMock->expects($this->never())->method('multiKeyEncrypt');
		$this->keyManagerMock->expects($this->never())->method('deleteAllFileKeys');
		$this->keyManagerMock->expects($this->never())->method('setShareKey');

		$this->expectException(PublicKeyMissingException::class);
		$this->instance->update('path', 'ignored', $accessList);
	}

	public function testUpdateMissingNonOwnerPublicKeyContinuesWithAvailableRecipients(): void {
		$accessList = ['users' => ['owner', 'missing', 'recipient'], 'public' => false];
		$publicKeys = ['owner' => 'owner-public-key', 'recipient' => 'recipient-public-key'];
		$shareKeys = ['owner' => 'owner-share-key', 'recipient' => 'recipient-share-key'];

		$this->keyManagerMock->expects($this->once())
			->method('getFileKey')
			->with('path', null)
			->willReturn('fileKey');
		$this->utilMock->expects($this->once())
			->method('getOwner')
			->with('path')
			->willReturn('owner');
		$this->keyManagerMock->expects($this->exactly(3))
			->method('getPublicKey')
			->willReturnCallback(function ($uid): string {
				if ($uid === 'missing') {
					throw new PublicKeyMissingException($uid);
				}
				return $uid . '-public-key';
			});
		$this->keyManagerMock->expects($this->once())
			->method('addSystemKeys')
			->with($accessList, $publicKeys, 'owner')
			->willReturn($publicKeys);
		$this->cryptMock->expects($this->once())
			->method('multiKeyEncrypt')
			->with('fileKey', $publicKeys)
			->willReturn($shareKeys);
		$this->keyManagerMock->expects($this->once())
			->method('deleteAllFileKeys')
			->with('path')
			->willReturn(true);
		$this->keyManagerMock->expects($this->exactly(2))
			->method('setShareKey')
			->willReturnCallback(function ($path, $uid, $key) use ($shareKeys): bool {
				$this->assertSame('path', $path);
				$this->assertSame($shareKeys[$uid], $key);
				return true;
			});

		$this->assertTrue($this->instance->update('path', 'ignored', $accessList));
	}

	public function testUpdateDeleteFailureAbortsBeforeWritingReplacementKeys(): void {
		$accessList = ['users' => ['owner'], 'public' => false];
		$publicKeys = ['owner' => 'owner-public-key'];

		$this->keyManagerMock->expects($this->once())
			->method('getFileKey')
			->with('path', null)
			->willReturn('fileKey');
		$this->utilMock->expects($this->once())
			->method('getOwner')
			->with('path')
			->willReturn('owner');
		$this->keyManagerMock->expects($this->once())
			->method('getPublicKey')
			->with('owner')
			->willReturn('owner-public-key');
		$this->keyManagerMock->expects($this->once())
			->method('addSystemKeys')
			->willReturn($publicKeys);
		$this->cryptMock->expects($this->once())
			->method('multiKeyEncrypt')
			->with('fileKey', $publicKeys)
			->willReturn(['owner' => 'owner-share-key']);
		$this->keyManagerMock->expects($this->once())
			->method('deleteAllFileKeys')
			->with('path')
			->willReturn(false);
		$this->keyManagerMock->expects($this->never())->method('setShareKey');

		$this->expectException(MultiKeyEncryptException::class);
		$this->expectExceptionMessage('Could not remove existing encryption keys');
		$this->instance->update('path', 'ignored', $accessList);
	}

	public function testUpdateReplacementWriteFailureReportsFailedRecipient(): void {
		$accessList = ['users' => ['owner', 'recipient'], 'public' => false];
		$publicKeys = ['owner' => 'owner-public-key', 'recipient' => 'recipient-public-key'];

		$this->keyManagerMock->expects($this->once())
			->method('getFileKey')
			->with('path', null)
			->willReturn('fileKey');
		$this->utilMock->expects($this->once())
			->method('getOwner')
			->with('path')
			->willReturn('owner');
		$this->keyManagerMock->expects($this->exactly(2))
			->method('getPublicKey')
			->willReturnMap([
				['owner', 'owner-public-key'],
				['recipient', 'recipient-public-key'],
			]);
		$this->keyManagerMock->expects($this->once())
			->method('addSystemKeys')
			->willReturn($publicKeys);
		$this->cryptMock->expects($this->once())
			->method('multiKeyEncrypt')
			->with('fileKey', $publicKeys)
			->willReturn([
				'owner' => 'owner-share-key',
				'recipient' => 'recipient-share-key',
			]);
		$this->keyManagerMock->expects($this->once())
			->method('deleteAllFileKeys')
			->with('path')
			->willReturn(true);
		$this->keyManagerMock->expects($this->exactly(2))
			->method('setShareKey')
			->willReturnCallback(function ($path, $uid, $key): bool {
				$this->assertSame('path', $path);
				$this->assertSame($uid . '-share-key', $key);
				return $uid !== 'recipient';
			});

		$this->expectException(MultiKeyEncryptException::class);
		$this->expectExceptionMessage('recipients: recipient');
		$this->instance->update(
			'path',
			'ignored',
			['users' => ['owner', 'recipient'], 'public' => false],
		);
	}

	/**
	 * by default the encryption module should encrypt regular files, files in
	 * files_versions and files in files_trashbin
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestShouldEncrypt')]
	public function testShouldEncrypt($path, $shouldEncryptHomeStorage, $isHomeStorage, $expected): void {
		$this->utilMock->expects($this->once())->method('shouldEncryptHomeStorage')
			->willReturn($shouldEncryptHomeStorage);

		if ($shouldEncryptHomeStorage === false) {
			$this->storageMock->expects($this->once())->method('instanceOfStorage')
				->with('\OCP\Files\IHomeStorage')->willReturn($isHomeStorage);
			$this->utilMock->expects($this->once())->method('getStorage')->with($path)
				->willReturn($this->storageMock);
		}

		$this->assertSame($expected,
			$this->instance->shouldEncrypt($path)
		);
	}

	public static function dataTestShouldEncrypt(): array {
		return [
			['/user1/files/foo.txt', true, true, true],
			['/user1/files_versions/foo.txt', true, true, true],
			['/user1/files_trashbin/foo.txt', true, true, true],
			['/user1/some_folder/foo.txt', true, true, false],
			['/user1/foo.txt', true, true, false],
			['/user1/files', true, true, false],
			['/user1/files_trashbin', true, true, false],
			['/user1/files_versions', true, true, false],
			// test if shouldEncryptHomeStorage is set to false
			['/user1/files/foo.txt', false, true, false],
			['/user1/files_versions/foo.txt', false, false, true],
		];
	}

	public function testDecrypt(): void {
		$this->expectException(DecryptionFailedException::class);
		$this->expectExceptionMessage('Cannot decrypt this file, probably this is a shared file. Please ask the file owner to reshare the file with you.');

		$this->instance->decrypt('abc');
	}

	public function testPrepareDecryptAll(): void {
		/** @var \Symfony\Component\Console\Input\InputInterface $input */
		$input = $this->createMock(InputInterface::class);
		/** @var \Symfony\Component\Console\Output\OutputInterface $output */
		$output = $this->createMock(OutputInterface::class);

		$this->decryptAllMock->expects($this->once())->method('prepare')
			->with($input, $output, 'user');

		$this->instance->prepareDecryptAll($input, $output, 'user');
	}

	public function testEncryptUsesConsecutivePositionsForMultipleBlocks(): void {
		$blockSize = $this->instance->getUnencryptedBlockSize(true);
		$this->invokePrivate($this->instance, 'fileKey', ['file-key']);
		$this->invokePrivate($this->instance, 'version', [2]);

		$encryptedBlocks = [];
		$this->cryptMock->expects($this->exactly(2))
			->method('symmetricEncryptFileContent')
			->willReturnCallback(function ($data, $fileKey, $version, $position) use (&$encryptedBlocks): string {
				$encryptedBlocks[] = [$data, $position];
				return 'encrypted-' . $position;
			});

		$result = $this->instance->encrypt(str_repeat('a', $blockSize * 2), '4');

		$this->assertSame([
			[str_repeat('a', $blockSize), '4'],
			[str_repeat('a', $blockSize), '5'],
		], $encryptedBlocks);
		$this->assertSame('encrypted-4encrypted-5', $result);
	}

	public static function dataEncryptCompleteBlocksWithEndSuffix(): array {
		return [
			'one block' => [1, '9end', ['9']],
			'two blocks' => [2, '7end', ['7', '8']],
		];
	}

	/**
	 * The stream wrapper only expects the `end` suffix on a final incomplete block
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataEncryptCompleteBlocksWithEndSuffix')]
	public function testEncryptNeverMarksCompleteBlocksAsEnd(int $blocks, string $position, array $expectedPositions): void {
		$blockSize = $this->instance->getUnencryptedBlockSize(true);
		$this->invokePrivate($this->instance, 'fileKey', ['file-key']);
		$this->invokePrivate($this->instance, 'version', [2]);

		$positions = [];
		$this->cryptMock->expects($this->exactly($blocks))
			->method('symmetricEncryptFileContent')
			->willReturnCallback(function ($data, $fileKey, $version, $position) use (&$positions): string {
				$positions[] = $position;
				return 'encrypted-' . $position;
			});

		$result = $this->instance->encrypt(str_repeat('b', $blockSize * $blocks), $position);

		$this->assertSame($expectedPositions, $positions);
		$this->assertSame(implode('', array_map(static fn (string $position): string => 'encrypted-' . $position, $expectedPositions)), $result);
	}

	public function testEncryptLeavesTrailingPartialBlockToEnd(): void {
		$blockSize = $this->instance->getUnencryptedBlockSize(true);
		$this->keyManagerMock->method('getFileKey')->willReturn('file-key');
		$this->keyManagerMock->method('addSystemKeys')->willReturnArgument(1);
		$this->instance->begin('/foo/bar', 'user1', 'w', [], ['users' => []]);

		$encryptedBlocks = [];
		$this->cryptMock->expects($this->exactly(2))
			->method('symmetricEncryptFileContent')
			->willReturnCallback(function ($data, $fileKey, $version, $position) use (&$encryptedBlocks): string {
				$encryptedBlocks[] = [$data, $position];
				return 'encrypted-' . $position;
			});

		$this->assertSame('encrypted-7', $this->instance->encrypt(str_repeat('c', $blockSize) . 'tail', '7end'));
		$this->assertSame('encrypted-8end', $this->instance->end('/foo/bar', '8end'));
		$this->assertSame([
			[str_repeat('c', $blockSize), '7'],
			['tail', '8end'],
		], $encryptedBlocks);
	}
}
