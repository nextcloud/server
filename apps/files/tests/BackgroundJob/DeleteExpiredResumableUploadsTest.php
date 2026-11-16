<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\BackgroundJob;

use OCA\Files\BackgroundJob\DeleteExpiredResumableUploads;
use OCA\Files\Db\ResumableUpload;
use OCA\Files\Db\ResumableUploadMapper;
use OCA\Files\Service\ResumableUploadService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Server;
use OCP\Snowflake\ISnowflakeDecoder;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
final class DeleteExpiredResumableUploadsTest extends TestCase {
	public function testRun(): void {
		$mapper = Server::get(ResumableUploadMapper::class);

		$upload = new ResumableUpload();
		$upload->userId = 'delete-expired-resumable-uploads-test';
		$upload->token = $this->getUniqueID('', 32);

		$path = tempnam(sys_get_temp_dir(), 'upload-');
		$this->assertNotFalse($path);
		$upload->path = $path;
		$mapper->insert($upload);

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory
			->method('getTime')
			->willReturn(time() + ResumableUploadService::LIFETIME + 1);
		$service = new ResumableUploadService($mapper, Server::get(ISnowflakeDecoder::class), $timeFactory);

		self::invokePrivate(new DeleteExpiredResumableUploads($timeFactory, $service), 'run', [null]);

		$this->assertNull($mapper->findByToken($upload->userId, $upload->token));
		$this->assertFileDoesNotExist($upload->path);
	}
}
