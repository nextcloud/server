<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\User;

use DateTimeImmutable;
use DateTimeInterface;
use NCU\User\IAccount;
use NCU\User\IUserBackend;
use NCU\User\UserStatus;

final class Account implements IAccount {
	public function __construct(
		private readonly int $id,
		private readonly IUserBackend $backend,
		private string $identifier,
		private string $displayName,
		private string $hashedPassword,
		private readonly string $legacyUid,
		private UserStatus $status,
		private ?DateTimeImmutable $lastSeen,
	) {
	}

	public function getId(): int {
		return $this->id;
	}

	public function getBackend(): IUserBackend {
		return $this->backend;
	}

	public function getIdentifier(): string {
		return $this->identifier;
	}

	public function getDisplayName(): string {
		return $this->displayName;
	}

	public function getHashedPassword(): string {
		return $this->hashedPassword;
	}

	public function getLegacyUid(): string {
		return $this->legacyUid;
	}

	public function getStatus(): UserStatus {
		return $this->status;
	}

	public function getLastSeen(): ?DateTimeImmutable {
		return $this->lastSeen;
	}

	public function enable(): bool {
		if ($this->status === UserStatus::ENABLED) {
			return false;
		}
		$this->status = new (UserStatus::ENABLED)();
		return true;
	}

	public function disable(): bool {
		if ($this->status === UserStatus::DISABLED) {
			return false;
		}
		$this->status = new (UserStatus::DISABLED)();
		return true;
	}

	public function setDisplayName(string $displayName): bool {
		if ($this->displayName === $displayName) {
			return false;
		}
		$this->displayName = $displayName;
		return true;
	}

	public function setHashedPassword(string $hashedPassword): bool {
		if ($this->hashedPassword === $hashedPassword) {
			return false;
		}
		$this->hashedPassword = $hashedPassword;
		return true;
	}

	public function updateLastSeen(?DateTimeInterface $lastSeen = null): bool {
		if ($lastSeen === null) {
			$lastSeen = new DateTimeImmutable();
		}
		if ($this->lastSeen === $lastSeen) {
			return false;
		}
		$this->lastSeen = $lastSeen;
		return true;
	}
}
