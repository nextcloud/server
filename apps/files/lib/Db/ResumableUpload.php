<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Db;

use OCP\AppFramework\ORM\Attribute\Column;
use OCP\AppFramework\ORM\Attribute\Entity;
use OCP\AppFramework\ORM\Attribute\Id;
use OCP\DB\Schema\ColumnType;
use OCP\Snowflake\ISnowflakeGenerator;

/**
 * @psalm-suppress MissingConstructor ORM based hydration
 */
#[Entity(name: 'resumable_upload')]
final class ResumableUpload {
	/** Snowflake ID, which also records when the upload was created */
	#[Id(generatorClass: ISnowflakeGenerator::class)]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public string $id;

	#[Column(name: 'user_id', type: ColumnType::String, length: 64)]
	public string $userId;

	#[Column(name: 'token', type: ColumnType::String, length: 32)]
	public string $token;

	#[Column(name: 'path', type: ColumnType::Text)]
	public string $path;

	/** Length of the representation data, null until it is known */
	#[Column(name: 'size', type: ColumnType::Bigint, nullable: true)]
	public ?int $size = null;

	/** Nullable because Oracle can not store false in a NOT NULL boolean column */
	#[Column(name: 'complete', type: ColumnType::Boolean, nullable: true)]
	public ?bool $complete = false;
}
