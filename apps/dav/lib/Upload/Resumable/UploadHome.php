<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use Override;
use Sabre\DAV\Collection;
use Sabre\DAV\Exception\NotFound;

/**
 * The upload resources of one user or public share. Listing is not supported, upload resources are only reachable by their token.
 */
final class UploadHome extends Collection {
	/**
	 * @param string $userId Owner of the files the uploads are written to
	 * @param ?string $shareToken Token of the public share, null for the uploads of the user
	 */
	public function __construct(
		private readonly string $userId,
		private readonly ?string $shareToken,
		private readonly ResumableUploadService $resumableUploadService,
	) {
	}

	#[Override]
	public function getChild($name): UploadResource {
		$upload = $this->resumableUploadService->find($this->userId, $this->shareToken, $name);
		if (!$upload instanceof ResumableUpload) {
			throw new NotFound('Upload resource not found');
		}

		return new UploadResource($upload);
	}

	/**
	 * @return list<UploadResource>
	 */
	#[Override]
	public function getChildren(): array {
		return [];
	}

	#[Override]
	public function getName(): string {
		return $this->shareToken ?? $this->userId;
	}
}
