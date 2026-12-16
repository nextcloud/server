<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\OCM;

use Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use JsonException;
use OC\Core\AppInfo\ConfigLexicon;
use OC\OCM\Model\OCMProvider;
use OC\Security\Signature\Model\Rfc9421IncomingSignedResponse;
use OC\Security\Signature\Model\Rfc9421OutgoingSignedResponse;
use OCP\AppFramework\Attribute\Consumable;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Response;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\OCM\Events\LocalOCMDiscoveryEvent;
use OCP\OCM\Events\ResourceTypeRegisterEvent;
use OCP\OCM\Exceptions\OCMCapabilityException;
use OCP\OCM\Exceptions\OCMProviderException;
use OCP\OCM\Exceptions\OCMRequestException;
use OCP\OCM\IOCMDiscoveryService;
use OCP\OCM\IOCMProvider;
use OCP\Security\Signature\Exceptions\IdentityNotFoundException;
use OCP\Security\Signature\Exceptions\IncomingRequestException;
use OCP\Security\Signature\Exceptions\SignatoryException;
use OCP\Security\Signature\Exceptions\SignatoryNotFoundException;
use OCP\Security\Signature\Exceptions\SignatureException;
use OCP\Security\Signature\Exceptions\SignatureNotFoundException;
use OCP\Security\Signature\IIncomingSignedRequest;
use OCP\Security\Signature\ISignatureManager;
use Psr\Log\LoggerInterface;

/**
 * @since 28.0.0
 */
#[Consumable(since: '28.0.0')]
final class OCMDiscoveryService implements IOCMDiscoveryService {
	private ICache $cache;
	public const string API_VERSION = '1.1.2';
	/** Largest remote discovery document accepted (bytes), as it is cached. */
	private const int MAX_DISCOVERY_SIZE = 64 * 1024;
	private ?IOCMProvider $localProvider = null;
	/** @var array<string, IOCMProvider> */
	private array $remoteProviders = [];

	public function __construct(
		ICacheFactory $cacheFactory,
		private IClientService $clientService,
		private IEventDispatcher $eventDispatcher,
		protected IConfig $config,
		private IAppConfig $appConfig,
		private IURLGenerator $urlGenerator,
		private readonly ISignatureManager $signatureManager,
		private readonly OCMSignatoryManager $signatoryManager,
		private readonly ICloudIdManager $cloudIdManager,
		private LoggerInterface $logger,
	) {
		$this->cache = $cacheFactory->createDistributed('ocm-discovery');
	}

	/**
	 * @inheritDoc
	 *
	 * @param string $remote address of the remote provider
	 * @param bool $skipCache ignore cache, refresh data
	 *
	 * @return IOCMProvider
	 * @throws OCMProviderException if no valid discovery data can be returned
	 * @since 28.0.0
	 */
	#[\Override]
	public function discover(string $remote, bool $skipCache = false): IOCMProvider {
		$remote = rtrim($remote, '/');
		if (!str_starts_with($remote, 'http://') && !str_starts_with($remote, 'https://')) {
			// if scheme not specified, we test both;
			try {
				return $this->discover('https://' . $remote, $skipCache);
			} catch (OCMProviderException|ConnectException) {
				return $this->discover('http://' . $remote, $skipCache);
			}
		}

		if (array_key_exists($remote, $this->remoteProviders)) {

			return $this->remoteProviders[$remote];
		}

		$provider = new OCMProvider();

		if (!$skipCache) {
			$cached = $this->cache->get($remote);
			if ($cached === false) {
				throw new OCMProviderException('Previous discovery failed.');
			}

			if ($cached !== null) {
				try {
					$provider->import(json_decode($cached, true, 8, JSON_THROW_ON_ERROR) ?? []);
					$this->remoteProviders[$remote] = $provider;
					return $provider;
				} catch (JsonException|OCMProviderException $e) {
					$this->logger->warning('cache issue on ocm discovery', ['exception' => $e]);
				}
			}
		}

		$client = $this->clientService->newClient();
		try {
			$options = [
				'timeout' => 10,
				'connect_timeout' => 10,
			];
			if ($this->config->getSystemValueBool('sharing.federation.allowSelfSignedCertificates') === true) {
				$options['verify'] = false;
			}
			$urls = [
				$remote . '/.well-known/ocm',
				$remote . '/ocm-provider',
			];

			foreach ($urls as $url) {
				$exception = null;
				$body = null;
				$status = null;
				try {
					$response = $client->get($url, $options);
					if ($response->getStatusCode() === Http::STATUS_OK) {
						$responseBody = (string)$response->getBody();
						if (strlen($responseBody) > self::MAX_DISCOVERY_SIZE) {
							throw new OCMProviderException('discovery document too large');
						}
						$body = $responseBody;
						$status = $response->getStatusCode();
						// update provider with data returned by the request
						$provider->import(json_decode($body, true, 8, JSON_THROW_ON_ERROR) ?? []);
						$this->cache->set($remote, $body, 60 * 60 * 24);
						$this->remoteProviders[$remote] = $provider;
						return $provider;
					}
				} catch (\Exception $e) {
					$this->logger->debug("Tried unsuccesfully to do discovery at: {$url}", [
						'exception' => $e,
						'remote' => $remote
					]);
					// We want to throw only the last exception
					$exception = $e;
					continue;
				}
			}
			if ($exception) {
				throw $exception;
			}

			throw new OCMProviderException('invalid remote ocm endpoint');
		} catch (JsonException|OCMProviderException) {
			$this->cache->set($remote, false, 5 * 60);
			throw new OCMProviderException('data returned by remote seems invalid - status: ' . ($status ?? '') . ' - body: ' . ($body ?? ''));
		} catch (\Exception $e) {
			$this->cache->set($remote, false, 5 * 60);
			$this->logger->warning('error while discovering ocm provider', [
				'exception' => $e,
				'remote' => $remote
			]);
			throw new OCMProviderException('error while requesting remote ocm provider');
		}
	}

