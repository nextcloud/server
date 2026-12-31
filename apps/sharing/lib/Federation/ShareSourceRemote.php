<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Sharing\Federation;

use OCP\AppFramework\ORM\Attribute\Column;
use OCP\AppFramework\ORM\Attribute\Entity;
use OCP\AppFramework\ORM\Attribute\Id;
use OCP\DB\Schema\ColumnType;

/**
 * Complements a ShareSource that represents a source from a remote instance,
 * with additional data required by the OCM protocol
 *
 * @psalm-suppress MissingConstructor ORM based hydration
 */
#[Entity(name: 'sharing_share_sources_remote')]
final class ShareSourceRemote {
	#[Id]
	#[Column(name: 'share_id', type: ColumnType::Bigint)]
	public int $shareId;

	/**
	 * Source value of the related ShareSource ('oc_sharing_share_sources.source_value')
	 */
	#[Id]
	#[Column(name: 'source_value', type: ColumnType::String, length: 255)]
	public string $sourceValue;

	#[Column(name: 'provider_id', type: ColumnType::String, length: 255)]
	public string $providerId;

	/** @var non-empty-string */
	#[Column(name: 'name', type: ColumnType::String, length: 4000)]
	public string $name;

	#[Column(name: 'shared_secret', type: ColumnType::String, length: 64)]
	public string $sharedSecret;

	#[Column(name: 'access_token', type: ColumnType::String, length: 4000, nullable: true)]
	public ?string $accessToken = null;
}
