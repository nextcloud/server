<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Command\User;

use OC\Core\Command\Base;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\UserUpdatedEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\NotFoundException;
use OCP\IAvatarManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\User\Backend\IGetDisplayNameBackend;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SyncAccountDataCommand extends Base {
	public function __construct(
		protected IUserManager $userManager,
		protected IAccountManager $accountManager,
		protected IAvatarManager $avatarManager,
		protected IEventDispatcher $eventDispatcher,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure() {
		$this
			->setName('user:sync-account-data')
			->setDescription('sync user backend data to accounts table for configured users')
			->addOption(
				'limit',
				'l',
				InputOption::VALUE_OPTIONAL,
				'Number of users to retrieve',
				'500'
			)->addOption(
				'offset',
				'o',
				InputOption::VALUE_OPTIONAL,
				'Offset for retrieving users',
				'0'
			);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$users = $this->userManager->searchDisplayName('', (int)$input->getOption('limit'), (int)$input->getOption('offset'));

		foreach ($users as $user) {
			$this->updateUserAccount($user, $output);
		}
		return 0;
	}

	private function updateUserAccount(IUser $user, OutputInterface $output): void {
		$updated = false;
		if ($user->getBackend() instanceof IGetDisplayNameBackend) {
			$listener = static function (UserUpdatedEvent $event) use ($user, &$updated): void {
				$updated = $updated || $event->getUser()->getUID() === $user->getUID();
			};
			$this->eventDispatcher->addListener(UserUpdatedEvent::class, $listener);
			try {
				// The account carries the display name of the backend, updateAccount() only writes when it differs
				$this->accountManager->updateAccount($this->accountManager->getAccount($user));
			} finally {
				$this->eventDispatcher->removeListener(UserUpdatedEvent::class, $listener);
			}
		}

		if ($updated) {
			$output->writeln($user->getUID() . ' - account data updated');
			$this->resetGeneratedAvatar($user);
		} else {
			$output->writeln($user->getUID() . ' - nothing to update');
		}
	}

	/**
	 * Generated avatars show the initials of the display name, uploaded ones are kept.
	 */
	private function resetGeneratedAvatar(IUser $user): void {
		try {
			$this->avatarManager->getAvatar($user->getUID())
				->userChanged('displayName', null, $user->getDisplayName());
		} catch (NotFoundException) {
			// no avatar to reset
		}
	}
}
