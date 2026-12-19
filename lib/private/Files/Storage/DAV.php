<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files\Storage;

use Exception;
use Icewind\Streams\CallbackWrapper;
use Icewind\Streams\IteratorDirectory;
use OC\Files\Filesystem;
use OC\MemCache\ArrayCache;
use OC\OCM\OCMSignatoryManager;
use OCP\AppFramework\Http;
use OCP\Constants;
use OCP\Diagnostics\IEventLogger;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\BeforeRemotePropfindEvent;
use OCP\Files\FileInfo;
use OCP\Files\ForbiddenException;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\StorageInvalidException;
use OCP\Files\StorageNotAvailableException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICertificateManager;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\Lock\LockedException;
use OCP\OCM\Exceptions\OCMArgumentException;
use OCP\OCM\Exceptions\OCMProviderException;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\Signature\ISignatureManager;
use OCP\Server;
use OCP\Util;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Client;
use Sabre\DAV\Xml\Property\ResourceType;
use Sabre\HTTP\ClientException;
use Sabre\HTTP\ClientHttpException;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface as SabreResponseInterface;

/**
 * Sabre HTTP Client extended with Bearer-token authentication and transparent
 * refresh-on-401: when a request fails with HTTP 401 the client invokes a
 * registered refresh callback once, applies the new token, and replays the
 * request. Callers can use the client normally without thinking about token
 * expiry.
 *
 * @package OC\Files\Storage
 */
class BearerAuthAwareSabreClient extends Client {
	/**
	 * Bearer authentication.
	 */
	public const AUTH_BEARER = 8;

	/** @var (\Closure(): ?string)|null returns a fresh bearer token, or null if it cannot be refreshed */
	private ?\Closure $refreshTokenCallback = null;

	/** Guard against re-entry if the replayed request also returns 401. */
	private bool $retrying = false;

	public function __construct(array $settings) {
		parent::__construct($settings);

		if (isset($settings['bearerToken']) && isset($settings['authType']) && ($settings['authType'] & self::AUTH_BEARER)) {
			$this->applyBearerToken((string)$settings['bearerToken']);
		}
	}

	/**
	 * Register a callback invoked when a request comes back with HTTP 401. The
	 * callback should return a fresh bearer token, or null to give up. When a
	 * non-empty token is returned the failing request is replayed once.
	 *
	 * @param (callable(): ?string)|null $callback
	 */
	public function setRefreshTokenCallback(?callable $callback): void {
		$this->refreshTokenCallback = $callback === null ? null : \Closure::fromCallable($callback);
	}

	#[\Override]
	public function send(RequestInterface $request): SabreResponseInterface {
		try {
			return parent::send($request);
		} catch (ClientHttpException $e) {
			if ($e->getHttpStatus() !== 401 || $this->retrying || $this->refreshTokenCallback === null) {
				throw $e;
			}
			$this->retrying = true;
			try {
				$newToken = ($this->refreshTokenCallback)();
				if (!is_string($newToken) || $newToken === '') {
					throw $e;
				}
				$this->applyBearerToken($newToken);
				return parent::send($request);
			} finally {
				$this->retrying = false;
			}
		}
	}

	private function applyBearerToken(string $token): void {
		/** @psalm-suppress InvalidArrayOffset */
		$curlType = $this->curlSettings[CURLOPT_HTTPAUTH] ?? 0;
		$curlType |= CURLAUTH_BEARER;
		$this->addCurlSetting(CURLOPT_HTTPAUTH, $curlType);
		$this->addCurlSetting(CURLOPT_XOAUTH2_BEARER, $token);
	}
}

/**
 * Class DAV
 *
 * @package OC\Files\Storage
 */
class DAV extends Common {
	/** @var string */
	protected $password;
	/** @var string */
	protected $user;
	protected ?int $authType = null;
	/** @var string */
	protected $host;
	/** @var bool */
	protected $secure;
	protected bool $verify;
	/** @var string */
	protected $root;
	/** @var string */
	protected $certPath;
	/** @var bool */
	protected $ready;
	/** The resolved bearer token for AUTH_BEARER (access token or exchanged token) */
	protected string $bearerToken = '';
	/** @var Client */
	protected $client;
	/** @var ArrayCache */
	protected $statCache;
	/** @var IClientService */
	protected $httpClientService;
	/** @var ICertificateManager */
	protected $certManager;
	protected LoggerInterface $logger;
	protected IEventLogger $eventLogger;
	protected IMimeTypeDetector $mimeTypeDetector;
	protected IOCMDiscoveryService $discoveryService;
	protected ISignatureManager $signatureManager;
	protected OCMSignatoryManager $signatoryManager;
	protected IAppConfig $appConfig;
	protected IURLGenerator $urlGenerator;

	/** @var int */
	private $timeout;
	private bool $allowLocalAddress;

	protected const PROPFIND_PROPS = [
		'{DAV:}getlastmodified',
		'{DAV:}getcontentlength',
		'{DAV:}getcontenttype',
		'{http://owncloud.org/ns}permissions',
		'{http://open-collaboration-services.org/ns}share-permissions',
		'{http://open-cloud-mesh.org/ns}share-permissions',
		'{DAV:}resourcetype',
		'{DAV:}getetag',
		'{DAV:}quota-available-bytes',
	];

