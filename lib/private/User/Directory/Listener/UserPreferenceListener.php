<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User\Directory\Listener;

use NCU\User\Directory\AccountStatus;
use OC\User\Directory\DirectoryEntryRepository;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IDBConnection;
use OCP\User\Events\UserConfigChangedEvent;
use OCP\User\Events\UserConfigDeletedEvent;
use Override;

/**
 * Keeps the email and status columns of the user directory in sync with the
 * `settings/email` and `core/enabled` user preferences, which remain the source of truth
 *
 * @template-implements IEventListener<UserConfigChangedEvent|UserConfigDeletedEvent>
 */
class UserPreferenceListener implements IEventListener {
	private bool $tableExists = false;

	public function __construct(
		private readonly DirectoryEntryRepository $repository,
		private readonly IDBConnection $connection,
	) {
	}

	#[Override]
	public function handle(Event $event): void {
		if ($event instanceof UserConfigChangedEvent) {
			$this->handleChanged($event);
			return;
		}
		$this->handleDeleted($event);
	}

	private function handleChanged(UserConfigChangedEvent $event): void {
		$value = $this->toString($event->getValue());
		if ($this->isPreference($event->getAppId(), $event->getKey(), 'settings', 'email') && $this->tableExists()) {
			$this->repository->updateEmail($event->getUserId(), $value);
		} elseif ($this->isPreference($event->getAppId(), $event->getKey(), 'core', 'enabled') && $this->tableExists()) {
			$this->repository->updateStatus($event->getUserId(), DirectoryEntryRepository::statusFromPreference($value));
		}
	}

	private function handleDeleted(UserConfigDeletedEvent $event): void {
		if ($this->isPreference($event->getAppId(), $event->getKey(), 'settings', 'email') && $this->tableExists()) {
			$this->repository->updateEmail($event->getUserId(), null);
		}
		if ($this->isPreference($event->getAppId(), $event->getKey(), 'core', 'enabled') && $this->tableExists()) {
			$this->repository->updateStatus($event->getUserId(), AccountStatus::Enabled);
		}
	}

	/**
	 * Whether $app and $key, where null stands for any, include the preference $expectedApp/$expectedKey
	 */
	private function isPreference(?string $app, ?string $key, string $expectedApp, string $expectedKey): bool {
		return ($app ?? $expectedApp) === $expectedApp && ($key ?? $expectedKey) === $expectedKey;
	}

	/**
	 * Preferences can change during an upgrade, before the directory is created
	 */
	private function tableExists(): bool {
		return $this->tableExists = $this->tableExists || $this->connection->tableExists('user_directory');
	}

	private function toString(mixed $value): ?string {
		return is_scalar($value) ? (string)$value : null;
	}
}
