<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Files\Cache\Wrapper;

use OC\Files\Cache\Propagator;
use OC\Files\Storage\Wrapper\Jail;
use Override;

class JailPropagator extends Propagator {
	// Sizes beyond PHP_INT_MAX arrive as float (exact up to 2^53) on 32-bit PHP.
	#[Override]
	public function propagateChange(string $internalPath, int $time, int|float $sizeDifference = 0): void {
		/** @var Jail $jail */
		$jail = $this->storage;
		[$storage, $sourceInternalPath] = $jail->resolvePath($internalPath);
		/** @psalm-suppress InvalidScalarArgument The implementation accepts float sizes on 32-bit PHP */
		$storage->getPropagator()->propagateChange($sourceInternalPath, $time, $sizeDifference);
	}
}