	/**
	 * @param array $parameters
	 * @throws \Exception
	 */
	public function __construct(array $parameters) {
		$this->statCache = new ArrayCache();
		$this->httpClientService = Server::get(IClientService::class);
		if (isset($parameters['discoveryService'])) {
			$this->discoveryService = $parameters['discoveryService'];
		} else {
			$this->discoveryService = Server::get(IOCMDiscoveryService::class);
		}
		if (isset($parameters['host']) && isset($parameters['user']) && isset($parameters['password'])) {
			$host = $parameters['host'];
			//remove leading http[s], will be generated in createBaseUri()
			if (str_starts_with($host, 'https://')) {
				$host = substr($host, 8);
			} elseif (str_starts_with($host, 'http://')) {
				$host = substr($host, 7);
			}
			$this->host = $host;
			$this->user = $parameters['user'];
			$this->password = $parameters['password'];
			if (isset($parameters['authType'])) {
				$this->authType = $parameters['authType'];
			}
			if (isset($parameters['secure'])) {
				$this->verify = $parameters['verify'] ?? true;
				if (is_string($parameters['secure'])) {
					$this->secure = ($parameters['secure'] === 'true');
				} else {
					$this->secure = (bool)$parameters['secure'];
				}
			} else {
				$this->verify = false;
				$this->secure = false;
			}
			if ($this->secure === true) {
				// inject mock for testing
				$this->certManager = Server::get(ICertificateManager::class);
			}
			$this->root = rawurldecode($parameters['root'] ?? '/');
			$this->root = '/' . ltrim($this->root, '/');
			$this->root = rtrim($this->root, '/') . '/';
		} else {
			throw new \Exception('Invalid webdav storage configuration');
		}
		$this->logger = Server::get(LoggerInterface::class);
		$this->eventLogger = Server::get(IEventLogger::class);
		// This timeout value will be used for the download and upload of files
		$this->timeout = Server::get(IConfig::class)->getSystemValueInt('davstorage.request_timeout', IClient::DEFAULT_REQUEST_TIMEOUT);
		$this->allowLocalAddress = Server::get(IConfig::class)->getSystemValueBool('davstorage_allow_local_address', false);
		$this->mimeTypeDetector = Server::get(IMimeTypeDetector::class);
		$this->signatureManager = Server::get(ISignatureManager::class);
		$this->signatoryManager = Server::get(OCMSignatoryManager::class);
		$this->appConfig = Server::get(IAppConfig::class);
		$this->urlGenerator = Server::get(IURLGenerator::class);
	}

	protected function init(): void {
		if ($this->ready) {
			return;
		}
		$this->ready = true;

		// For Basic auth, the share token is kept as the user name
		$token = $this->user;
		// If using Bearer auth, use stored access token or exchange refresh token for access token
		if ($this->authType !== null && ($this->authType & BearerAuthAwareSabreClient::AUTH_BEARER)) {
			// Check if we already have an access token stored (password field)
			if (!empty($this->password)) {
				$token = $this->password;
			} else {
				$token = $this->exchangeRefreshToken();
			}
			$this->bearerToken = $token;
		}

		$settings = [
			'baseUri' => $this->createBaseUri(),
			'userName' => $this->user,
			'password' => $this->password,
		];
		if ($this->authType !== null) {
			$settings['authType'] = $this->authType;
		}
		if ($this->isBearerAuth()) {
			// The Sabre client must authenticate with the resolved access token
			// (JWT), not the share token kept in the user name field.
			$settings['bearerToken'] = $this->bearerToken;
		}

		$proxy = Server::get(IConfig::class)->getSystemValueString('proxy', '');
		if ($proxy !== '') {
			$settings['proxy'] = $proxy;
		}

		$this->client = new BearerAuthAwareSabreClient($settings);
		$this->client->setThrowExceptions(true);

		$proxyExclude = Server::get(IConfig::class)->getSystemValue('proxyexclude', []);
		if ($proxyExclude !== []) {
			$this->client->addCurlSetting(CURLOPT_NOPROXY, implode(',', $proxyExclude));
		}

		if ($this->isBearerAuth()) {
			$this->client->setRefreshTokenCallback(fn (): ?string => $this->refreshAccessToken());
		}

		if ($this->secure === true) {
			if ($this->verify === false) {
				$this->client->addCurlSetting(CURLOPT_SSL_VERIFYPEER, false);
			}
			$certPath = $this->certManager->getAbsoluteBundlePath();
			if (file_exists($certPath)) {
				$this->certPath = $certPath;
			}
			if ($this->certPath) {
				$this->client->addCurlSetting(CURLOPT_CAINFO, $this->certPath);
			}
		}

		$lastRequestStart = 0;
		$this->client->on('beforeRequest', function (RequestInterface $request) use (&$lastRequestStart): void {
			$this->logger->debug('sending dav ' . $request->getMethod() . ' request to external storage: ' . $request->getAbsoluteUrl(), ['app' => 'dav']);
			$lastRequestStart = microtime(true);
			$this->eventLogger->start('fs:storage:dav:request', 'Sending dav request to external storage');
		});
		$this->client->on('afterRequest', function (RequestInterface $request) use (&$lastRequestStart): void {
			$elapsed = microtime(true) - $lastRequestStart;
			$this->logger->debug('dav ' . $request->getMethod() . ' request to external storage: ' . $request->getAbsoluteUrl() . ' took ' . round($elapsed * 1000, 1) . 'ms', ['app' => 'dav']);
			$this->eventLogger->end('fs:storage:dav:request');
		});
	}

