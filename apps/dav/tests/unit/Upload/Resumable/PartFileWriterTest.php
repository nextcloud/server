<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Upload\Resumable;

use OC\Files\Storage\Temporary;
use OCA\DAV\Upload\Resumable\PartFileWriter;
use OCP\Files\GenericFileException;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
final class PartFileWriterTest extends TestCase {
	/**
	 * @return resource
	 */
	private function getStream(string $content) {
		$stream = fopen('php://temp', 'r+');
		$this->assertNotFalse($stream);
		fwrite($stream, $content);
		rewind($stream);
		return $stream;
	}

	public function testWrite(): void {
		$storage = new Temporary([]);
		$writer = new PartFileWriter($storage, 'test.part');

		$writer->start();
		$this->assertTrue($storage->file_exists('test.part'));
		$this->assertEquals(0, $writer->getOffset());

		$this->assertEquals(3, $writer->append($this->getStream('abc'), null));
		$this->assertEquals(3, $writer->getOffset());

		$this->assertEquals(2, $writer->append($this->getStream('defgh'), 2));
		$this->assertEquals(5, $writer->getOffset());

		$writer->complete();
		$this->assertEquals([$storage, 'test.part'], $writer->getPartFile());
		$this->assertEquals('abcde', $storage->file_get_contents('test.part'));

		$writer->cancel();
		$this->assertFalse($storage->file_exists('test.part'));

		// Removing data that is gone already is not an error
		$writer->cancel();
	}

	public function testStartFails(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('touch')->willReturn(false);

		$this->expectException(GenericFileException::class);
		(new PartFileWriter($storage, 'test.part'))->start();
	}

	public function testGetOffsetWithoutPartFile(): void {
		$this->expectException(NotFoundException::class);
		(new PartFileWriter(new Temporary([]), 'test.part'))->getOffset();
	}

	public function testGetOffsetFails(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('file_exists')->willReturn(true);
		$storage->method('filesize')->willReturn(false);

		$this->expectException(GenericFileException::class);
		(new PartFileWriter($storage, 'test.part'))->getOffset();
	}

	public function testAppendFails(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('fopen')->willReturn(false);

		$this->expectException(GenericFileException::class);
		(new PartFileWriter($storage, 'test.part'))->append($this->getStream('abc'), null);
	}
}
