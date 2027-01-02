<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCP;

/**
 * Interface ICertificate
 *
 * @since 8.0.0
 */
interface ICertificate {
	/**
	 * @since 8.0.0
	 */
	public function getName(): string;

	/**
	 * @since 8.0.0
	 */
	public function getCommonName(): ?string;

	/**
	 * @since 8.0.0
	 */
	public function getOrganization(): ?string;

	/**
	 * @since 8.0.0
	 */
	public function getIssueDate(): \DateTime;

	/**
	 * @since 8.0.0
	 */
	public function getExpireDate(): \DateTime;

	/**
	 * @since 8.0.0
	 */
	public function isExpired(): bool;

	/**
	 * @since 8.0.0
	 */
	public function getIssuerName(): ?string;

	/**
	 * @since 8.0.0
	 */
	public function getIssuerOrganization(): ?string;
}