	/**
	 * Exchange refresh token for access token via the remote server's token endpoint
	 *
	 * @return string The access token
	 * @throws StorageNotAvailableException If token exchange fails
	 */
	protected function exchangeRefreshToken(): string {
		try {
			$host = ($this->secure ? 'https://' : 'http://') . $this->host;
			$ocmProvider = $this->discoveryService->discover($host);
			$tokenEndpoint = $ocmProvider->getTokenEndPoint();

			if ($tokenEndpoint === '') {
				$this->logger->error('OCM provider response missing tokenEndPoint', ['app' => 'dav']);
				throw new StorageNotAvailableException('Could not discover token endpoint');
			}

			$client = $this->httpClientService->newClient();
			$clientId = parse_url($this->urlGenerator->getAbsoluteURL('/'), PHP_URL_HOST);
			$payload = [
				'grant_type' => 'authorization_code',
				'client_id' => $clientId,
				'code' => $this->user,  // refresh token is stored in user field
			];

			$options = [
				'body' => http_build_query($payload),
				'headers' => [
					'Content-Type' => 'application/x-www-form-urlencoded',
				],
				'timeout' => 10,
				'connect_timeout' => 10,
				'nextcloud' => ['allow_local_address' => $this->allowLocalAddress],
			];

			try {
				$options = $this->signatureManager->signOutgoingRequestIClientPayload(
					$this->signatoryManager,
					$options,
					'post',
					$tokenEndpoint
				);
				$this->logger->debug('Token request signed successfully', ['app' => 'dav']);
			} catch (\Exception $e) {
				$this->logger->error('Failed to sign token request', [
					'app' => 'dav',
					'exception' => $e,
					'endpoint' => $tokenEndpoint,
				]);
				throw new StorageNotAvailableException('Could not sign token request: ' . $e->getMessage());
			}

			$response = $client->post($tokenEndpoint, $options);

			$statusCode = $response->getStatusCode();
			if ($statusCode !== 200) {
				$this->logger->error('Token exchange returned unexpected HTTP status', [
					'app' => 'dav',
					'status' => $statusCode,
				]);
				throw new StorageNotAvailableException('Could not obtain access token: unexpected HTTP status ' . $statusCode);
			}

			$data = json_decode($response->getBody(), true);

			if (!is_array($data)) {
				$this->logger->error('Token exchange response is not valid JSON', ['app' => 'dav']);
				throw new StorageNotAvailableException('Could not obtain access token: invalid response format');
			}

			$accessToken = $data['access_token'] ?? null;
			$tokenType = $data['token_type'] ?? null;

			if (!is_string($accessToken) || $accessToken === '') {
				$this->logger->error('Token exchange response missing or invalid access_token', ['app' => 'dav']);
				throw new StorageNotAvailableException('Could not obtain access token: missing access_token field');
			}

			if (!is_string($tokenType) || strtolower($tokenType) !== 'bearer') {
				$this->logger->error('Token exchange response has unexpected token_type', [
					'app' => 'dav',
					'token_type' => $tokenType,
				]);
				throw new StorageNotAvailableException('Could not obtain access token: unexpected token_type');
			}

			$this->logger->debug('Successfully exchanged refresh token for access token', ['app' => 'dav']);
			return $accessToken;
		} catch (OCMProviderException|OCMArgumentException $e) {
			$this->logger->error('OCM provider response missing tokenEndPoint', ['app' => 'dav']);
			throw new StorageNotAvailableException('Could not discover token endpoint');
		} catch (StorageNotAvailableException $e) {
			throw $e;
		} catch (\Exception $e) {
			$this->logger->error('Error exchanging refresh token for access token: ' . $e->getMessage(), [
				'app' => 'dav',
				'exception' => $e,
			]);
			throw new StorageNotAvailableException('Could not obtain access token: ' . $e->getMessage());
		}
	}

	/**
	 * Check if bearer authentication is being used
	 */
	protected function isBearerAuth(): bool {
		return $this->authType !== null
			&& ($this->authType & BearerAuthAwareSabreClient::AUTH_BEARER);
	}

	/** Guard against re-entry while a Guzzle-path 401 is being recovered. */
	private bool $retryingAuth = false;

	/**
	 * Wrap a Guzzle-based operation with retry-on-401 using the bearer-token
	 * refresh. Sabre-based operations don't need this — {@see BearerAuthAwareSabreClient}
	 * handles 401 transparently on its own.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 * @throws \GuzzleHttp\Exception\ClientException
	 */
	protected function withAuthRetry(callable $operation): mixed {
		try {
			return $operation();
		} catch (\GuzzleHttp\Exception\ClientException $e) {
			if (!$this->isBearerAuth()
				|| $this->retryingAuth
				|| !($e->getResponse() instanceof ResponseInterface)
				|| $e->getResponse()->getStatusCode() !== 401) {
				throw $e;
			}
			$this->retryingAuth = true;
			try {
				if ($this->refreshAccessToken() === null) {
					throw $e;
				}
				return $operation();
			} finally {
				$this->retryingAuth = false;
			}
		}
	}

