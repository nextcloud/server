<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use OCP\AppFramework\ORM\Attribute\Column;
use OCP\AppFramework\ORM\Attribute\Entity;
use OCP\AppFramework\ORM\Attribute\Id;
use OCP\DB\Schema\ColumnType;
use OCP\Snowflake\ISnowflakeGenerator;

/**
 * @psalm-suppress MissingConstructor ORM based hydration
 */
#[Entity(name: 'dav_resumable_uploads')]
final class ResumableUpload {
	/** Snowflake ID, which also records when the upload was created */
	#[Id(generatorClass: ISnowflakeGenerator::class)]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public string $id;

	/** Owner of the files the upload is written to */
	#[Column(name: 'user_id', type: ColumnType::String, length: 64)]
	public string $userId;

	/** Token of the public share the upload was created through, null for uploads of the user */
	#[Column(name: 'share_token', type: ColumnType::String, length: 64, nullable: true)]
	public ?string $shareToken = null;

	#[Column(name: 'token', type: ColumnType::String, length: 32)]
	public string $token;

	/** Absolute path of the target file in the virtual filesystem */
	#[Column(name: 'target_path', type: ColumnType::Text)]
	public string $targetPath;

	/** Path of the target in the DAV tree it was created in */
	#[Column(name: 'dav_path', type: ColumnType::Text)]
	public string $davPath;

	/** Absolute path in the virtual filesystem of the file collecting the representation data */
	#[Column(name: 'part_path', type: ColumnType::Text)]
	public string $partPath;

	#[Column(name: 'backend', type: ColumnType::Smallint, enumType: ResumableUploadBackend::class)]
	public ResumableUploadBackend $backend;

	/** Upload ID of the object store multipart upload */
	#[Column(name: 'multipart_id', type: ColumnType::String, length: 512, nullable: true)]
	public ?string $multipartId = null;

	/** Length of the representation data, null until it is known */
	#[Column(name: 'size', type: ColumnType::Bigint, nullable: true)]
	public ?int $size = null;

	/** Nullable because Oracle can not store false in a NOT NULL boolean column */
	#[Column(name: 'complete', type: ColumnType::Boolean, nullable: true)]
	public ?bool $complete = false;
}