	/**
	 * @inheritDoc
	 *
	 * @param bool $fullDetails complete details, including public keys.
	 *                          Set to FALSE for client (capabilities) purpose.
	 *
	 * @return IOCMProvider
	 * @since 33.0.0
	 */
	#[\Override]
	public function getLocalOCMProvider(bool $fullDetails = true): IOCMProvider {
		if ($this->localProvider !== null) {
			return $this->localProvider;
		}

		$provider = new OCMProvider('Nextcloud ' . $this->config->getSystemValue('version'));
		if (!$this->appConfig->getValueBool('core', ConfigLexicon::OCM_DISCOVERY_ENABLED)) {
			return $provider;
		}

		$url = $this->urlGenerator->linkToRouteAbsolute('cloud_federation_api.requesthandlercontroller.addShare');
		$tokenUrl = $this->urlGenerator->linkToRouteAbsolute('cloud_federation_api.Token.accessToken');
		$pos = strrpos($url, '/');
		if ($pos === false) {
			$this->logger->debug('generated route should contain a slash character');
			return $provider;
		}

		$signingEnabled = !$this->appConfig->getValueBool('core', OCMSignatoryManager::APPCONFIG_SIGN_DISABLED, lazy: true);

		$provider->setEnabled(true);
		$provider->setApiVersion(self::API_VERSION);
		$provider->setEndPoint(substr($url, 0, $pos));
		$provider->setCapabilities(['notifications', 'shares', 'exchange-token', 'protocol-object']);
		$provider->setTokenEndPoint($tokenUrl);
		if ($signingEnabled) {
			try {
				// http-sig advertisement requires a jwksUri
				$provider->setJwksUri($this->signatoryManager->getLocalJwksUri());
				$provider->setCapabilities(['http-sig']);
			} catch (IdentityNotFoundException $e) {
				$this->logger->warning('cannot build local jwksUri, http-sig capability not advertised', ['exception' => $e]);
			}
		}

		$resource = $provider->createNewResourceType();
		$resource->setName('file')
			->setShareTypes(['user', 'group'])
			->setProtocols(['webdav' => '/public.php/webdav/']);
		$provider->addResourceType($resource);

		if ($fullDetails) {
			try {
				if ($signingEnabled) {
					/**
					 * @experimental 31.0.0
					 * @psalm-suppress UndefinedInterfaceMethod
					 */
					$provider->setSignatory($this->signatoryManager->getLocalSignatory());
				} else {
					$this->logger->debug('ocm public key feature disabled');
				}
			} catch (SignatoryException|IdentityNotFoundException $e) {
				$this->logger->warning('cannot generate local signatory', ['exception' => $e]);
			}
		}

		$event = new LocalOCMDiscoveryEvent($provider);
		$this->eventDispatcher->dispatchTyped($event);

		// deprecated since 33.0.0
		$event = new ResourceTypeRegisterEvent($provider);
		$this->eventDispatcher->dispatchTyped($event);

		$apiVersion = $this->config->getSystemValueString('sharing.federation.ocm.apiVersion');
		if ($apiVersion !== '') {
			$provider->setApiVersion($apiVersion);
			$provider->removeVersion();
		}
		if ($this->config->getSystemValueBool('sharing.federation.ocm.removePublicKey')) {
			$provider->removePublicKey();
		}

		$this->localProvider = $provider;
		return $provider;
	}