	/**
	 * Exchange the long-lived refresh token for a new short-lived access token
	 * and update {@see $bearerToken} (and the stored password so subsequent
	 * init() calls reuse the same token). Used as the refresh callback for the
	 * Sabre client and by {@see withAuthRetry} for the Guzzle paths.
	 *
	 * @return string|null new access token, or null if the exchange failed
	 */
	protected function refreshAccessToken(): ?string {
		$this->logger->debug('Bearer token expired, exchanging for a fresh access token', ['app' => 'dav']);
		try {
			$this->password = '';  // force a fresh exchange instead of reusing the expired one
			$newToken = $this->exchangeRefreshToken();
		} catch (\Exception $e) {
			$this->logger->warning('Failed to refresh bearer token: ' . $e->getMessage(), ['app' => 'dav', 'exception' => $e]);
			return null;
		}
		$this->bearerToken = $newToken;
		$this->password = $newToken;
		return $newToken;
	}

	/**
	 * Clear the stat cache
	 */
	public function clearStatCache(): void {
		$this->statCache->clear();
	}

	#[\Override]
	public function getId(): string {
		return 'webdav::' . $this->user . '@' . $this->host . '/' . $this->root;
	}

	public function createBaseUri(): string {
		$baseUri = 'http';
		if ($this->secure) {
			$baseUri .= 's';
		}
		$baseUri .= '://' . $this->host . $this->encodePath($this->root);
		return $baseUri;
	}

	#[\Override]
	public function mkdir(string $path): bool {
		$this->init();
		$path = $this->cleanPath($path);
		$result = $this->simpleResponse('MKCOL', $path, null, 201);
		if ($result) {
			$this->statCache->set($path, true);
		}
		return $result;
	}

	#[\Override]
	public function rmdir(string $path): bool {
		$this->init();
		$path = $this->cleanPath($path);
		// FIXME: some WebDAV impl return 403 when trying to DELETE
		// a non-empty folder
		$result = $this->simpleResponse('DELETE', $path . '/', null, 204);
		$this->statCache->clear($path . '/');
		$this->statCache->remove($path);
		return $result;
	}

	#[\Override]
	public function opendir(string $path) {
		$this->init();
		$path = $this->cleanPath($path);
		try {
			$content = $this->getDirectoryContent($path);
			$files = [];
			foreach ($content as $child) {
				$files[] = $child['name'];
			}
			return IteratorDirectory::wrap($files);
		} catch (\Exception $e) {
			$this->convertException($e, $path);
		}
		return false;
	}

	/**
	 * @return array<string>
	 */
	protected function getPropfindProperties(): array {
		$event = new BeforeRemotePropfindEvent(self::PROPFIND_PROPS);
		Server::get(IEventDispatcher::class)->dispatchTyped($event);
		return $event->getProperties();
	}

	/**
	 *  Get property value from cached PROPFIND response.
	 *  For accessing app-specific properties not included in getMetaData().
	 *
	 * @param string $path
	 * @param string $propertyName
	 * @return mixed
	 */
	public function getPropfindPropertyValue(string $path, string $propertyName): mixed {
		$path = $this->cleanPath($path);
		$propfindResponse = $this->statCache->get($path);

		if (!is_array($propfindResponse)) {
			return null;
		}

		return $propfindResponse[$propertyName] ?? null;
	}

	/**
	 * Propfind call with cache handling.
	 *
	 * First checks if information is cached.
	 * If not, request it from the server then store to cache.
	 *
	 * @param string $path path to propfind
	 *
	 * @return array|false propfind response or false if the entry was not found
	 *
	 * @throws ClientHttpException
	 */
	protected function propfind(string $path): array|false {
		$path = $this->cleanPath($path);
		$cachedResponse = $this->statCache->get($path);
		// we either don't know it, or we know it exists but need more details
		if (is_null($cachedResponse) || $cachedResponse === true) {
			$this->init();
			$response = false;
			try {
				$response = $this->client->propFind(
					$this->encodePath($path),
					$this->getPropfindProperties()
				);
				$this->statCache->set($path, $response);
			} catch (ClientHttpException $e) {
				if ($e->getHttpStatus() === 404 || $e->getHttpStatus() === 405) {
					$this->statCache->clear($path . '/');
					$this->statCache->set($path, false);
				} else {
					$this->convertException($e, $path);
				}
			} catch (\Exception $e) {
				$this->convertException($e, $path);
			}
		} else {
			$response = $cachedResponse;
		}
		return $response;
	}

	#[\Override]
	public function filetype(string $path): string|false {
		try {
			$response = $this->propfind($path);
			if ($response === false) {
				return false;
			}
			$responseType = [];
			if (isset($response['{DAV:}resourcetype'])) {
				/** @var ResourceType[] $response */
				$responseType = $response['{DAV:}resourcetype']->getValue();
			}
			return (count($responseType) > 0 && $responseType[0] === '{DAV:}collection') ? 'dir' : 'file';
		} catch (\Exception $e) {
			$this->convertException($e, $path);
		}
		return false;
	}

