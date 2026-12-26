<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Preview;

use OCP\Files\File;
use OCP\IImage;

class CDR extends Bundled {
	#[\Override]
	public function getMimeType(): string {
		return '/application\/coreldraw/';
	}

	#[\Override]
	public function getThumbnail(File $file, int $maxX, int $maxY): ?IImage {
		// Newer CorelDRAW files embed a PNG preview, older ones a BMP thumbnail
		foreach (['previews/thumbnail.png', 'metadata/thumbnails/thumbnail.bmp'] as $path) {
			$image = $this->extractThumbnail($file, $path);
			if ($image !== null && $image->valid()) {
				return $image;
			}
		}
		return null;
	}
}