	/**
	 * @inheritDoc
	 *
	 * @return IIncomingSignedRequest|null null if remote does not (and never did) support signed request
	 * @throws IncomingRequestException
	 * @since 33.0.0
	 */
	#[\Override]
	public function getIncomingSignedRequest(?string $ocmAddress = null): ?IIncomingSignedRequest {
		$origin = $ocmAddress !== null ? $this->getHostFromOcmAddress($ocmAddress) : null;
		try {
			$signedRequest = $this->signatureManager->getIncomingSignedRequest($this->signatoryManager, null, $origin);
			$this->logger->debug('signed request available', ['signedRequest' => $signedRequest]);
			return $signedRequest;
		} catch (SignatureNotFoundException|SignatoryNotFoundException $e) {
			$this->logger->debug('remote does not support signed request', ['exception' => $e]);
			// remote does not support signed request.
			// currently we still accept unsigned request until lazy appconfig
			// core.enforce_signed_ocm_request is set to true (default: false)
			if ($this->appConfig->getValueBool('core', OCMSignatoryManager::APPCONFIG_SIGN_ENFORCED, lazy: true)) {
				$this->logger->notice('ignored unsigned request', ['exception' => $e]);
				throw new IncomingRequestException('Unsigned request');
			}
		} catch (SignatureException $e) {
			$this->logger->warning('wrongly signed request', ['exception' => $e]);
			throw new IncomingRequestException('Invalid signature');
		}
		return null;
	}

	/**
	 * @inheritDoc
	 *
	 * @throws IncomingRequestException
	 * @since 36.0.0
	 */
	#[\Override]
	public function getIncomingSignedRequestFromDomain(string $senderDomain): IIncomingSignedRequest {
		try {
			$origin = $this->signatureManager->extractIdentityFromUri('https://' . $senderDomain);
			$signedRequest = $this->signatureManager->getIncomingSignedRequest($this->signatoryManager, null, $origin);
		} catch (IdentityNotFoundException $e) {
			throw new IncomingRequestException('invalid sender domain: ' . $senderDomain, previous: $e);
		} catch (SignatureNotFoundException|SignatoryNotFoundException $e) {
			$this->logger->debug('remote does not support signed request', ['exception' => $e]);
			// as per OCM spec, sender should make HTTP request using httpsig
			throw new IncomingRequestException('Unsigned request', previous: $e);
		} catch (SignatureException $e) {
			$this->logger->warning('wrongly signed request', ['exception' => $e]);
			throw new IncomingRequestException('Invalid signature');
		}

		if ($signedRequest->getOrigin() !== $origin) {
			throw new IncomingRequestException(
				'sender domain ' . $origin . ' does not match signed origin ' . $signedRequest->getOrigin()
			);
		}

		return $signedRequest;
	}

	/**
	 * @inheritDoc
	 *
	 * @since 35.0.0
	 */
	#[\Override]
	public function confirmRequestOrigin(?string $signedOrigin, string $ocmAddress): void {
		if ($this->appConfig->getValueBool('core', OCMSignatoryManager::APPCONFIG_SIGN_DISABLED, lazy: true)) {
			return;
		}

		$instance = $this->getHostFromOcmAddress($ocmAddress);

		if ($signedOrigin === null) {
			try {
				$this->signatureManager->getSignatory($instance);
			} catch (SignatoryNotFoundException) {
				return;
			}
			throw new IncomingRequestException('instance is supposed to sign its request');
		}

		if ($instance !== $signedOrigin) {
			throw new IncomingRequestException(
				'claimed origin ' . $instance . ' does not match signed origin ' . $signedOrigin
			);
		}
	}