	#[\Override]
	public function file_exists(string $path): bool {
		try {
			$path = $this->cleanPath($path);
			$cachedState = $this->statCache->get($path);
			if ($cachedState === false) {
				// we know the file doesn't exist
				return false;
			} elseif (!is_null($cachedState)) {
				return true;
			}
			// need to get from server
			return ($this->propfind($path) !== false);
		} catch (\Exception $e) {
			$this->convertException($e, $path);
		}
		return false;
	}

	#[\Override]
	public function unlink(string $path): bool {
		$this->init();
		$path = $this->cleanPath($path);
		$result = $this->simpleResponse('DELETE', $path, null, 204);
		$this->statCache->clear($path . '/');
		$this->statCache->remove($path);
		return $result;
	}

	#[\Override]
	public function fopen(string $path, string $mode) {
		$this->init();
		$path = $this->cleanPath($path);
		switch ($mode) {
			case 'r':
			case 'rb':
				try {
					$response = $this->withAuthRetry(function () use ($path) {
						if ($this->authType === BearerAuthAwareSabreClient::AUTH_BEARER) {
							$auth = [];
							$headers = ['Authorization' => 'Bearer ' . $this->bearerToken];
						} else {
							$auth = [$this->user, $this->password];
							$headers = [];
						}
						return $this->httpClientService
							->newClient()
							->get($this->createBaseUri() . $this->encodePath($path), [
								'headers' => $headers,
								'auth' => $auth,
								'stream' => true,
								// set download timeout for users with slow connections or large files
								'timeout' => $this->timeout,
								'verify' => $this->verify,
								'nextcloud' => ['allow_local_address' => $this->allowLocalAddress],
							]);
					});
				} catch (\GuzzleHttp\Exception\ClientException $e) {
					if ($e->getResponse() instanceof ResponseInterface
						&& $e->getResponse()->getStatusCode() === 404) {
						return false;
					}
					throw $e;
				}

				if ($response->getStatusCode() !== Http::STATUS_OK) {
					if ($response->getStatusCode() === Http::STATUS_LOCKED) {
						throw new LockedException($path);
					} else {
						$this->logger->error('Guzzle get returned status code ' . $response->getStatusCode(), ['app' => 'webdav client']);
					}
				}

				$content = $response->getBody();

				if ($content === null || is_string($content)) {
					return false;
				}

				return $content;
			case 'w':
			case 'wb':
			case 'a':
			case 'ab':
			case 'r+':
			case 'w+':
			case 'wb+':
			case 'a+':
			case 'x':
			case 'x+':
			case 'c':
			case 'c+':
				//emulate these
				$tempManager = Server::get(ITempManager::class);
				if (strrpos($path, '.') !== false) {
					$ext = substr($path, strrpos($path, '.'));
				} else {
					$ext = '';
				}
				if ($this->file_exists($path)) {
					if (!$this->isUpdatable($path)) {
						return false;
					}
					if ($mode === 'w' || $mode === 'w+') {
						$tmpFile = $tempManager->getTemporaryFile($ext);
					} else {
						$tmpFile = $this->getCachedFile($path);
					}
				} else {
					if (!$this->isCreatable(dirname($path))) {
						return false;
					}
					$tmpFile = $tempManager->getTemporaryFile($ext);
				}
				$handle = fopen($tmpFile, $mode);
				return CallbackWrapper::wrap($handle, null, null, function () use ($path, $tmpFile): void {
					$this->writeBack($tmpFile, $path);
				});
		}

		return false;
	}

	public function writeBack(string $tmpFile, string $path): void {
		$this->uploadFile($tmpFile, $path);
		unlink($tmpFile);
	}

	#[\Override]
	public function free_space(string $path): int|float|false {
		$this->init();
		$path = $this->cleanPath($path);
		try {
			$response = $this->propfind($path);
			if ($response === false) {
				return FileInfo::SPACE_UNKNOWN;
			}
			if (isset($response['{DAV:}quota-available-bytes'])) {
				return Util::numericToNumber($response['{DAV:}quota-available-bytes']);
			} else {
				return FileInfo::SPACE_UNKNOWN;
			}
		} catch (\Exception $e) {
			return FileInfo::SPACE_UNKNOWN;
		}
	}

	#[\Override]
	public function touch(string $path, ?int $mtime = null): bool {
		$this->init();
		if (is_null($mtime)) {
			$mtime = time();
		}
		$path = $this->cleanPath($path);

		// if file exists, update the mtime, else create a new empty file
		if ($this->file_exists($path)) {
			try {
				$this->statCache->remove($path);
				$this->client->proppatch($this->encodePath($path), ['{DAV:}lastmodified' => $mtime]);
				// non-owncloud clients might not have accepted the property, need to recheck it
				$response = $this->client->propfind($this->encodePath($path), ['{DAV:}getlastmodified'], 0);
				if (isset($response['{DAV:}getlastmodified'])) {
					$remoteMtime = strtotime($response['{DAV:}getlastmodified']);
					if ($remoteMtime !== $mtime) {
						// server has not accepted the mtime
						return false;
					}
				}
			} catch (ClientHttpException $e) {
				if ($e->getHttpStatus() === 501) {
					return false;
				}
				$this->convertException($e, $path);
				return false;
			} catch (\Exception $e) {
				$this->convertException($e, $path);
				return false;
			}
		} else {
			$this->file_put_contents($path, '');
		}
		return true;
	}

