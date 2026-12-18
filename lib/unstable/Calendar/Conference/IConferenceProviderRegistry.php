<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\Conference;

use OCP\AppFramework\Attribute\Consumable;

/**
 * @experimental 36.0.0
 */
#[Consumable(since: '36.0.0')]
interface IConferenceProviderRegistry {
	/**
	 * @return array<non-empty-lowercase-string, IConferenceProvider> keyed by getId()
	 * @experimental 36.0.0
	 */
	public function getProviders(): array;

	/**
	 * @experimental 36.0.0
	 */
	public function getProvider(string $id): ?IConferenceProvider;
}