	/**
	 * @inheritDoc
	 *
	 * @template S of Http::STATUS_*
	 * @param S $status
	 * @return Response<S, array<string, mixed>>
	 */
	#[\Override]
	public function createSignedResponse(
		IIncomingSignedRequest $request,
		string $body,
		int $status = Http::STATUS_OK,
		string $contentType = 'application/json; charset=utf-8',
	): Response {
		return new Rfc9421OutgoingSignedResponse(
			$body,
			$request,
			new Rfc9421SignatoryManager($this->signatoryManager),
			$status,
			$contentType,
		);
	}

	/**
	 * Extract the signer origin (host) from an OCM address (`user@host`).
	 *
	 * @param string $entry OCM address in `user@host` or `user@https://host` form
	 * @return string the host (with port) of the OCM address
	 * @throws IncomingRequestException on malformed address or unresolvable host
	 */
	private function getHostFromOcmAddress(string $entry): string {
		try {
			$cloudId = $this->cloudIdManager->resolveCloudId(trim($entry, '@'));
			return $this->signatureManager->extractIdentityFromUri($cloudId->getRemote());
		} catch (\InvalidArgumentException $e) {
			throw new IncomingRequestException('invalid OCM address: ' . $entry, previous: $e);
		} catch (IdentityNotFoundException $e) {
			throw new IncomingRequestException('invalid host within OCM address: ' . $entry, previous: $e);
		}
	}