	#[\Override]
	public function file_put_contents(string $path, mixed $data): int|float|false {
		$path = $this->cleanPath($path);
		$result = parent::file_put_contents($path, $data);
		$this->statCache->remove($path);
		return $result;
	}

	protected function uploadFile(string $path, string $target): void {
		$this->init();

		// invalidate
		$target = $this->cleanPath($target);
		$this->statCache->remove($target);

		$this->withAuthRetry(function () use ($path, $target): void {
			$source = fopen($path, 'r');
			$auth = [$this->user, $this->password];
			$headers = [];
			if ($this->authType === BearerAuthAwareSabreClient::AUTH_BEARER) {
				$auth = [];
				$headers = ['Authorization' => 'Bearer ' . $this->bearerToken];
			}
			$this->httpClientService
				->newClient()
				->put($this->createBaseUri() . $this->encodePath($target), [
					'body' => $source,
					'headers' => $headers,
					'auth' => $auth,
					// set upload timeout for users with slow connections or large files
					'timeout' => $this->timeout,
					'verify' => $this->verify,
					'nextcloud' => ['allow_local_address' => $this->allowLocalAddress],
				]);
		});

		$this->removeCachedFile($target);
	}

	#[\Override]
	public function rename(string $source, string $target): bool {
		$this->init();
		$source = $this->cleanPath($source);
		$target = $this->cleanPath($target);
		try {
			// overwrite directory ?
			if ($this->is_dir($target)) {
				// needs trailing slash in destination
				$target = rtrim($target, '/') . '/';
			}
			$this->client->request(
				'MOVE',
				$this->encodePath($source),
				null,
				[
					'Destination' => $this->createBaseUri() . $this->encodePath($target),
				]
			);
			$this->statCache->clear($source . '/');
			$this->statCache->clear($target . '/');
			$this->statCache->set($source, false);
			$this->statCache->set($target, true);
			$this->removeCachedFile($source);
			$this->removeCachedFile($target);
			return true;
		} catch (ClientHttpException $e) {
			$this->convertException($e);
		} catch (\Exception $e) {
			$this->convertException($e);
		}
		return false;
	}

	#[\Override]
	public function copy(string $source, string $target): bool {
		$this->init();
		$source = $this->cleanPath($source);
		$target = $this->cleanPath($target);
		try {
			// overwrite directory ?
			if ($this->is_dir($target)) {
				// needs trailing slash in destination
				$target = rtrim($target, '/') . '/';
			}
			$this->client->request(
				'COPY',
				$this->encodePath($source),
				null,
				[
					'Destination' => $this->createBaseUri() . $this->encodePath($target),
				]
			);
			$this->statCache->clear($target . '/');
			$this->statCache->set($target, true);
			$this->removeCachedFile($target);
			return true;
		} catch (ClientHttpException $e) {
			$this->convertException($e);
		} catch (\Exception $e) {
			$this->convertException($e);
		}
		return false;
	}

	#[\Override]
	public function getMetaData(string $path): ?array {
		if (Filesystem::isFileBlacklisted($path)) {
			throw new ForbiddenException('Invalid path: ' . $path, false);
		}
		$response = $this->propfind($path);
		if (!$response) {
			return null;
		} else {
			return $this->getMetaFromPropfind($path, $response);
		}
	}

	/**
	 * Get the ETag to store in the file cache from a PROPFIND response
	 *
	 * Nextcloud hands the cached ETag to its own clients as a strong ETag, so a weak
	 * remote ETag (`W/"…"`, RFC 9110 section 8.8.3) is not passed through as is.
	 * Instead the cached ETag is derived from the weak value, the size and the
	 * modification time, so that a change in any of them gives a new ETag.
	 * Strong ETags are used without quotes, mapped to their MD5 when they don't fit
	 * the 40 character cache column.
	 *
	 * A weak ETag without a valid size or modification time still gives a stable
	 * cache ETag, so unchanged entries don't get a new ETag on every scan, but it is
	 * marked as not reliable: the weak value alone doesn't prove the content is unchanged.
	 *
	 * @return array{etag: string, reliable: bool}|null null if the response has no ETag
	 */
	private function getEtagFromPropfind(array $response): ?array {
		if (!isset($response['{DAV:}getetag'])) {
			return null;
		}
		$etag = $response['{DAV:}getetag'];

		if (!str_starts_with($etag, 'W/')) {
			$etag = trim($etag, '"');
			return ['etag' => strlen($etag) > 40 ? md5($etag) : $etag, 'reliable' => true];
		}

		$mtime = isset($response['{DAV:}getlastmodified']) ? strtotime($response['{DAV:}getlastmodified']) : false;
		if ($this->isCollection($response)) {
			// collections have no content length
			$size = '';
		} elseif (isset($response['{DAV:}getcontentlength']) && ctype_digit((string)$response['{DAV:}getcontentlength'])) {
			$size = (string)$response['{DAV:}getcontentlength'];
		} else {
			$size = null;
		}

		return [
			'etag' => md5(implode("\n", ['W', trim(substr($etag, 2), '"'), $size ?? '-', $mtime === false ? '-' : (string)$mtime])),
			'reliable' => $size !== null && $mtime !== false,
		];
	}

