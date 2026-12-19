<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\AppFramework\Http;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;

/**
 * Response emitted by the brute force middleware when the maximum delay is
 * reached on an OCS controller. The OCS middleware wraps only this type so a
 * regular 429 (e.g. endpoint rate limiting) keeps its HTTP status and body.
 *
 * @template-extends DataResponse<Http::STATUS_*, array{message: string}, array<string, mixed>>
 */
class BruteForceMaxDelayResponse extends DataResponse {
	public function __construct(string $message) {
		parent::__construct(['message' => $message], Http::STATUS_TOO_MANY_REQUESTS);
	}
}
