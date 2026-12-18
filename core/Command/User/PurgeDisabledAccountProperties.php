<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Command\User;

use OC\Core\Command\Base;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\UserUpdatedEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\IUserManager;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Removes the stored values of account properties that are not listed in
 * the `profile_enabled_properties` system config.
 */
class PurgeDisabledAccountProperties extends Base {
	public function __construct(
		protected IUserManager $userManager,
		protected IAccountManager $accountManager,
		protected IEventDispatcher $eventDispatcher,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('user:profile:purge-disabled')
			->setDescription('Delete the stored values of all account properties not listed in profile_enabled_properties');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$disabled = $this->accountManager->getDisabledProperties();
		if ($disabled === []) {
			$output->writeln('No account properties are disabled, nothing to purge.');
			return self::SUCCESS;
		}
		$output->writeln('Purging disabled account properties: ' . implode(', ', $disabled));

		$updatedUids = [];
		$listener = static function (UserUpdatedEvent $event) use (&$updatedUids): void {
			$updatedUids[$event->getUser()->getUID()] = true;
		};

		$failed = 0;
		$this->eventDispatcher->addListener(UserUpdatedEvent::class, $listener);
		try {
			$this->userManager->callForAllUsers(function (IUser $user) use ($output, &$failed): void {
				try {
					// getAccount() returns disabled properties empty, updateAccount() writes
					// the account back when the stored data still holds a value for them
					$this->accountManager->updateAccount($this->accountManager->getAccount($user));
					if (!$this->accountManager->isPropertyEnabled(IAccountManager::COLLECTION_EMAIL)) {
						// The primary (notification) address is one of the additional addresses
						$user->setPrimaryEMailAddress('');
					}
				} catch (\InvalidArgumentException $e) {
					$failed++;
					$output->writeln('<error>' . $user->getUID() . ' - could not update account data: invalid ' . $e->getMessage() . '</error>');
				}
			});
		} finally {
			$this->eventDispatcher->removeListener(UserUpdatedEvent::class, $listener);
		}

		if ($output->isVerbose()) {
			foreach (array_keys($updatedUids) as $uid) {
				$output->writeln($uid . ' - purged');
			}
		}
		$output->writeln('Purged account data of ' . count($updatedUids) . ' user(s).');

		return $failed === 0 ? self::SUCCESS : self::FAILURE;
	}
}