	private function isCollection(array $response): bool {
		if (!isset($response['{DAV:}resourcetype'])) {
			return false;
		}
		/** @var ResourceType $resourceType */
		$resourceType = $response['{DAV:}resourcetype'];
		$value = $resourceType->getValue();
		return count($value) > 0 && $value[0] === '{DAV:}collection';
	}

	private function getMetaFromPropfind(string $path, array $response): array {
		$etag = $this->getEtagFromPropfind($response)['etag'] ?? parent::getETag($path);

		$type = $this->isCollection($response) ? 'dir' : 'file';
		if ($type === 'dir') {
			$mimeType = 'httpd/unix-directory';
		} elseif (isset($response['{DAV:}getcontenttype'])) {
			$mimeType = $response['{DAV:}getcontenttype'];
		} else {
			$mimeType = $this->mimeTypeDetector->detectPath($path);
		}

		if (isset($response['{http://owncloud.org/ns}permissions'])) {
			$permissions = $this->parsePermissions($response['{http://owncloud.org/ns}permissions']);
		} elseif ($type === 'dir') {
			$permissions = Constants::PERMISSION_ALL;
		} else {
			$permissions = Constants::PERMISSION_ALL - Constants::PERMISSION_CREATE;
		}

		$mtime = isset($response['{DAV:}getlastmodified']) ? strtotime($response['{DAV:}getlastmodified']) : null;

		if ($type === 'dir') {
			$size = -1;
		} else {
			$size = Util::numericToNumber($response['{DAV:}getcontentlength'] ?? 0);
		}

		return [
			'name' => basename($path),
			'mtime' => $mtime,
			'storage_mtime' => $mtime,
			'size' => $size,
			'permissions' => $permissions,
			'etag' => $etag,
			'mimetype' => $mimeType,
		];
	}

	#[\Override]
	public function stat(string $path): array|false {
		$meta = $this->getMetaData($path);
		return $meta ?: false;
	}

	#[\Override]
	public function getMimeType(string $path): string|false {
		$meta = $this->getMetaData($path);
		return $meta ? $meta['mimetype'] : false;
	}

	#[\Override]
	public function cleanPath(string $path): string {
		if ($path === '') {
			return $path;
		}
		$path = Filesystem::normalizePath($path);
		// remove leading slash
		return substr($path, 1);
	}

	/**
	 * URL encodes the given path but keeps the slashes
	 *
	 * @param string $path to encode
	 * @return string encoded path
	 */
	protected function encodePath(string $path): string {
		// slashes need to stay
		return str_replace('%2F', '/', rawurlencode($path));
	}

	/**
	 * @return bool
	 * @throws StorageInvalidException
	 * @throws StorageNotAvailableException
	 */
	protected function simpleResponse(string $method, string $path, ?string $body, int $expected): bool {
		$path = $this->cleanPath($path);
		try {
			$response = $this->client->request($method, $this->encodePath($path), $body);
			return $response['statusCode'] === $expected;
		} catch (ClientHttpException $e) {
			if ($e->getHttpStatus() === 404 && $method === 'DELETE') {
				$this->statCache->clear($path . '/');
				$this->statCache->set($path, false);
				return false;
			}

			$this->convertException($e, $path);
		} catch (\Exception $e) {
			$this->convertException($e, $path);
		}
		return false;
	}

	/**
	 * check if curl is installed
	 */
	public static function checkDependencies(): bool {
		return true;
	}

	#[\Override]
	public function isUpdatable(string $path): bool {
		return (bool)($this->getPermissions($path) & Constants::PERMISSION_UPDATE);
	}

	#[\Override]
	public function isCreatable(string $path): bool {
		return (bool)($this->getPermissions($path) & Constants::PERMISSION_CREATE);
	}

	#[\Override]
	public function isSharable(string $path): bool {
		return (bool)($this->getPermissions($path) & Constants::PERMISSION_SHARE);
	}

	#[\Override]
	public function isDeletable(string $path): bool {
		return (bool)($this->getPermissions($path) & Constants::PERMISSION_DELETE);
	}

	#[\Override]
	public function getPermissions(string $path): int {
		$stat = $this->getMetaData($path);
		return $stat ? $stat['permissions'] : 0;
	}

	#[\Override]
	public function getETag(string $path): string|false {
		$meta = $this->getMetaData($path);
		return $meta ? $meta['etag'] : false;
	}

	/**
	 * @return int-mask-of<Constants::PERMISSION_*>
	 */
	protected function parsePermissions(string $permissionsString): int {
		$permissions = Constants::PERMISSION_READ;
		if (str_contains($permissionsString, 'R')) {
			$permissions |= Constants::PERMISSION_SHARE;
		}
		if (str_contains($permissionsString, 'D')) {
			$permissions |= Constants::PERMISSION_DELETE;
		}
		if (str_contains($permissionsString, 'W')) {
			$permissions |= Constants::PERMISSION_UPDATE;
		}
		if (str_contains($permissionsString, 'CK')) {
			$permissions |= Constants::PERMISSION_CREATE;
			$permissions |= Constants::PERMISSION_UPDATE;
		}
		return $permissions;
	}

