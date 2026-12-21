<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Micke Nordin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Share\Events;

use OCP\EventDispatcher\Event;
use OCP\Share\IShare;

/**
 * The group provider must confirm the grant on every token exchange and access.
 * @since 36.0.0
 */
final class FederatedGroupShareAccessEvent extends Event {
	private bool $authorized = false;

	/** @since 36.0.0 */
	public function __construct(
		public readonly IShare $share,
		#[\SensitiveParameter] private readonly ?string $refreshToken,
	) {
		parent::__construct();
	}

	/** @since 36.0.0 */
	public function authorize(#[\SensitiveParameter] string $secret): void {
		$this->authorized = $secret !== '' && ($this->refreshToken === null || hash_equals($secret, $this->refreshToken));
	}

	/** @since 36.0.0 */
	public function isAuthorized(): bool {
		return $this->authorized;
	}
}
