<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
use Behat\Hook\AfterScenario;
use Behat\Hook\BeforeScenario;
use Behat\Step\Given;
use Behat\Step\When;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use PHPUnit\Framework\Assert;

require __DIR__ . '/autoload.php';

trait Auth {
	/** @var string */
	private $unrestrictedClientToken;
	/** @var string */
	private $restrictedClientToken;
	/** @var string */
	private $scopedClientToken;
	/** @var Client */
	private $client;
	/** @var string */
	private $responseXml;
	/** @var array<string, array{CookieJar, ?string}> */
	private array $storedBrowserSessions = [];
	/** @var list<list<string>> system config keys to delete after the scenario */
	private array $systemConfigToDelete = [];

	#[BeforeScenario]
	public function setUpScenario() {
		$this->client = new Client();
		$this->responseXml = '';
		$this->cookieJar = new CookieJar();
		$this->storedBrowserSessions = [];
	}

	#[AfterScenario]
	public function deleteSystemConfigOfScenario(): void {
		foreach (array_reverse($this->systemConfigToDelete) as $keys) {
			$this->runOcc(['config:system:delete', ...$keys]);
		}
		$this->systemConfigToDelete = [];
	}

	#[When('requesting :url with :method')]
	public function requestingWith($url, $method) {
		$this->sendRequest($url, $method);
	}

	private function sendRequest($url, $method, $authHeader = null, $useCookies = false) {
		$fullUrl = substr($this->baseUrl, 0, -5) . $url;
		try {
			if ($useCookies) {
				$options = [
					'cookies' => $this->cookieJar,
				];
			} else {
				$options = [];
			}
			if ($authHeader) {
				$options['headers'] = [
					'Authorization' => $authHeader
				];
			}
			$options['headers']['OCS_APIREQUEST'] = 'true';
			$options['headers']['requesttoken'] = $this->requestToken;
			$this->response = $this->client->request($method, $fullUrl, $options);
		} catch (ClientException $ex) {
			$this->response = $ex->getResponse();
		} catch (ServerException $ex) {
			$this->response = $ex->getResponse();
		}
	}

	#[When('the CSRF token is extracted from the previous response')]
	public function theCsrfTokenIsExtractedFromThePreviousResponse() {
		$this->requestToken = substr(preg_replace('/(.*)data-requesttoken="(.*)">(.*)/sm', '\2', $this->response->getBody()->getContents()), 0, 89);
	}

	/**
	 * @param bool $loginViaWeb
	 * @return object
	 */
	private function createClientToken($loginViaWeb = true) {
		if ($loginViaWeb) {
			$this->loggingInUsingWebAs('user0');
		}

		$fullUrl = substr($this->baseUrl, 0, -5) . '/index.php/settings/personal/authtokens';
		$client = new Client();
		$options = [
			'auth' => [
				'user0',
				$loginViaWeb ? '123456' : $this->restrictedClientToken,
			],
			'form_params' => [
				'requesttoken' => $this->requestToken,
				'name' => md5(microtime()),
			],
			'cookies' => $this->cookieJar,
		];

		try {
			$this->response = $client->request('POST', $fullUrl, $options);
		} catch (ClientException $ex) {
			$this->response = $ex->getResponse();
		} catch (ServerException $e) {
			$this->response = $e->getResponse();
		}
		return json_decode($this->response->getBody()->getContents());
	}

	#[Given('a new restricted client token is added')]
	public function aNewRestrictedClientTokenIsAdded() {
		$tokenObj = $this->createClientToken();
		$this->updateClientTokenScope($tokenObj->deviceToken->id, ['filesystem' => false]);
		$this->restrictedClientToken = $tokenObj->token;
	}

	#[Given('a new client token limited to :scopes is added')]
	public function aNewClientTokenLimitedToIsAdded(string $scopes): void {
		$tokenObj = $this->createClientToken();
		$this->updateClientTokenScope($tokenObj->deviceToken->id, ['scopes' => explode(' ', $scopes)]);
		Assert::assertEquals(200, $this->response->getStatusCode());
		$this->scopedClientToken = $tokenObj->token;
	}

