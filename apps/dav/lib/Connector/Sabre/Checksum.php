<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Connector\Sabre;

use Sabre\DAV\Exception\BadRequest;

/**
 * Parses checksum strings in TYPE:CHECKSUM format and normalizes algorithm
 * names to their canonical uppercase form.
 */
final class Checksum {
	/**
	 * @return array{0: string, 1: string} canonical algorithm name and checksum
	 * @throws BadRequest if the checksum is malformed or uses an unknown algorithm
	 */
	public static function parse(string $checksum): array {
		$checksum = trim($checksum);
		if (preg_match('/\s/', $checksum) === 1) {
			throw new BadRequest('Invalid checksum "' . $checksum . '"');
		}

		$parts = explode(':', $checksum, 2);
		if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
			throw new BadRequest('Invalid checksum "' . $checksum . '"');
		}

		return [self::normalizeAlgorithm($parts[0]), $parts[1]];
	}

	/**
	 * @throws BadRequest if the algorithm is not supported
	 */
	public static function normalizeAlgorithm(string $algorithm): string {
		$algorithm = strtolower(trim($algorithm));
		if (!in_array($algorithm, hash_algos(), true)) {
			throw new BadRequest('Unsupported checksum algorithm "' . $algorithm . '"');
		}

		return strtoupper($algorithm);
	}

	/**
	 * Normalizes a whitespace-separated list of TYPE:CHECKSUM checksums.
	 *
	 * @throws BadRequest if any checksum is malformed or uses an unknown algorithm
	 */
	public static function normalizeHeader(string $header): string {
		$checksums = preg_split('/\s+/', trim($header), -1, PREG_SPLIT_NO_EMPTY);
		if ($checksums === false || $checksums === []) {
			throw new BadRequest('No checksum provided.');
		}

		$normalized = [];
		foreach ($checksums as $checksum) {
			[$algorithm, $hash] = self::parse($checksum);
			$normalized[] = $algorithm . ':' . $hash;
		}

		return implode(' ', $normalized);
	}
}
