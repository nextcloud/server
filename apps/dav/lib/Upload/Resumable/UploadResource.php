<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use Override;
use Sabre\DAV\Node;

/**
 * Upload resource of a resumable upload. All requests to it are handled by the ResumableUploadPlugin.
 */
final class UploadResource extends Node {
	public function __construct(
		public readonly ResumableUpload $upload,
	) {
	}

	#[Override]
	public function getName(): string {
		return $this->upload->token;
	}
}
