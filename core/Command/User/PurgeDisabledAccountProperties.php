<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Command\User;

use OC\Accounts\AccountManager;
use OC\KnownUser\KnownUserService;
use OCP\Accounts\IAccountManager;
use OCP\Console\Attribute\AsCommand;
use OCP\Console\ExitCode;
use OCP\Console\IOutput;
use OCP\Console\Verbosity;
use OCP\IUser;
use OCP\IUserManager;

/**
 * Removes the stored values of account properties that are not listed in
 * the `profile_enabled_properties` system config.
 */
#[AsCommand(
	name: 'user:profile:purge-disabled',
	description: 'Delete the stored values of all account properties not listed in profile_enabled_properties',
)]
class PurgeDisabledAccountProperties {
	public function __construct(
		private readonly IUserManager $userManager,
		private readonly AccountManager $accountManager,
		private readonly KnownUserService $knownUserService,
	) {
	}

	public function __invoke(IOutput $output): ExitCode {
		$disabled = $this->accountManager->getDisabledProperties();
		if ($disabled === []) {
			$output->writeln('No account properties are disabled, nothing to purge.');
			return ExitCode::Success;
		}
		$output->writeln('Purging disabled account properties: ' . implode(', ', $disabled));

		$purgeAdditionalEmails = in_array(IAccountManager::COLLECTION_EMAIL, $disabled, true);
		$purgePhone = in_array(IAccountManager::PROPERTY_PHONE, $disabled, true);

		$purged = 0;
		$this->userManager->callForAllUsers(function (IUser $user) use ($output, $purgeAdditionalEmails, $purgePhone, &$purged): void {
			if ($this->accountManager->purgeDisabledProperties($user)) {
				$purged++;
				$output->writeln($user->getUID() . ' - purged', Verbosity::Verbose);
			}
			if ($purgeAdditionalEmails) {
				// The primary (notification) address is one of the additional addresses
				$user->setPrimaryEMailAddress('');
			}
			if ($purgePhone) {
				// Users matched by their phone number may see fields with private scope
				$this->knownUserService->deleteByContactUserId($user->getUID());
			}
		});

		$output->writeln('Purged account data of ' . $purged . ' user(s).');

		return ExitCode::Success;
	}
}
