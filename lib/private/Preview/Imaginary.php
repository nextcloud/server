<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Preview;

use OC\StreamImage;
use OCP\Files\File;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IImage;
use OCP\Image;
use OCP\Server;
use Psr\Log\LoggerInterface;

class Imaginary extends ProviderV2 {
	// Covers the EXIF segment at the start of a JPEG
	private const EXIF_HEAD_SIZE = 256 * 1024;

	// Largest preview size for which shrinking before rotating pays off
	private const SHRINK_FIRST_MAX_SIZE = 2048;

	private readonly IConfig $config;
	private readonly IClientService $service;
	private readonly LoggerInterface $logger;

	public function __construct(array $config) {
		parent::__construct($config);

		$this->config = Server::get(IConfig::class);
		$this->service = Server::get(IClientService::class);
		$this->logger = Server::get(LoggerInterface::class);
	}

	#[\Override]
	public function getMimeType(): string {
		return self::supportedMimeTypes();
	}

	public static function supportedMimeTypes(): string {
		return '/(image\/(bmp|x-bitmap|png|jpeg|gif|heic|heif|svg\+xml|tiff|webp)|application\/illustrator)/';
	}

	public function getCroppedThumbnail(File $file, int $maxX, int $maxY, bool $crop): ?IImage {
		$maxSizeForImages = $this->config->getSystemValueInt('preview_max_filesize_image', 50);
		$fileSize = $file->getSize();

		if ($maxSizeForImages !== -1 && $fileSize > $maxSizeForImages * 1024 * 1024) {
			return null;
		}

		$imaginaryUrl = $this->config->getSystemValueString('preview_imaginary_url', 'invalid');
		if ($imaginaryUrl === 'invalid') {
			$this->logger->error('Imaginary preview provider is enabled, but no url is configured. Please provide the url of your imaginary server to the \'preview_imaginary_url\' config variable.');
			return null;
		}
		$imaginaryUrl = rtrim($imaginaryUrl, '/');

		$sourceMimeType = $file->getMimeType();
		[$convert, $autorotate, $mimeType] = match ($sourceMimeType) {
			// Autorotate fails on HEIF files, which are decoded upright
			'image/heic', 'image/heif' => [false, false, 'jpeg'],
			// Autorotate fails on GIF files, which hold no orientation
			'image/gif' => [false, false, 'png'],
			'image/png' => [false, true, 'png'],
			'image/svg+xml', 'application/pdf', 'application/illustrator' => [true, false, 'png'],
			default => [false, true, 'jpeg'],
		};

		if ($this->config->getSystemValueString('preview_format', 'jpeg') === 'webp') {
			$mimeType = 'webp';
		}

		if ($autorotate && $sourceMimeType === 'image/jpeg') {
			// Each pipeline operation re-encodes the full image, only rotate when needed
			$autorotate = $this->needsRotation($file);
		}

		$operations = [];
		if ($convert) {
			$operations[] = [
				'operation' => 'convert',
				'params' => [
					'type' => $mimeType,
				],
			];
		} elseif ($autorotate) {
			$box = max($maxX, $maxY);
			if (!$crop && $box <= self::SHRINK_FIRST_MAX_SIZE) {
				// Rotate a small image instead of the original. The box is square as the image is
				// not rotated yet, and the metadata is kept as it holds the orientation.
				$operations[] = [
					'operation' => 'fit',
					'params' => [
						'width' => $box,
						'height' => $box,
						'stripmeta' => 'false',
						'type' => $mimeType,
						'norotation' => 'true',
						'quality' => '100',
					],
				];
			}

			$operations[] = [
				'operation' => 'autorotate',
			];
		}

		$quality = match ($mimeType) {
			'webp' => $this->config->getAppValue('preview', 'webp_quality', '80'),
			default => $this->config->getAppValue('preview', 'jpeg_quality', '80'),
		};

		$operations[] = [
			'operation' => $crop ? 'smartcrop' : 'fit',
			'params' => [
				'width' => $maxX,
				'height' => $maxY,
				'stripmeta' => 'true',
				'type' => $mimeType,
				'norotation' => 'true',
				'quality' => $quality,
			],
		];

		$operationsJson = json_encode($operations);
		if ($operationsJson === false) {
			$this->logger->error('Failed to encode Imaginary preview operations.');
			return null;
		}

		// Open the source stream as late as possible so earlier failures do not leak it.
		$stream = $file->fopen('r');
		if (!is_resource($stream)) {
			return null;
		}
		if (feof($stream)) {
			fclose($stream);
			return null;
		}

		try {
			$response = $this->service->newClient()->post(
				$imaginaryUrl . '/pipeline',
				[
					'query' => [
						'operations' => $operationsJson,
						'key' => $this->config->getSystemValueString('preview_imaginary_key', ''),
					],
					'stream' => true,
					'headers' => [
						'Content-Type' => $sourceMimeType,
					],
					'body' => $stream,
					'nextcloud' => ['allow_local_address' => true],
					'timeout' => 120,
					'connect_timeout' => 3,
				],
			);
		} catch (\Throwable $e) {
			$this->logger->info('Imaginary preview generation failed: ' . $e->getMessage(), [
				'exception' => $e,
			]);
			return null;
		} finally {
			fclose($stream);
		}

		$statusCode = $response->getStatusCode();
		if ($statusCode !== 200) {
			$this->logger->info('Imaginary preview generation failed: ' . $this->getErrorMessage($response));
			return null;
		}

		// Imaginary only sends these headers when configured with -return-size.
		$imageWidth = $response->getHeader('Image-Width');
		$imageHeight = $response->getHeader('Image-Height');
		$body = $response->getBody();

		if ($imageWidth && $imageHeight && is_resource($body)) {
			return new StreamImage(
				$body,
				$response->getHeader('Content-Type'),
				(int)$imageWidth,
				(int)$imageHeight,
			);
		}

		$image = new Image();
		if (is_resource($body)) {
			// The response body is streamed; decode it before releasing the handle.
			try {
				$imageData = stream_get_contents($body);
			} finally {
				if (is_resource($body)) {
					fclose($body);
				}
			}
			if ($imageData === false) {
				return null;
			}
			$image->loadFromData($imageData);
		} elseif (is_string($body)) {
			$image->loadFromData($body);
		} else {
			return null;
		}

		return $image->valid() ? $image : null;
	}

