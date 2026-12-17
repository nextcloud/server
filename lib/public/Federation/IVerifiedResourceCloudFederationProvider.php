<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Federation;

use OCP\AppFramework\Attribute\Implementable;
use OCP\Federation\Exceptions\ActionNotSupportedException;
use OCP\Federation\Exceptions\AuthenticationFailedException;
use OCP\Federation\Exceptions\BadRequestException;
use OCP\Federation\Exceptions\ProviderCouldNotAddShareException;
use OCP\Share\Exceptions\ShareNotFound;

/**
 * Cloud federation provider that needs the verified issuer of a share and,
 * for later notifications, the resource type of the share
 *
 * For SHARE_UNSHARED and SHARE_CHANGE_PERMISSION it takes precedence over
 * ISenderDomainAwareCloudFederationProvider. Other notification types with
 * senderDomain still need that interface. Unsigned share creations are passed
 * to shareReceived() and notifications without senderDomain to
 * notificationReceived().
 *
 * Register it like any other provider, with
 * ICloudFederationProviderManager::addCloudFederationProvider(). To recognise a
 * later notification, store the issuer and the resource type of the share given
 * to verifiedShareReceived().
 *
 * @link https://github.com/cs3org/OCM-API/blob/v1.5.0/IETF-OCM.md#notifications
 * @since 36.0.0
 */
#[Implementable(since: '36.0.0')]
interface IVerifiedResourceCloudFederationProvider extends ICloudFederationProvider {
	/**
	 * Signed share creation received from another server
	 *
	 * @param string $issuer origin of the share creation request, verified against the request signature
	 * @return string provider specific unique ID of the share
	 *
	 * @throws ProviderCouldNotAddShareException
	 *
	 * @since 36.0.0
	 */
	public function verifiedShareReceived(ICloudFederationShare $share, string $issuer): string;

	/**
	 * Signed notification with senderDomain field received from another server
	 *
	 * Returning answers the request with status 201 and an empty body.
	 * ShareNotFound and BadRequestException result in status 400,
	 * ActionNotSupportedException in 501 and AuthenticationFailedException in 403.
	 *
	 * @param 'SHARE_UNSHARED'|'SHARE_CHANGE_PERMISSION' $notificationType
	 * @param string $resourceType resource type as sent, e.g. file or folder
	 * @param array<string, mixed> $notification provider specific notification, unmodified.
	 *                                           For file and folder shares the share ID is in $notification['file']['providerId'].
	 * @param string $issuer origin of the notification request, verified against the request signature.
	 *                       Providers must still verify that the sender is allowed to act on the resource.
	 * @param string|null $shareType type of the recipient the notification is about, e.g. user
	 *
	 * @throws ShareNotFound
	 * @throws ActionNotSupportedException
	 * @throws BadRequestException
	 * @throws AuthenticationFailedException
	 *
	 * @since 36.0.0
	 */
	public function verifiedResourceNotificationReceived(string $notificationType, string $resourceType, array $notification, string $issuer, ?string $shareType): void;
}
