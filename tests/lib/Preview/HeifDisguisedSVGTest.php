<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Preview;

use OC\Preview\AVIFImagick;
use OC\Preview\HEIC;
use OC\Preview\Heif;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Test\TestCase;

/**
 * Ensure the HEIF based providers never let ImageMagick guess the format of a
 * file, as an SVG disguised as HEIC/AVIF would otherwise be rendered by the
 * SVG coder and could make ImageMagick access arbitrary (local) resources.
 */
#[RequiresPhpExtension('imagick')]
class HeifDisguisedSVGTest extends TestCase {
	public static function providerData(): array {
		return [
			'HEIC' => [HEIC::class, 'HEIC'],
			'AVIF' => [AVIFImagick::class, 'AVIF'],
		];
	}

	/**
	 * @param class-string<Heif> $providerClass
	 */
	#[DataProvider('providerData')]
	public function testDisguisedSvgIsRejected(string $providerClass, string $format): void {
		if (!in_array($format, \Imagick::queryFormats($format), true)) {
			$this->markTestSkipped('ImageMagick was built without ' . $format . '. Skipping tests');
		}

		$provider = new $providerClass();
		$path = \OC::$SERVERROOT . '/tests/data/testimage-disguised-svg.heic';

		// getThumbnail() swallows all exceptions and returns null,
		// but we want to know why the preview generation failed.
		$method = new \ReflectionMethod(Heif::class, 'getResizedPreview');

		try {
			$method->invoke($provider, $path, 1680, 1050);
			$this->fail('Expected ImagickException was not thrown.');
		} catch (\ImagickException $e) {
			// The exact message depends on the ImageMagick version, e.g.
			// "ImageTypeNotSupported …" or "image type not supported …"
			$this->assertMatchesRegularExpression('/image ?type ?not ?supported/i', $e->getMessage());
			// The file must never be handed to the SVG coder, which would try to load the referenced image
			$this->assertStringNotContainsString('secret.png', $e->getMessage());
		}
	}
}