	/**
	 * @inheritDoc
	 *
	 * @param string|null $capability when not NULL, method will throw
	 *                                {@see OCMCapabilityException}
	 *                                if remote does not support the capability
	 * @param string $remote remote ocm cloud id
	 * @param string $ocmSubPath path to reach, complementing the ocm endpoint extracted
	 *                           from remote discovery data
	 * @param array|null $payload payload attached to the request
	 * @param string $method method to use ('get', 'post', 'put', 'delete')
	 * @param IClient|null $client NULL to use default {@see IClient}
	 * @param array|null $options options related to IClient
	 * @param bool $signed FALSE to not auth the request
	 * @param string|null $signatureNonce nonce for a request-bound signed exchange
	 *
	 * @throws OCMCapabilityException if remote does not support $capability
	 * @throws OCMProviderException if remote ocm provider is disabled or invalid data returned
	 * @throws RequestException on network issue or remote returns 4xx and 5xx status code
	 * @throws OCMRequestException on internal issue
	 * @since 33.0.0
	 */
	#[\Override]
	public function requestRemoteOcmEndpoint(
		?string $capability,
		string $remote,
		string $ocmSubPath,
		?array $payload = null,
		string $method = 'get',
		?IClient $client = null,
		?array $options = null,
		bool $signed = true,
		?string $signatureNonce = null,
	): IResponse {
		if ($signatureNonce !== null && !$signed) {
			throw new OCMRequestException(
				'signed exchange requires a signed request',
			);
		}
		if (
			$signatureNonce !== null
			&& (
				$signatureNonce === ''
				|| strlen($signatureNonce) > 255
			)
		) {
			throw new OCMRequestException('invalid signature nonce');
		}

		$ocmProvider = $this->discover($remote);
		if (!$ocmProvider->isEnabled()) {
			throw new OCMProviderException('remote ocm provider is disabled');
		}

		if ($capability !== null && !$ocmProvider->hasCapability($capability)) {
			throw new OCMCapabilityException(sprintf('remote does not support %s', $capability));
		}

		$uri = $ocmProvider->getEndPoint() . '/' . ltrim($ocmSubPath, '/');
		$client = $client ?? $this->clientService->newClient();

		try {
			$body = json_encode($payload ?? [], JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			$this->logger->warning('payload could not be converted to JSON', ['exception' => $e]);
			throw new OCMRequestException('ocm payload issue');
		}

		try {
			$method = strtolower($method);
			$options = $options ?? [];
			$requestOptions = $this->prepareOcmPayload(
				$uri,
				$method,
				$options,
				$body,
				$signed,
				$signatureNonce,
			);
			$response = match ($method) {
				'get' => $client->get($uri, $requestOptions),
				'post' => $client->post($uri, $requestOptions),
				'put' => $client->put($uri, $requestOptions),
				'delete' => $client->delete($uri, $requestOptions),
				default => throw new OCMRequestException('unknown method'),
			};
			if ($signatureNonce !== null) {
				$response = $this->verifySignedResponse(
					$response,
					$method,
					$uri,
					$requestOptions,
				);
			}
			return $response;
		} catch (OCMProviderException|OCMRequestException|RequestException $e) {
			throw $e;
		} catch (Exception $e) {
			$this->logger->warning('error while requesting remote ocm endpoint', ['exception' => $e]);
			throw new OCMProviderException('error while requesting remote endpoint');
		}
	}

	/**
	 * Sign the outgoing payload using the scheme the remote advertises
	 * (RFC 9421 if `http-sig`, else cavage if a `publicKey` is present).
	 * APPCONFIG_SIGN_ENFORCED / APPCONFIG_SIGN_DISABLED still apply.
	 *
	 * @throws OCMProviderException
	 */
	private function prepareOcmPayload(
		string $uri,
		string $method,
		array $options,
		string $payload,
		bool $signed,
		?string $signatureNonce,
	): array {
		$payload = array_merge($this->generateRequestOptions($options), ['body' => $payload]);
		if (!$signed) {
			return $payload;
		}

		$origin = $this->signatureManager->extractIdentityFromUri($uri);
		$ocmProvider = $this->discover($origin);

		$useRfc9421 = $ocmProvider->hasCapability('http-sig');
		$hasPublicKey = $this->signatoryManager->getRemoteSignatory($origin) !== null;
		if (
			$signatureNonce !== null
			&& !$useRfc9421
		) {
			throw new OCMProviderException(
				'remote endpoint does not support RFC 9421',
			);
		}

		if (!$useRfc9421 && !$hasPublicKey
			&& $this->appConfig->getValueBool('core', OCMSignatoryManager::APPCONFIG_SIGN_ENFORCED, lazy: true)) {
			throw new OCMProviderException('remote endpoint does not support signed request');
		}

		if ($this->appConfig->getValueBool('core', OCMSignatoryManager::APPCONFIG_SIGN_DISABLED, lazy: true)) {
			if ($signatureNonce !== null) {
				throw new OCMProviderException(
					'signed requests are disabled',
				);
			}
			return $payload;
		}

		$signatoryManager = $useRfc9421
			? new Rfc9421SignatoryManager(
				$this->signatoryManager,
				$signatureNonce,
			)
			: $this->signatoryManager;

		return $this->signatureManager->signOutgoingRequestIClientPayload(
			$signatoryManager,
			$payload,
			$method,
			$uri,
		);
	}

	/**
	 * @throws OCMRequestException
	 */
	private function verifySignedResponse(
		IResponse $response,
		string $requestMethod,
		string $requestUri,
		array $requestOptions,
	): IResponse {
		$requestSignatureInput
			= $requestOptions['headers']['Signature-Input'] ?? null;
		$requestSignature
			= $requestOptions['headers']['Signature'] ?? null;
		if (!is_string($requestSignatureInput) || !is_string($requestSignature)) {
			throw new OCMRequestException(
				'signed request context is unavailable',
			);
		}

		try {
			$signedResponse = new Rfc9421IncomingSignedResponse(
				$response,
				$requestMethod,
				$requestUri,
				$requestSignatureInput,
				$requestSignature,
				$this->signatoryManager->getOptions(),
			);
			$origin = $this->signatureManager->extractIdentityFromUri(
				$requestUri,
			);
			$key = $this->signatoryManager->getRemoteKey(
				$origin,
				$signedResponse->getKeyId(),
			);
			if ($key === null) {
				throw new IncomingRequestException(
					'no JWK resolved for response keyid',
				);
			}
			$signedResponse->verify($key);
			return $signedResponse;
		} catch (SignatureException $e) {
			$this->logger->warning(
				'signed OCM response could not be verified',
				['exception' => $e],
			);
			throw new OCMRequestException(
				'invalid signed OCM response',
				previous: $e,
			);
		}
	}

	private function generateRequestOptions(array $options): array {
		return array_merge(
			[
				'headers' => ['content-type' => 'application/json'],
				'timeout' => 5,
				'connect_timeout' => 5,
			],
			$options
		);
	}
}
