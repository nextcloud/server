<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\ObjectStore;

use Aws\Command;
use Aws\MockHandler;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use OC\Files\ObjectStore\S3;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class S3MultipartAbortTest extends TestCase {
	public static function dataAbortErrors(): array {
		return [
			'already aborted or completed' => ['NoSuchUpload', false],
			'permissions error' => ['AccessDenied', true],
		];
	}

	#[DataProvider(methodName: 'dataAbortErrors')]
	public function testAbortHandlesOnlyMissingUpload(string $code, bool $failure): void {
		$command = new Command('AbortMultipartUpload');
		$error = new S3Exception($code, $command, ['code' => $code]);
		$handler = new MockHandler([$error]);
		$connection = new S3Client([
			'region' => 'us-east-1',
			'version' => 'latest',
			'credentials' => false,
			'handler' => $handler,
		]);
		$storage = $this->getMockBuilder(S3::class)
			->setConstructorArgs([['bucket' => 'test-bucket']])
			->onlyMethods(['getConnection'])
			->getMock();
		$storage->expects($this->once())->method('getConnection')->willReturn($connection);

		if ($failure) {
			$this->expectExceptionObject($error);
		}
		$storage->abortMultipartUpload('urn:oid:42', 'upload-token');
		$this->assertSame('upload-token', $handler->getLastCommand()['UploadId']);
	}
}
