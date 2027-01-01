<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Preview;

use OC\Archive\ZIP;
use OCP\Files\File;
use OCP\IConfig;
use OCP\IImage;
use OCP\Image;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Extracts a preview from files that embed them in an ZIP archive
 */
abstract class Bundled extends ProviderV2 {
	protected function extractThumbnail(File $file, string $path): ?IImage {
		if ($file->getSize() === 0) {
			return null;
		}

		$previewMaxFilesize = Server::get(IConfig::class)->getSystemValueInt('preview_max_filesize_image', 50);
		if ($previewMaxFilesize < 0 || $previewMaxFilesize > 150) {
			$previewMaxFilesize = 150;
		}
		$maxBytes = $previewMaxFilesize * 1024 * 1024;

		$sourceTmp = $this->getLocalFile($file);
		if ($sourceTmp === false) {
			return null;
		}

		$targetTmp = $this->getTemporaryFile();
		if ($targetTmp === false) {
			return null;
		}

		try {
			$zip = new ZIP($sourceTmp);
			$entrySize = $zip->filesize($path);
			if ($entrySize === false || $entrySize === 0 || $entrySize > $maxBytes) {
				return null;
			}

			$src = $zip->getStream($path, 'r');
			$dst = fopen($targetTmp, 'wb');
			if (!is_resource($src) || $dst === false) {
				return null;
			}

			// The size in the zip header is not trusted, a crafted entry can expand beyond it.
			$copied = stream_copy_to_stream($src, $dst, $maxBytes + 1);
			fclose($dst);
			if ($copied === false || $copied === 0 || $copied > $maxBytes) {
				Server::get(LoggerInterface::class)->debug(
					'Unable to extract thumbnail - entry is empty or exceeds preview_max_filesize_image',
					['path' => $path]
				);
				return null;
			}

			$image = new Image();
			$image->loadFromFile($targetTmp);
			$image->fixOrientation();

			return $image;
		} catch (\Throwable $e) {
			Server::get(LoggerInterface::class)->debug(
				'Unable to extract thumbnail - exception while extracting',
				['message' => $e->getMessage(), 'path' => $path]
			);
			return null;
		} finally {
			$this->cleanTmpFiles();
		}
	}
}
