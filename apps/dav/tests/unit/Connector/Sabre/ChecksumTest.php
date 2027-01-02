<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre;

use OCA\DAV\Connector\Sabre\Checksum;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\Exception\BadRequest;
use Test\TestCase;

class ChecksumTest extends TestCase {
	public static function algorithmCaseProvider(): array {
		return [
			'lowercase sha1' => ['sha1', 'SHA1'],
			'uppercase md5' => ['MD5', 'MD5'],
			'mixed case sha256' => ['sHa256', 'SHA256'],
			'lowercase sha3-256' => ['sha3-256', 'SHA3-256'],
			'lowercase adler32' => ['adler32', 'ADLER32'],
		];
	}

	#[DataProvider('algorithmCaseProvider')]
	public function testParseNormalizesAlgorithmCase(string $algorithm, string $expected): void {
		$this->assertSame([$expected, '0123456789abcdef'], Checksum::parse($algorithm . ':0123456789abcdef'));
	}

	public function testParseRejectsUnknownAlgorithm(): void {
		$this->expectException(BadRequest::class);
		$this->expectExceptionMessage('Unsupported checksum algorithm "notahash"');
		Checksum::parse('notahash:0123456789abcdef');
	}

	public static function malformedChecksumProvider(): array {
		return [
			'no separator' => ['md5'],
			'empty algorithm' => [':0123456789abcdef'],
			'empty hash' => ['md5:'],
			'empty value' => [''],
			'whitespace inside hash' => ['md5:0123 4567'],
		];
	}

	#[DataProvider('malformedChecksumProvider')]
	public function testParseRejectsMalformedChecksum(string $checksum): void {
		$this->expectException(BadRequest::class);
		$this->expectExceptionMessage('Invalid checksum');
		Checksum::parse($checksum);
	}

	public function testNormalizeAlgorithmRejectsUnknownAlgorithm(): void {
		$this->expectException(BadRequest::class);
		$this->expectExceptionMessage('Unsupported checksum algorithm "notahash"');
		Checksum::normalizeAlgorithm('notahash');
	}

	public function testNormalizeHeader(): void {
		$this->assertSame(
			'MD5:0123456789abcdef SHA1:fedcba9876543210',
			Checksum::normalizeHeader(" md5:0123456789abcdef   sha1:fedcba9876543210 ")
		);
	}

	public function testNormalizeHeaderRejectsEmptyHeader(): void {
		$this->expectException(BadRequest::class);
		$this->expectExceptionMessage('No checksum provided.');
		Checksum::normalizeHeader('   ');
	}

	public function testNormalizeHeaderRejectsUnknownAlgorithm(): void {
		$this->expectException(BadRequest::class);
		$this->expectExceptionMessage('Unsupported checksum algorithm "notahash"');
		Checksum::normalizeHeader('md5:0123456789abcdef notahash:fedcba9876543210');
	}
}
