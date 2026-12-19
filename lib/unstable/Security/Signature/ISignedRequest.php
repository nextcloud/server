<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Security\Signature;

use NCU\Security\Signature\Enum\DigestAlgorithm;
use NCU\Security\Signature\Exceptions\SignatoryNotFoundException;
use NCU\Security\Signature\Exceptions\SignatureElementNotFoundException;
use NCU\Security\Signature\Model\Signatory;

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
 * @experimental 31.0.0
 * @deprecated 33.0.0 use {@see \OCP\Security\Signature\ISignedRequest}
 */
interface ISignedRequest {
	/**
	 * payload of the request
	 *
	 * @experimental 31.0.0
	 * @deprecated 33.0.0 use {@see \OCP\Security\Signature\ISignedRequest}
	 */
	public function getBody(): string;

	/**
	 * get algorithm used to generate digest
	 *
	 * @experimental 31.0.0
	 * @deprecated 33.0.0 use {@see \OCP\Security\Signature\ISignedRequest}
	 * @psalm-suppress DeprecatedClass
	 */
	public function getDigestAlgorithm(): DigestAlgorithm;

	/**
	 * checksum of the payload of the request
	 *
	 * @experimental 31.0.0
	 * @deprecated 33.0.0 use {@see \OCP\Security\Signature\ISignedRequest}
	 */
	public function getDigest(): string;

	/**
	 * set the list of headers related to the signature of the request
	 *
	 * @param array $elements
	 *
	 * @experimental 31.0.0
	 * @deprecated 33.0.0 use {@see \OCP\Security\Signature\ISignedRequest}
	 */
	public function setSigningElements(array $elements): self;

	/**
	 * get the list of elements in the Signature header of the request
	 *
	 * @experimental 31.0.0
	 * @deprecated 33.0.0 use {@see \OCP\Security\Signature\ISignedRequest}
	 */
	public function getSigningElements(): array;

	/**
	 * @param string $key
	 *
	 * @throws SignatureElementNotFoundException
	 * @experimental 31.0.0
	 * @deprecated 33.0.0 use {@see \OCP\Security\Signature\ISignedRequest}
	 */
	public function getSigningElement(string $key): string;

	/**
	 * returns data used to generate signature
	 *
	 * @experimental 31.0.0
	 * @deprecated 33.0.0 use {@see \OCP\Security\Signature\ISignedRequest}
	 */
	public function getSignatureData(): array;

	/**
	 * get the signed version of the signature
	 *
	 * @experimental 31.0.0
	 * @deprecated 33.0.0 use {@see \OCP\Security\Signature\ISignedRequest}
	 */
	public function getSignature(): string;

	/**
	 * set the signatory, containing keys and details, related to this request
	 *
	 * @param Signatory $signatory
	 * @experimental 31.0.0
	 * @deprecated 33.0.0 use {@see \OCP\Security\Signature\ISignedRequest}
	 * @psalm-suppress DeprecatedClass
	 */
	public function setSignatory(Signatory $signatory): self;

	/**
	 * get the signatory, containing keys and details, related to this request
	 *
	 * @throws SignatoryNotFoundException
	 * @experimental 31.0.0
	 * @deprecated 33.0.0 use {@see \OCP\Security\Signature\ISignedRequest}
	 * @psalm-suppress DeprecatedClass
	 */
	public function getSignatory(): Signatory;

	/**
	 * returns if a signatory related to this request have been found and defined
	 *
	 * @experimental 31.0.0
	 * @deprecated 33.0.0 use {@see \OCP\Security\Signature\ISignedRequest}
	 */
	public function hasSignatory(): bool;
}
