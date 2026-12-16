<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Preview;

use Icewind\Streams\CallbackWrapper;
use OC\Preview\Imaginary;
use OCP\Files\File;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\StreamInterface;
use Test\TestCase;

class ImaginaryTest extends TestCase {
	private IClient $client;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->overwriteSystemConfig('preview_imaginary_url', 'http://imaginary');
		$this->client = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);
		$this->overwriteService(IClientService::class, $clientService);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->restoreService(IClientService::class);
		parent::tearDown();
	}

	private function getJpeg(?int $orientation, bool $large = false): string {
		$image = imagecreatetruecolor($large ? 600 : 40, $large ? 600 : 30);
		if ($large) {
			// Noise does not compress, the image data gets larger than the part read for the orientation
			for ($x = 0; $x < 600; $x++) {
				for ($y = 0; $y < 600; $y++) {
					imagesetpixel($image, $x, $y, mt_rand(0, 0xffffff));
				}
			}
		}
		ob_start();
		imagejpeg($image, null, 100);
		$jpeg = ob_get_clean();

		$segments = '';
		if ($orientation !== null) {
			// EXIF segment with only the orientation, padded to be larger than a single stream read
			$tiff = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0) . str_repeat("\0", 16 * 1024);
			$segments .= "\xFF\xE1" . pack('n', 2 + 6 + strlen($tiff)) . "Exif\0\0" . $tiff;
		}
		return substr($jpeg, 0, 2) . $segments . substr($jpeg, 2);
	}

	/**
	 * Requests a preview and returns the operations sent to Imaginary.
	 */
	private function getOperations(string $content, string $mimeType, int $maxX, int $maxY, bool $crop = false): array {
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(strlen($content));
		$file->method('getMimeType')->willReturn($mimeType);
		$file->method('fopen')->willReturnCallback(function () use ($content) {
			$stream = fopen('php://memory', 'r+');
			fwrite($stream, $content);
			rewind($stream);
			return CallbackWrapper::wrap($stream);
		});

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getHeader')->willReturn('');
		$responseBody = fopen('php://memory', 'r+');
		fwrite($responseBody, $this->getJpeg(null));
		rewind($responseBody);
		$response->method('getBody')->willReturn($responseBody);

		$operations = [];
		$this->client->expects($this->once())
			->method('post')
			->willReturnCallback(function (string $url, array $options) use ($content, $response, &$operations): IResponse {
				$operations = json_decode($options['query']['operations'], true);

				// Read from the start, like the HTTP client does
				$body = $options['body'];
				$this->assertSame($content, $body instanceof StreamInterface ? (string)$body : stream_get_contents($body, -1, 0));
				return $response;
			});

		$preview = (new Imaginary([]))->getCroppedThumbnail($file, $maxX, $maxY, $crop);
		$this->assertNotNull($preview);
		return $operations;
	}

	#[TestWith([null, false, false])]
	#[TestWith([1, false, false])]
	#[TestWith([6, true, false])]
	#[TestWith([null, false, true])]
	#[TestWith([6, true, true])]
	public function testAutorotateOnlyWhenNeeded(?int $orientation, bool $expectAutorotate, bool $large): void {
		$operations = $this->getOperations($this->getJpeg($orientation, $large), 'image/jpeg', 4096, 4096);

		$this->assertSame($expectAutorotate ? ['autorotate', 'fit'] : ['fit'], array_column($operations, 'operation'));
	}

	#[TestWith(['image/jpeg', 'jpeg'])]
	#[TestWith(['image/tiff', 'jpeg'])]
	#[TestWith(['image/png', 'png'])]
	public function testShrinkBeforeRotatingSmallPreview(string $mimeType, string $type): void {
		$operations = $this->getOperations($this->getJpeg(6), $mimeType, 2048, 1024);

		$this->assertSame([
			[
				'operation' => 'fit',
				'params' => [
					'width' => 2048,
					'height' => 2048,
					'stripmeta' => 'false',
					'type' => $type,
					'norotation' => 'true',
					'quality' => '100',
				],
			],
			[
				'operation' => 'autorotate',
			],
			[
				'operation' => 'fit',
				'params' => [
					'width' => 2048,
					'height' => 1024,
					'stripmeta' => 'true',
					'type' => $type,
					'norotation' => 'true',
					'quality' => '80',
				],
			],
		], $operations);
	}

	#[TestWith(['image/jpeg', 6, 2049, false, ['autorotate', 'fit']])]
	#[TestWith(['image/tiff', 6, 4096, false, ['autorotate', 'fit']])]
	#[TestWith(['image/jpeg', 6, 256, true, ['autorotate', 'smartcrop']])]
	#[TestWith(['image/jpeg', 1, 256, true, ['smartcrop']])]
	#[TestWith(['image/jpeg', 1, 256, false, ['fit']])]
	#[TestWith(['image/heic', 6, 256, false, ['fit']])]
	#[TestWith(['image/heic', 6, 256, true, ['smartcrop']])]
	#[TestWith(['image/heif', 6, 4096, false, ['fit']])]
	#[TestWith(['image/heif', 6, 256, false, ['fit']])]
	#[TestWith(['image/gif', 1, 4096, false, ['fit']])]
	#[TestWith(['image/gif', 1, 256, true, ['smartcrop']])]
	public function testNoShrinkBeforeRotating(string $mimeType, int $orientation, int $size, bool $crop, array $expected): void {
		$operations = $this->getOperations($this->getJpeg($orientation), $mimeType, $size, $size, $crop);

		$this->assertSame($expected, array_column($operations, 'operation'));
	}
}
