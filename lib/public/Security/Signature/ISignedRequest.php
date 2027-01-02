<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Security\Signature;

use OCP\AppFramework\Attribute\Consumable;
use OCP\Security\Signature\Enum\DigestAlgorithm;
use OCP\Security\Signature\Exceptions\SignatoryNotFoundException;
use OCP\Security\Signature\Exceptions\SignatureElementNotFoundException;
use OCP\Security\Signature\Model\Signatory;

/**
 * model that store data related to a possible signature.
 * those details will be used:
 * - to confirm authenticity of a signed incoming request
 * - to sign an outgoing request
 *
 * This interface must not be implemented in your application:
 * @see IIncomingSignedRequest
 * @see IOutgoingSignedRequest
 *
 * @since 33.0.0
 */
#[Consumable(since: '33.0.0')]
interface ISignedRequest {
	/**
	 * payload of the request
	 *
	 * @since 33.0.0
	 */
	public function getBody(): string;

	/**
	 * get algorithm used to generate digest
	 *
	 * @since 33.0.0
	 */
	public function getDigestAlgorithm(): DigestAlgorithm;

	/**
	 * checksum of the payload of the request
	 *
	 * @since 33.0.0
	 */
	public function getDigest(): string;

	/**
	 * set the list of headers related to the signature of the request
	 *
	 * @param array $elements
	 *
	 * @since 33.0.0
	 */
	public function setSigningElements(array $elements): self;

	/**
	 * get the list of elements in the Signature header of the request
	 *
	 * @since 33.0.0
	 */
	public function getSigningElements(): array;

	/**
	 * @param string $key
	 *
	 * @throws SignatureElementNotFoundException
	 * @since 33.0.0
	 */
	public function getSigningElement(string $key): string;

	/**
	 * returns data used to generate signature
	 *
	 * @since 33.0.0
	 */
	public function getSignatureData(): array;

	/**
	 * get the signed version of the signature
	 *
	 * @since 33.0.0
	 */
	public function getSignature(): string;

	/**
	 * set the signatory, containing keys and details, related to this request
	 *
	 * @param Signatory $signatory
	 * @since 33.0.0
	 */
	public function setSignatory(Signatory $signatory): self;

	/**
	 * get the signatory, containing keys and details, related to this request
	 *
	 * @throws SignatoryNotFoundException
	 * @since 33.0.0
	 */
	public function getSignatory(): Signatory;

	/**
	 * returns if a signatory related to this request have been found and defined
	 *
	 * @since 33.0.0
	 */
	public function hasSignatory(): bool;
}
