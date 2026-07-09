<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\OneTimePassword;

use OCP\OneTimePassword\Exceptions\OTPSendException;

/**
 * @since 36.0.0
 */
interface IOneTimePasswordProvider {

	/**
	 * A provider ID for registering/selecting it
	 *
	 * @return string the provider ID
	 * @since 36.0.0
	 */
	public function getProviderId(): string;

	/**
	 * A human readable name for the communication method for usage in User Interfaces
	 *
	 * @return string the provider name
	 * @since 36.0.0
	 */
	public function getName(): string;

	/**
	 * A human readable description for usage in User Interfaces
	 *
	 * @return ?string the description
	 * @since 36.0.0
	 */
	public function getDescription(): string|null;

	/**
	 * A regex pattern that valid recipients for this provider must match (used in UIs for input validation and enforced when creating OTPs)
	 *
	 * @return string
	 * @since 36.0.0
	 */
	public function getRecipientPattern(): string;

	/**
	 * Returns a masked version of the recipient identifier (to be shown e.g. in public shares)
	 *
	 * @param string $recipient the unmasked recipient
	 * @return string the masked recipient
	 * @since 36.0.0
	 */
	public function maskRecipient(string $recipient): string;

	/**
	 * Send an OTP to a recipient.
	 *
	 * @param string $recipient The recipient ot send the OTP to
	 * @param string $password The OTP to send
	 * @param \DateTime $expires The time when the OTP will expire
	 * @param string|null $shareUrl A URL for the share
	 * @param string|null $message An optional message to the recipient
	 * @return void
	 * @throws OTPSendException On send failures
	 * @since 36.0.0
	 */
	public function sendOTP(string $recipient, string $password, \DateTime $expires, ?string $shareUrl, ?string $message): void;
}
