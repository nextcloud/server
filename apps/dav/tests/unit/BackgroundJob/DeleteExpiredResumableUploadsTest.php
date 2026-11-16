<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\BackgroundJob;

use OCA\DAV\BackgroundJob\DeleteExpiredResumableUploads;
use OCA\DAV\Upload\Resumable\ResumableUploadMapper;
use OCA\DAV\Upload\Resumable\ResumableUploadService;
use OCA\DAV\Upload\Resumable\ResumableUploadWriterFactory;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Storage\IStorage;
use OCP\Security\ISecureRandom;
use OCP\Server;
use OCP\Snowflake\ISnowflakeDecoder;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Test\TestCase;
use Test\Traits\UserTrait;

#[Group('DB')]
final class DeleteExpiredResumableUploadsTest extends TestCase {
	use UserTrait;

	private const string USER = 'delete-expired-resumable-uploads-user';

	/**
	 * Part files are not in the file cache, so they are looked up on their storage.
	 *
	 * @return array{IStorage, string}
	 */
	private function getPartStorage(string $path): array {
		$mount = Server::get(IMountManager::class)->find($path);
		$this->assertNotNull($mount);
		$storage = $mount->getStorage();
		$this->assertNotNull($storage);
		return [$storage, $mount->getInternalPath($path)];
	}

	private function partFileExists(string $path): bool {
		[$storage, $internalPath] = $this->getPartStorage($path);
		return $storage->file_exists($internalPath);
	}

	public function testRun(): void {
		$this->createUser(self::USER, '');
		self::loginAsUser(self::USER);
		Server::get(IRootFolder::class)->getUserFolder(self::USER);

		$mapper = Server::get(ResumableUploadMapper::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory
			->method('getTime')
			->willReturn(time() + ResumableUploadService::LIFETIME + 1);
		$service = new ResumableUploadService(
			$mapper,
			Server::get(ResumableUploadWriterFactory::class),
			Server::get(ISecureRandom::class),
			Server::get(ISnowflakeDecoder::class),
			$timeFactory,
			Server::get(LoggerInterface::class),
		);

		$upload = $service->create(self::USER, null, '/' . self::USER . '/files/test.txt', 'files/' . self::USER . '/test.txt');
		$this->assertNotNull($upload);

		self::invokePrivate(new DeleteExpiredResumableUploads($timeFactory, $service), 'run', [null]);

		$this->assertNull($mapper->findByToken(self::USER, null, $upload->token));
		$this->assertFalse($this->partFileExists($upload->partPath));
	}
}
