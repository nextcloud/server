<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\User_LDAP\Migration;

use OCP\AppFramework\Services\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

class RearrangeMarkRemnantsAsDisabled implements IRepairStep {
	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Replace the per-configuration "Disable users missing from LDAP" option with a single app-wide option';
	}

	#[\Override]
	public function run(IOutput $output): void {
		if ($this->appConfig->hasAppKey('backend_mark_remnants_as_disabled', null)) {
			return;
		}

		// if it was enabled for at least one configuration, use it as global configuration
		$legacyKeys = array_filter(
			$this->appConfig->getAppKeys(),
			static fn (string $key): bool => str_ends_with($key, 'ldap_mark_remnants_as_disabled'),
		);
		$newValue = false;
		foreach ($legacyKeys as $legacyKey) {
			$newValue = $newValue || $this->appConfig->getAppValueBool($legacyKey);
		}

		$this->appConfig->setAppValueBool('backend_mark_remnants_as_disabled', $newValue);
		if ($newValue) {
			$output->info('The option "Disable users missing from LDAP" is activated.');
		}

		foreach ($legacyKeys as $legacyKey) {
			$this->appConfig->deleteAppValue($legacyKey);
		}
	}
}