	private function updateClientTokenScope(int $id, array $scope): void {
		$fullUrl = substr($this->baseUrl, 0, -5) . '/index.php/settings/personal/authtokens/' . $id;
		$client = new Client();
		$options = [
			'auth' => ['user0', '123456'],
			'headers' => [
				'requesttoken' => $this->requestToken,
			],
			'json' => [
				'name' => md5(microtime()),
				'scope' => $scope,
			],
			'cookies' => $this->cookieJar,
		];
		$this->response = $client->request('PUT', $fullUrl, $options);
	}

	#[Given('a new unrestricted client token is added')]
	public function aNewUnrestrictedClientTokenIsAdded() {
		$this->unrestrictedClientToken = $this->createClientToken()->token;
	}

	#[When('a new unrestricted client token is added using restricted basic token auth')]
	public function aNewUnrestrictedClientTokenIsAddedUsingRestrictedBasicTokenAuth() {
		$this->createClientToken(false);
	}

	/**
	 *
	 * @param string $url
	 * @param string $method
	 */
	#[When('requesting :url with :method using basic auth')]
	public function requestingWithBasicAuth($url, $method) {
		$this->sendRequest($url, $method, 'basic ' . base64_encode('user0:123456'));
	}

	/**
	 *
	 * @param string $url
	 * @param string $method
	 */
	#[When('requesting :url with :method using unrestricted basic token auth')]
	public function requestingWithUnrestrictedBasicTokenAuth($url, $method) {
		$this->sendRequest($url, $method, 'basic ' . base64_encode('user0:' . $this->unrestrictedClientToken), true);
	}

	/**
	 *
	 * @param string $url
	 * @param string $method
	 */
	#[When('requesting :url with :method using restricted basic token auth')]
	public function requestingWithRestrictedBasicTokenAuth($url, $method) {
		$this->sendRequest($url, $method, 'basic ' . base64_encode('user0:' . $this->restrictedClientToken), true);
	}

	/**
	 * No cookies: the browser session that created the token would win over it
	 */
	#[When('requesting :url with :method using scoped basic token auth')]
	public function requestingWithScopedBasicTokenAuth(string $url, string $method): void {
		$this->sendRequest($url, $method, 'basic ' . base64_encode('user0:' . $this->scopedClientToken));
	}

	/**
	 *
	 * @param string $url
	 * @param string $method
	 */
	#[When('requesting :url with :method using an unrestricted client token')]
	public function requestingWithUsingAnUnrestrictedClientToken($url, $method) {
		$this->sendRequest($url, $method, 'Bearer ' . $this->unrestrictedClientToken);
	}

	/**
	 *
	 * @param string $url
	 * @param string $method
	 */
	#[When('requesting :url with :method using a restricted client token')]
	public function requestingWithUsingARestrictedClientToken($url, $method) {
		$this->sendRequest($url, $method, 'Bearer ' . $this->restrictedClientToken);
	}

	/**
	 *
	 * @param string $url
	 * @param string $method
	 */
	#[When('requesting :url with :method using browser session')]
	public function requestingWithBrowserSession($url, $method) {
		$this->sendRequest($url, $method, null, true);
	}

	/**
	 * @param bool $remember
	 */
	#[Given('a new browser session is started')]
	public function aNewBrowserSessionIsStarted($remember = false, string $password = '123456') {
		$baseUrl = substr($this->baseUrl, 0, -5);
		$loginUrl = $baseUrl . '/login';
		// Request a new session and extract CSRF token
		$client = new Client();
		$response = $client->get($loginUrl, [
			'cookies' => $this->cookieJar,
		]);
		$this->extracRequestTokenFromResponse($response);

		// Login and extract new token
		$client = new Client();
		$response = $client->post(
			$loginUrl, [
				'form_params' => [
					'user' => 'user0',
					'password' => $password,
					'rememberme' => $remember ? '1' : '0',
					'requesttoken' => $this->requestToken,
				],
				'cookies' => $this->cookieJar,
				'headers' => [
					'Origin' => $baseUrl,
				],
			]
		);
		$this->extracRequestTokenFromResponse($response);
	}

