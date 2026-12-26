<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Tests\Db;

use OCA\Files_Versions\Db\VersionEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class VersionEntityTest extends TestCase {
	public static function sizeProvider(): array {
		return [
			[0],
			[12345],
			[2147483647],
			[2147483648],
			[2684354560],
			[4294967296],
			[4294967297],
			[8589934592],
		];
	}

	#[DataProvider(methodName: 'sizeProvider')]
	public function testSetSizeKeepsExactValue(int|float $size): void {
		$entity = new VersionEntity();
		$entity->setSize($size);
		$this->assertEquals($size, $entity->getSize());
		$this->assertArrayHasKey('size', $entity->getUpdatedFields());
	}

	#[DataProvider(methodName: 'sizeProvider')]
	public function testFromRowKeepsExactValue(int|float $size): void {
		$entity = VersionEntity::fromRow([
			'id' => 1,
			'file_id' => 19314,
			'timestamp' => 1797363691,
			// bigint columns are hydrated as strings
			'size' => (string)$size,
			'mimetype' => 20,
		]);
		$this->assertEquals($size, $entity->getSize());
		$this->assertSame([], $entity->getUpdatedFields());
	}

	public function testSetSizeNullStaysNull(): void {
		$entity = new VersionEntity();
		$entity->setSize(null);
		$this->assertNull($entity->getSize());
	}

	public function testSetterPassesThroughOtherFields(): void {
		$entity = new VersionEntity();
		$entity->setFileId(19314);
		$this->assertSame(19314, $entity->getFileId());
		$this->assertArrayHasKey('fileId', $entity->getUpdatedFields());
	}
}
