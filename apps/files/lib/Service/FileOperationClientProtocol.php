<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use OCP\IRequest;

final class FileOperationClientProtocol {
	public const HISTORY_HEADER = 'X-NC-Operation-History';
	public const RECEIPT_HEADER = 'X-NC-Operation-Receipt';
	public const COMPACT_RECEIPT = 'compact-v1';

	public static function requestsCompactReceipt(IRequest $request): bool {
		return self::isNativeOcsClient($request) && !self::requestsFullHistory($request);
	}

	public static function isNativeOcsClient(IRequest $request): bool {
		return $request->getHeader(DavFileOperationQueue::VERSION_HEADER) === '1'
			&& $request->getHeader('X-NC-Operation-Client') === 'android';
	}

	public static function requestsFullHistory(IRequest $request): bool {
		return $request->getHeader(DavFileOperationQueue::VERSION_HEADER) === '1'
			&& $request->getHeader(self::HISTORY_HEADER) === 'full';
	}
}