	#[\Override]
	public function hasUpdated(string $path, int $time): bool {
		$this->init();
		$path = $this->cleanPath($path);
		try {
			// force refresh for $path
			$this->statCache->remove($path);
			$response = $this->propfind($path);
			if ($response === false) {
				if ($path === '') {
					// if root is gone it means the storage is not available
					throw new StorageNotAvailableException('root is gone');
				}
				return false;
			}
			if (isset($response['{DAV:}getetag'])) {
				$cachedData = $this->getCache()->get($path);
				['etag' => $etag, 'reliable' => $reliable] = $this->getEtagFromPropfind($response);
				if (!$reliable) {
					// weak ETag without valid size or modification time, so it can't tell whether the entry changed;
					// the scanner revalidates the entry and keeps the stable ETag if nothing else changed
					return true;
				}
				if (($cachedData === false) || (!empty($etag) && ($cachedData['etag'] !== $etag))) {
					return true;
				} elseif (isset($response['{http://open-collaboration-services.org/ns}share-permissions'])) {
					$sharePermissions = (int)$response['{http://open-collaboration-services.org/ns}share-permissions'];
					return $sharePermissions !== $cachedData['permissions'];
				} elseif (isset($response['{http://owncloud.org/ns}permissions'])) {
					$permissions = $this->parsePermissions($response['{http://owncloud.org/ns}permissions']);
					return $permissions !== $cachedData['permissions'];
				} else {
					return false;
				}
			} elseif (isset($response['{DAV:}getlastmodified'])) {
				$remoteMtime = strtotime($response['{DAV:}getlastmodified']);
				return $remoteMtime > $time;
			} else {
				// neither `getetag` nor `getlastmodified` is set
				return false;
			}
		} catch (ClientHttpException $e) {
			if ($e->getHttpStatus() === 405) {
				if ($path === '') {
					// if root is gone it means the storage is not available
					throw new StorageNotAvailableException(get_class($e) . ': ' . $e->getMessage());
				}
				return false;
			}
			$this->convertException($e, $path);
			return false;
		} catch (\Exception $e) {
			$this->convertException($e, $path);
			return false;
		}
	}

	/**
	 * Interpret the given exception and decide whether it is due to an
	 * unavailable storage, invalid storage or other.
	 * This will either throw StorageInvalidException, StorageNotAvailableException
	 * or do nothing.
	 *
	 * @param Exception $e sabre exception
	 * @param string $path optional path from the operation
	 *
	 * @throws StorageInvalidException if the storage is invalid, for example
	 *                                 when the authentication expired or is invalid
	 * @throws StorageNotAvailableException if the storage is not available,
	 *                                      which might be temporary
	 * @throws ForbiddenException if the action is not allowed
	 */
	protected function convertException(Exception $e, string $path = ''): void {
		$this->logger->debug($e->getMessage(), ['app' => 'files_external', 'exception' => $e]);
		if ($e instanceof ClientHttpException) {
			if ($e->getHttpStatus() === Http::STATUS_LOCKED) {
				throw new LockedException($path);
			}
			if ($e->getHttpStatus() === Http::STATUS_UNAUTHORIZED) {
				// either password was changed or was invalid all along
				throw new StorageInvalidException(get_class($e) . ': ' . $e->getMessage());
			} elseif ($e->getHttpStatus() === Http::STATUS_METHOD_NOT_ALLOWED) {
				// ignore exception for MethodNotAllowed, false will be returned
				return;
			} elseif ($e->getHttpStatus() === Http::STATUS_FORBIDDEN) {
				// The operation is forbidden. Fail somewhat gracefully
				throw new ForbiddenException(get_class($e) . ':' . $e->getMessage(), false);
			}
			throw new StorageNotAvailableException(get_class($e) . ': ' . $e->getMessage());
		} elseif ($e instanceof ClientException) {
			// connection timeout or refused, server could be temporarily down
			throw new StorageNotAvailableException(get_class($e) . ': ' . $e->getMessage());
		} elseif ($e instanceof \InvalidArgumentException) {
			// parse error because the server returned HTML instead of XML,
			// possibly temporarily down
			throw new StorageNotAvailableException(get_class($e) . ': ' . $e->getMessage());
		} elseif (($e instanceof StorageNotAvailableException) || ($e instanceof StorageInvalidException)) {
			// rethrow
			throw $e;
		}

		// TODO: only log for now, but in the future need to wrap/rethrow exception
	}

	#[\Override]
	public function getDirectoryContent(string $directory): \Traversable {
		$this->init();
		$directory = $this->cleanPath($directory);
		try {
			$responses = $this->client->propFind(
				$this->encodePath($directory),
				$this->getPropfindProperties(),
				1
			);

			array_shift($responses); //the first entry is the current directory
			if (!$this->statCache->hasKey($directory)) {
				$this->statCache->set($directory, true);
			}

			foreach ($responses as $file => $response) {
				$file = rawurldecode($file);
				$file = substr($file, strlen($this->root));
				$file = $this->cleanPath($file);
				$this->statCache->set($file, $response);
				yield $this->getMetaFromPropfind($file, $response);
			}
		} catch (ClientHttpException $e) {
			$this->convertException($e, $directory);
		} catch (\Exception $e) {
			$this->convertException($e, $directory);
		}
	}
}
