<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Security\Bruteforce\Backend;

final class AttemptMetadata {
	/**
	 * Invalid metadata can be recorded but must not match an exact filter.
	 */
	public static function encode(array $metadata): ?string {
		$json = json_encode($metadata);
		if ($json === false) {
			return null;
		}

		// Keep short records compatible; never match long records by a shared prefix.
		return strlen($json) <= 255 ? $json : 'sha256:' . hash('sha256', $json);
	}
}
