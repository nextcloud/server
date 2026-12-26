<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Preview;

use OC\Preview\HEIC;

/**
 * A JPEG uploaded under a HEIC name, as some clients do
 */
#[\PHPUnit\Framework\Attributes\Group('DB')]
class HEICJpegContentTest extends Provider {
	#[\Override]
	protected function setUp(): void {
		if (!in_array('HEIC', \Imagick::queryFormats('HEI*'))) {
			$this->markTestSkipped('ImageMagick is not HEIC aware. Skipping tests');
		}

		parent::setUp();

		$this->imgPath = $this->prepareTestFile('testimage-jpeg.heic', \OC::$SERVERROOT . '/tests/data/testimage.jpg');
		$this->width = 1680;
		$this->height = 1050;
		$this->provider = new HEIC;
	}
}
