<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Connector\Sabre\Exception;

use Sabre\DAV\Exception\ServiceUnavailable;

/**
 * A storage that cannot be reached right now, e.g. a federated share whose
 * owner is gone or an external storage that is down.
 *
 * Desktop clients take a 503 for maintenance mode, and abort their whole
 * sync run, unless the body contains this exact message: it must stay
 * untranslated.
 */
class StorageNotAvailable extends ServiceUnavailable {
	public const MESSAGE = 'Storage is temporarily not available';

	public function __construct(string $detail = '', ?\Throwable $previous = null) {
		parent::__construct($detail === '' ? self::MESSAGE : self::MESSAGE . ': ' . $detail, 0, $previous);
	}
}
