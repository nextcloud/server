<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Security\Signature\Model;

use Firebase\JWT\Key;
use gapple\StructuredFields\Bytes;
use gapple\StructuredFields\InnerList;
use gapple\StructuredFields\Item;
use gapple\StructuredFields\Parameters;
use gapple\StructuredFields\ParseException;
use gapple\StructuredFields\Parser;
use gapple\StructuredFields\Token;
use JsonSerializable;
use OC\Security\Signature\Rfc9421\Algorithm;
use OC\Security\Signature\Rfc9421\ContentDigest;
use OC\Security\Signature\Rfc9421\SignatureBase;
use OC\Security\Signature\SignatureManager;
use OCP\IRequest;
use OCP\Security\Signature\Exceptions\IncomingRequestException;
use OCP\Security\Signature\Exceptions\InvalidSignatureException;
use OCP\Security\Signature\Exceptions\SignatoryNotFoundException;
use OCP\Security\Signature\Exceptions\SignatureException;
use OCP\Security\Signature\Exceptions\SignatureNotFoundException;
use OCP\Security\Signature\IIncomingSignedRequest;

/**
 * RFC 9421 implementation of {@see IIncomingSignedRequest}. Parses the
 * inbound Signature-Input / Signature dictionaries, picks the single entry
 * carrying the `tag="ocm"` signature parameter (disregarding dictionary
 * labels, as mandated by the OCM spec), and rebuilds the signature base per
 * RFC 9421 §2.5. Crypto is deferred to {@see verify()}, which needs a
 * {@see Key} attached via {@see setKey()}. Body integrity (RFC 9530
 * content-digest) is checked before verify() if covered.
 */
