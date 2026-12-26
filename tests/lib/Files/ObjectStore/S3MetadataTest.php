<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Jack Arru
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\ObjectStore;

use GuzzleHttp\Psr7\Request;
use OC\Files\ObjectStore\S3;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class S3MetadataTest extends TestCase {
	public static function metadataValues(): array {
		return [
			'printable ASCII' => ['folder/report 01.pdf', false],
			'DEL' => ["folder/report\x7F.pdf", true],
			'control character' => ["folder/a\x01b", true],
			'line break' => ["folder/a\r\nb", true],
			'UTF-8' => ['folder/café.pdf', true],
		];
	}

	#[DataProvider('metadataValues')]
	public function testOriginalPathRoundTrip(string $path, bool $encoded): void {
		$store = new S3(['bucket' => 'example']);
		$metadata = self::invokePrivate($store, 'buildS3Metadata', [['original-path' => $path]]);
		$header = 'x-amz-meta-original-path';
		$request = new Request('PUT', 'https://example.invalid/', $metadata);

		$this->assertSame($encoded ? 'base64:' . base64_encode($path) : $path, $request->getHeaderLine($header));
		$this->assertSame(['original-path' => $path], self::invokePrivate($store, 'parseS3Metadata', [$metadata]));
	}
}
