<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User\Directory;

use NCU\User\Directory\IDirectoryEntry;
use OCP\AppFramework\ORM\Attribute\Column;
use OCP\AppFramework\ORM\Attribute\Entity;
use OCP\AppFramework\ORM\Attribute\Id;
use OCP\DB\Schema\ColumnType;
use OCP\Snowflake\ISnowflakeGenerator;
use Override;

#[Entity(name: 'user_directory')]
final class DirectoryEntry implements IDirectoryEntry {
	#[Id(generatorClass: ISnowflakeGenerator::class)]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?string $id = null;

	#[Column(name: 'uid', type: ColumnType::String, length: 64)]
	public string $uid = '';

	#[Column(name: 'login_name', type: ColumnType::String, length: 64)]
	public string $loginName = '';

	#[Column(name: 'backend', type: ColumnType::String, length: 64)]
	public string $backend = '';

	#[Column(name: 'external_id', type: ColumnType::String, length: 255)]
	public string $externalId = '';

	#[Column(name: 'external_ref', type: ColumnType::String, length: 4000, nullable: true)]
	public ?string $externalRef = null;

	/** Hash of the backend and the external reference, unique */
	#[Column(name: 'external_ref_hash', type: ColumnType::String, length: 64, nullable: true)]
	public ?string $externalRefHash = null;

	#[Column(name: 'display_name', type: ColumnType::String, length: 255, nullable: true)]
	public ?string $displayName = null;

	#[Column(name: 'home', type: ColumnType::String, length: 255, nullable: true)]
	public ?string $home = null;

	#[Column(name: 'password', type: ColumnType::String, length: 255, nullable: true)]
	public ?string $passwordHash = null;

	/** Normalized copy of the settings/email user preference */
	#[Column(name: 'email', type: ColumnType::String, length: 255, nullable: true)]
	public ?string $email = null;

	public static function normalizeEmail(?string $email): ?string {
		$email = mb_strtolower(trim((string)$email));
		return $email === '' ? null : $email;
	}

	#[Override]
	public function getId(): string {
		return (string)$this->id;
	}

	#[Override]
	public function getUid(): string {
		return $this->uid;
	}

	#[Override]
	public function getLoginName(): string {
		return $this->loginName;
	}

	#[Override]
	public function getBackendId(): string {
		return $this->backend;
	}

	#[Override]
	public function getExternalId(): string {
		return $this->externalId;
	}

	#[Override]
	public function getExternalRef(): ?string {
		return $this->externalRef;
	}

	#[Override]
	public function getDisplayName(): ?string {
		return $this->displayName;
	}

	#[Override]
	public function getHome(): ?string {
		return $this->home;
	}

	#[Override]
	public function getPasswordHash(): ?string {
		return $this->passwordHash;
	}
}
