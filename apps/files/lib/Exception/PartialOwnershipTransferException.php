<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Exception;

final class PartialOwnershipTransferException extends TransferOwnershipException {
	/** @param non-empty-list<string> $shareErrors */
	public function __construct(
		public readonly string $destinationPath,
		public readonly array $shareErrors,
	) {
		parent::__construct(sprintf(
			'Files were transferred to "%s", but some shares could not be restored: %s',
			$destinationPath,
			implode('; ', $shareErrors),
		));
	}
}
