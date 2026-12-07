<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Preview;

use OC\Preview\Movie;
use OCP\Files\File;
use Test\TestCase;

class MovieSparseFileTest extends TestCase {
	public function testInvalid64BitAtomSizeClosesTheStream(): void {
		// An 'ftyp' atom, then an atom announcing a 64 bit size that is 0
		$content = pack('N', 8) . 'ftyp' . pack('N', 1) . 'mdat' . str_repeat("\0", 8);
		$content .= str_repeat("\0", 100 - strlen($content));
		$stream = fopen('php://temp', 'r+');
		fwrite($stream, $content);
		rewind($stream);

		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(strlen($content));
		$file->method('fopen')->willReturn($stream);

		$result = self::invokePrivate(new Movie(), 'getSparseFile', [$file, 10]);

		$this->assertFalse($result);
		$this->assertFalse(is_resource($stream));
	}
}
