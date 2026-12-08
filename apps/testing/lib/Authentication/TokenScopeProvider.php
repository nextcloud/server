<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Testing\Authentication;

use OCP\Authentication\Token\ITokenScopeProvider;
use OCP\IL10N;

final class TokenScopeProvider implements ITokenScopeProvider {
	public function __construct(
		private readonly IL10N $l10n,
	) {
	}

	#[\Override]
	public function getScopes(): array {
		return [
			[
				'id' => 'admin',
				'name' => $this->l10n->t('Admin part of testing application'),
			],
		];
	}
}