	#[Given('a new browser session is started with password :password')]
	public function aNewBrowserSessionIsStartedWithPassword(string $password): void {
		$this->aNewBrowserSessionIsStarted(false, $password);
	}

	#[Given('a new remembered browser session is started')]
	public function aNewRememberedBrowserSessionIsStarted() {
		$this->aNewBrowserSessionIsStarted(true);
	}

	#[Given('the cookie jar is reset')]
	public function theCookieJarIsReset() {
		$this->cookieJar = new CookieJar();
	}

	#[When('the session cookie expires')]
	public function whenTheSessionCookieExpires() {
		$this->cookieJar->clearSessionCookies();
	}

	#[Given('the browser session is stored as :name')]
	public function theBrowserSessionIsStoredAs(string $name): void {
		$this->storedBrowserSessions[$name] = [$this->cookieJar, $this->requestToken];
		$this->cookieJar = new CookieJar();
		$this->requestToken = null;
	}

	#[Given('the browser session :name is restored')]
	public function theBrowserSessionIsRestored(string $name): void {
		[$this->cookieJar, $this->requestToken] = $this->storedBrowserSessions[$name];
	}

	/**
	 * Configures memcache.local unless one is configured already: APCu when
	 * the PHP extension is loaded, otherwise Redis on localhost
	 */
	#[Given('a local memory cache is configured')]
	public function aLocalMemoryCacheIsConfigured(): void {
		$this->runOcc(['config:system:get', 'memcache.local']);
		if (trim($this->lastStdOut) !== '') {
			return;
		}

		if (extension_loaded('apcu')) {
			$this->runOcc(['config:system:set', 'memcache.local', '--value', '\\OC\\Memcache\\APCu']);
		} else {
			Assert::assertTrue(extension_loaded('redis'), 'Neither APCu nor Redis is available');
			$this->runOcc(['config:system:set', 'redis', 'host', '--value', 'localhost']);
			$this->runOcc(['config:system:set', 'redis', 'port', '--value', '6379', '--type', 'integer']);
			$this->systemConfigToDelete[] = ['redis'];
			$this->runOcc(['config:system:set', 'memcache.local', '--value', '\\OC\\Memcache\\Redis']);
		}
		Assert::assertSame(0, $this->lastCode, $this->lastStdErr);
		$this->systemConfigToDelete[] = ['memcache.local'];
	}

	#[When('the password is changed from :oldPassword to :newPassword using browser session')]
	public function thePasswordIsChangedUsingBrowserSession(string $oldPassword, string $newPassword): void {
		$fullUrl = substr($this->baseUrl, 0, -5) . '/index.php/settings/personal/changepassword';
		$this->response = $this->client->post($fullUrl, [
			'form_params' => [
				'oldpassword' => $oldPassword,
				'newpassword' => $newPassword,
			],
			'headers' => [
				'requesttoken' => $this->requestToken,
			],
			'cookies' => $this->cookieJar,
		]);
		$body = json_decode($this->response->getBody()->getContents(), true);
		Assert::assertSame('success', $body['status'] ?? null);
	}

	/**
	 * The next request with any auth token of the user checks the stored password again
	 */
	#[Given('the credential check of the tokens of :user is due')]
	public function theCredentialCheckOfTheTokensOfIsDue(string $user): void {
		$this->runOcc(['testing:reset-token-last-check', $user]);
		Assert::assertSame(0, $this->lastCode, $this->lastStdErr);
		if (extension_loaded('apcu')) {
			$this->client->get(substr($this->baseUrl, 0, -5) . '/apps/testing/clean_apcu_cache.php');
		}
	}
}