class Rfc9421IncomingSignedRequest extends SignedRequest implements
	IIncomingSignedRequest,
	JsonSerializable {
	/**
	 * Baseline cover for OCM. Override via `rfc9421.requiredComponents`.
	 * The `Date` header is deliberately not part of the required set:
	 * freshness is anchored on the `created` signature parameter.
	 */
	public const REQUIRED_COMPONENTS = [
		'@method',
		'@target-uri',
		'content-digest',
		'content-length',
	];

	/** Max clock skew (seconds) for `created`. Override via `rfc9421.maxClockSkew`. */
	private const int DEFAULT_MAX_FUTURE_SKEW = 60;

	private string $origin = '';
	private string $label;
	/** @var list<string> */
	private array $components;
	/** @var array<string, scalar> */
	private array $signatureParams;
	private string $signatureBaseString;
	private string $rawSignature;
	private ?Key $key = null;

	/**
	 * @throws IncomingRequestException if anything looks wrong with the request structure
	 * @throws SignatureNotFoundException if the request is not signed
	 * @throws SignatureException if signature metadata is malformed or covered components reference missing fields
	 */
	public function __construct(
		string $body,
		private readonly IRequest $request,
		private readonly array $options = [],
	) {
		parent::__construct($body);

		$signature = self::parseOcmSignature(
			$request->getHeader('Signature-Input'),
			$request->getHeader('Signature'),
		);
		$this->label = $signature['label'];
		$this->components = $signature['components'];
		$this->signatureParams = $signature['params'];
		$this->rawSignature = $signature['rawSignature'];

		$this->verifyRequiredComponents();
		self::verifyTimestamps($this->signatureParams, $this->options);
		$this->verifyContentDigestIfCovered($body);
		$this->verifyContentLengthIfCovered($body);

		$keyId = self::requireKeyId($this->signatureParams);
		// keyid is opaque; the signer origin is set by the caller via setOrigin().

		$paramsLine = SignatureBase::serializeSignatureParams($this->components, $this->signatureParams);
		$this->signatureBaseString = SignatureBase::build(
			$request->getMethod(),
			SignatureBase::reconstructTargetUri($request),
			$this->collectHeaders(),
			$this->components,
			$paramsLine,
		);

		$this->setSigningElements([
			'label' => $this->label,
			'keyId' => $keyId,
			'algorithm' => isset($this->signatureParams['alg']) ? (string)$this->signatureParams['alg'] : '',
			'created' => isset($this->signatureParams['created']) ? (string)$this->signatureParams['created'] : '',
			'components' => implode(' ', $this->components),
			'params' => $paramsLine,
			'signature' => base64_encode($this->rawSignature),
		]);
		$this->setSignature(base64_encode($this->rawSignature));
		$this->setSignatureData([$this->signatureBaseString]);
	}

	#[\Override]
	public function getRequest(): IRequest {
		return $this->request;
	}

	#[\Override]
	public function getOrigin(): string {
		if ($this->origin === '') {
			throw new IncomingRequestException('empty origin');
		}
		return $this->origin;
	}

	/**
	 * Signer origin, established by the caller from the share/sender identity.
	 *
	 * @param string $origin
	 */
	public function setOrigin(string $origin): void {
		$this->origin = $origin;
	}

	#[\Override]
	public function getKeyId(): string {
		return $this->getSigningElement('keyId');
	}

	/** Required before {@see verify()} is called. */
	public function setKey(Key $key): self {
		$this->key = $key;
		return $this;
	}

	public function getKey(): ?Key {
		return $this->key;
	}

	/** Signature-Input `alg` if present, else null (RFC 9421 §3.3.7 omitted-alg path). */
	public function getAlgorithm(): ?string {
		return isset($this->signatureParams['alg']) ? (string)$this->signatureParams['alg'] : null;
	}

	/**
	 * @return array<string, scalar>
	 */
	public function getSignatureParams(): array {
		return $this->signatureParams;
	}

	/**
	 * @return list<string>
	 */
	public function getCoveredComponents(): array {
		return $this->components;
	}

	public function getSignatureBaseString(): string {
		return $this->signatureBaseString;
	}

	#[\Override]
	public function verify(): void {
		if ($this->key === null) {
			throw new SignatoryNotFoundException('no JWK set for verification');
		}
		try {
			$ok = Algorithm::verify(
				$this->signatureBaseString,
				$this->rawSignature,
				$this->key,
				$this->getAlgorithm(),
			);
		} catch (SignatureException $e) {
			throw new InvalidSignatureException($e->getMessage(), 0, $e);
		}
		if (!$ok) {
			throw new InvalidSignatureException('signature verification failed');
		}
	}

	/** @throws IncomingRequestException if the signature doesn't cover the OCM-required components */
	private function verifyRequiredComponents(): void {
		/** @var list<string> $required */
		$required = $this->options['rfc9421.requiredComponents'] ?? self::REQUIRED_COMPONENTS;
		$missing = array_values(array_diff($required, $this->components));
		if ($missing !== []) {
			throw new IncomingRequestException(
				'signature does not cover required components: ' . implode(', ', $missing)
			);
		}
	}

	/**
	 * @param array<string, scalar> $params
	 * @param array<string, mixed> $options
	 * @throws IncomingRequestException on stale, future-dated, or missing `created`
	 */
	public static function verifyTimestamps(array $params, array $options = []): void {
		$ttl = (int)($options['ttl'] ?? SignatureManager::DATE_TTL);
		$skew = (int)($options['rfc9421.maxClockSkew'] ?? self::DEFAULT_MAX_FUTURE_SKEW);
		$now = time();

		if (!isset($params['created'])) {
			throw new IncomingRequestException('signature missing required `created` parameter');
		}
		$created = (int)$params['created'];
		if ($created > $now + $skew) {
			throw new IncomingRequestException('signature `created` is too far in the future');
		}
		if ($ttl > 0 && $created < $now - $ttl) {
			throw new IncomingRequestException('signature is too old');
		}

		if (isset($params['expires'])) {
			$expires = (int)$params['expires'];
			if ($expires < $now) {
				throw new IncomingRequestException('signature has expired');
			}
		}
	}

	private function verifyContentDigestIfCovered(string $body): void {
		if (!in_array('content-digest', $this->components, true)) {
			return;
		}
		$header = $this->request->getHeader('Content-Digest');
		if ($header === '') {
			throw new IncomingRequestException('content-digest covered but missing from request');
		}
		if (!ContentDigest::verify($header, $body)) {
			throw new IncomingRequestException('content-digest does not match body');
		}
	}

	private function verifyContentLengthIfCovered(string $body): void {
		if (!in_array('content-length', $this->components, true)) {
			return;
		}
		$header = $this->request->getHeader('Content-Length');
		if ($header === '') {
			throw new IncomingRequestException('content-length covered but missing from request');
		}
		if ((int)$header !== strlen($body)) {
			throw new IncomingRequestException('content-length does not match body size');
		}
	}

	/**
	 * Collect the HTTP request fields covered by the signature, keyed by their
	 * lowercased name. Derived components (`@*`) are produced inside
	 * {@see SignatureBase}; we only collect plain fields here.
	 *
	 * @return array<lowercase-string, non-empty-string>
	 */
	private function collectHeaders(): array {
		$out = [];
		foreach ($this->components as $component) {
			if (str_starts_with($component, '@')) {
				continue;
			}
			$value = $this->request->getHeader($component);
			if ($value === '' && strtolower($component) === 'host') {
				$value = $this->request->getServerHost();
			}
			if ($value === '') {
				throw new IncomingRequestException('covered header is missing or empty: ' . $component);
			}
			$out[strtolower($component)] = $value;
		}
		return $out;
	}

	#[\Override]
	public function jsonSerialize(): array {
		return array_merge(
			parent::jsonSerialize(),
			[
				'origin' => $this->origin,
				'label' => $this->label,
				'components' => $this->components,
				'signatureParams' => $this->signatureParams,
				'signatureBase' => $this->signatureBaseString,
			]
		);
	}

	/**
	 * @return array{label: string, components: list<string>, params: array<string, scalar>, rawSignature: string}
	 */
	public static function parseOcmSignature(
		string $signatureInputHeader,
		string $signatureHeader,
	): array {
		if ($signatureInputHeader === '') {
			throw new SignatureNotFoundException('missing Signature-Input header');
		}
		if ($signatureHeader === '') {
			throw new SignatureNotFoundException('missing Signature header');
		}

		$inputs = self::parseSignatureInput($signatureInputHeader);
		$signatures = self::parseSignature($signatureHeader);
		$tagged = [];
		foreach ($inputs as $label => $entry) {
			if (($entry['params']['tag'] ?? null) === 'ocm') {
				$tagged[] = $label;
			}
		}
		if (count($tagged) > 1) {
			throw new IncomingRequestException('multiple signatures carrying tag="ocm" in Signature-Input');
		}
		if ($tagged === []) {
			throw new SignatureNotFoundException('no signature carrying tag="ocm" in Signature-Input');
		}

		$label = $tagged[0];
		if (self::countLabel($signatureInputHeader, $label) > 1
			|| self::countLabel($signatureHeader, $label) > 1) {
			throw new IncomingRequestException('multiple "' . $label . '" entries in signature headers');
		}
		if (!isset($signatures[$label])) {
			throw new IncomingRequestException('missing "' . $label . '" entry in Signature');
		}

		return [
			'label' => $label,
			'components' => $inputs[$label]['components'],
			'params' => $inputs[$label]['params'],
			'rawSignature' => $signatures[$label],
		];
	}

	/**
	 * @param array<string, scalar> $params
	 */
	public static function requireKeyId(array $params): string {
		$keyId = $params['keyid'] ?? null;
		if (!is_string($keyId) || $keyId === '') {
			throw new IncomingRequestException('missing keyid in Signature-Input');
		}
		return $keyId;
	}

	/**
	 * @return array<string, array{components: list<string>, params: array<string, scalar>}>
	 * @throws SignatureException
	 */
	private static function parseSignatureInput(string $header): array {
		try {
			$dict = Parser::parseDictionary($header);
		} catch (ParseException $e) {
			throw new SignatureException('malformed Signature-Input: ' . $e->getMessage(), 0, $e);
		}

		$out = [];
		foreach ($dict as $label => $entry) {
			if (!$entry instanceof InnerList) {
				throw new SignatureException('Signature-Input value for ' . $label . ' is not an inner list');
			}
			$components = [];
			foreach ($entry->getValue() as $item) {
				if (!$item instanceof Item) {
					throw new SignatureException('component identifier in Signature-Input must be an item');
				}
				$value = $item->getValue();
				if (!is_string($value)) {
					throw new SignatureException('component identifier in Signature-Input must be a string');
				}
				$req = false;
				$key = null;
				foreach ($item->getParameters() as $name => $parameter) {
					if ($name === 'req' && $parameter === true) {
						$req = true;
					} elseif ($name === 'key' && is_string($parameter) && $parameter !== '') {
						$key = $parameter;
					} else {
						throw new SignatureException('unsupported component identifier parameter');
					}
				}
				// canonical parameter order, matching SignatureBase::serializeComponentIdentifier()
				if ($key !== null) {
					$value .= ';key=' . SignatureBase::serializeBareItem($key);
				}
				if ($req) {
					$value .= ';req';
				}
				$components[] = $value;
			}
			$parameters = $entry->getParameters();
			if (!$parameters instanceof Parameters) {
				throw new SignatureException('Signature-Input parameters for ' . $label . ' are not iterable');
			}
			$out[$label] = [
				'components' => $components,
				'params' => self::normalizeParameters($parameters),
			];
		}
		return $out;
	}

	/**
	 * @return array<string, string> raw signature bytes keyed by label
	 * @throws SignatureException
	 */
	private static function parseSignature(string $header): array {
		try {
			$dict = Parser::parseDictionary($header);
		} catch (ParseException $e) {
			throw new SignatureException('malformed Signature: ' . $e->getMessage(), 0, $e);
		}

		$out = [];
		foreach ($dict as $label => $entry) {
			if (!$entry instanceof Item || !$entry->getValue() instanceof Bytes) {
				throw new SignatureException('Signature value for ' . $label . ' is not a byte sequence');
			}
			$out[$label] = (string)$entry->getValue();
		}
		return $out;
	}

	/**
	 * @param iterable<string, mixed> $parameters
	 * @return array<string, scalar>
	 */
	private static function normalizeParameters(iterable $parameters): array {
		$out = [];
		foreach ($parameters as $name => $value) {
			$out[(string)$name] = match (true) {
				is_string($value), is_int($value), is_bool($value) => $value,
				$value instanceof Token => (string)$value,
				default => throw new SignatureException('unsupported parameter type for ' . $name),
			};
		}
		return $out;
	}

	/** Count $label occurrences in a dictionary header (gapple collapses dups per RFC 8941 §4.2). */
	private static function countLabel(string $header, string $label): int {
		$count = 0;
		$len = strlen($header);
		$i = 0;
		while ($i < $len) {
			while ($i < $len && ($header[$i] === ' ' || $header[$i] === "\t")) {
				$i++;
			}
			$start = $i;
			while ($i < $len) {
				$c = $header[$i];
				if (!ctype_lower($c) && !ctype_digit($c) && $c !== '*' && $c !== '_' && $c !== '-' && $c !== '.') {
					break;
				}
				$i++;
			}
			if ($i === $start) {
				break;
			}
			if (substr($header, $start, $i - $start) === $label) {
				$count++;
			}
			// Skip to next top-level comma; track strings, byte-sequences, parens.
			$inString = false;
			$inByteSeq = false;
			$depth = 0;
			while ($i < $len) {
				$c = $header[$i];
				if ($inString) {
					if ($c === '\\' && $i + 1 < $len) {
						$i += 2;
						continue;
					}
					if ($c === '"') {
						$inString = false;
					}
					$i++;
					continue;
				}
				if ($inByteSeq) {
					if ($c === ':') {
						$inByteSeq = false;
					}
					$i++;
					continue;
				}
				if ($c === '"') {
					$inString = true;
				} elseif ($c === ':') {
					$inByteSeq = true;
				} elseif ($c === '(') {
					$depth++;
				} elseif ($c === ')') {
					$depth--;
				} elseif ($c === ',' && $depth === 0) {
					$i++;
					break;
				}
				$i++;
			}
		}
		return $count;
	}
}