	private function getErrorMessage(IResponse $response): string {
		$body = $response->getBody();
		if (is_resource($body)) {
			$bodyStream = $body;
			try {
				$body = stream_get_contents($bodyStream);
			} finally {
				if (is_resource($bodyStream)) {
					fclose($bodyStream);
				}
			}
		}

		if (is_string($body)) {
			$error = json_decode($body, true);
			if (is_array($error) && is_string($error['message'] ?? null)) {
				return $error['message'];
			}
		}

		return 'HTTP status ' . $response->getStatusCode();
	}

	private function needsRotation(File $file): bool {
		if (!is_callable('exif_read_data')) {
			return true;
		}

		// Read separately so the stream sent to Imaginary starts at the beginning of the file.
		$stream = $file->fopen('r');
		if (!is_resource($stream)) {
			return true;
		}

		try {
			$head = stream_get_contents($stream, self::EXIF_HEAD_SIZE);
		} finally {
			fclose($stream);
		}

		if ($head === false) {
			return true;
		}

		$exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($head), 'IFD0');
		return $exif !== false && isset($exif['Orientation']) && (int)$exif['Orientation'] !== 1;
	}

	#[\Override]
	public function getThumbnail(File $file, int $maxX, int $maxY): ?IImage {
		return $this->getCroppedThumbnail($file, $maxX, $maxY, false);
	}
}
