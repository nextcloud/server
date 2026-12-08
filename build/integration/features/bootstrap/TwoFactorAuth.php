<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use GuzzleHttp\Client;
use PHPUnit\Framework\Assert;

require __DIR__ . '/../../vendor/autoload.php';

/**
 * Steps for logins that are waiting for their second factor
 *
 * Needs the OccRunner, Auth and Sharing traits.
 */
trait TwoFactorAuth {
	private bool $twoFactorEnforced = false;
	/** @var array<string, string> */
	private array $appPasswords = [];

	#[Given('two-factor authentication is enforced for group :group')]
	public function twoFactorAuthenticationIsEnforcedForGroup(string $group): void {
		$this->enforceTwoFactorAuthentication(['--on', '--group', $group]);
	}

	/**
	 * The admin group stays excluded, the admin account is used for the setup and cleanup of scenarios
	 */
	#[Given('two-factor authentication is enforced for all users except group :group')]
	public function twoFactorAuthenticationIsEnforcedExceptForGroup(string $group): void {
		$this->enforceTwoFactorAuthentication(['--on', '--exclude', 'admin', '--exclude', $group]);
	}

	#[Given('two-factor authentication is not enforced')]
	public function twoFactorAuthenticationIsNotEnforced(): void {
		$this->enforceTwoFactorAuthentication(['--off']);
	}

	private function enforceTwoFactorAuthentication(array $options): void {
		$this->runOcc(array_merge(['twofactorauth:enforce'], $options));
		Assert::assertSame(0, $this->lastCode, $this->lastStdOut . $this->lastStdErr);
		$this->twoFactorEnforced = true;
	}

	#[AfterScenario]
	public function resetTwoFactorEnforcement(): void {
		if ($this->twoFactorEnforced) {
			$this->runOcc(['twofactorauth:enforce', '--off']);
			$this->twoFactorEnforced = false;
		}
		$this->appPasswords = [];
	}

	#[Given('user :user has an app password')]
	public function userHasAnAppPassword(string $user): void {
		putenv('NC_PASS=' . $this->regularUser);
		$this->runOcc(['user:auth-tokens:add', '--password-from-env', $user]);
		putenv('NC_PASS');
		Assert::assertSame(0, $this->lastCode, $this->lastStdOut . $this->lastStdErr);

		$lines = explode("\n", trim($this->lastStdOut));
		$this->appPasswords[$user] = end($lines);
	}

	#[When('requesting :url with :method using the app password of :user')]
	public function requestingWithAppPassword(string $url, string $method, string $user): void {
		$this->sendRequest($url, $method, 'basic ' . base64_encode($user . ':' . $this->appPasswords[$user]));
	}

	#[When('requesting :url with :method using the app password of :user and the browser session')]
	public function requestingWithAppPasswordAndBrowserSession(string $url, string $method, string $user): void {
		$this->sendRequest($url, $method, 'basic ' . base64_encode($user . ':' . $this->appPasswords[$user]), true);
	}

	#[When('submitting the login form as :user using the browser session')]
	public function submittingTheLoginFormAs(string $user): void {
		$this->submitLoginForm($user, []);
	}

	/**
	 * A timezone offset that is not valid UTF-8 makes saving the session fail
	 * after the session token of the login was created
	 */
	#[When('logging in using web as :user with a timezone offset that is not valid UTF-8')]
	public function loggingInUsingWebWithInvalidTimezoneOffset(string $user): void {
		$this->submitLoginForm($user, [
			'timezone' => 'Europe/Berlin',
			'timezone_offset' => "\xFF",
		]);
	}

	/**
	 * Submits the login form without following the redirect to the challenge
	 */
	private function submitLoginForm(string $user, array $formParams): void {
		$loginUrl = $this->getServerUrl() . '/index.php/login';
		$client = new Client();
		$this->extracRequestTokenFromResponse($client->get($loginUrl, ['cookies' => $this->cookieJar]));

		// Without http_errors the cookies of a failed login are kept
		$this->response = $client->post($loginUrl, [
			'form_params' => [
				'user' => $user,
				'password' => $this->regularUser,
				'requesttoken' => $this->requestToken,
			] + $formParams,
			'cookies' => $this->cookieJar,
			'headers' => ['Origin' => $this->getServerUrl()],
			'allow_redirects' => false,
			'http_errors' => false,
		]);
	}

	#[When('the password :password of the last link share is sent as an anonymous request using the browser session')]
	public function thePasswordOfTheLastLinkShareIsSent(string $password): void {
		$client = new Client();
		$authenticateUrl = $this->getServerUrl() . '/index.php/s/' . $this->lastShareData->data[0]->token . '/authenticate/showShare';
		// Keeps the request anonymous although the session cookie belongs to a login
		$headers = ['X-Nextcloud-Federation' => '1'];

		$this->extracRequestTokenFromResponse($client->get($authenticateUrl, [
			'cookies' => $this->cookieJar,
			'headers' => $headers,
		]));

		$this->response = $client->post($authenticateUrl, [
			'form_params' => [
				'password' => $password,
				'requesttoken' => $this->requestToken,
			],
			'cookies' => $this->cookieJar,
			'headers' => $headers + ['Origin' => $this->getServerUrl()],
			'allow_redirects' => false,
			'http_errors' => false,
		]);
	}

	#[Then('the response redirects to :path')]
	public function theResponseRedirectsTo(string $path): void {
		Assert::assertContains($this->response->getStatusCode(), [302, 303]);
		Assert::assertSame($path, parse_url($this->response->getHeaderLine('Location'), PHP_URL_PATH));
	}

	#[Then('the browser session has access to the account of :user')]
	public function theBrowserSessionHasAccessToTheAccountOf(string $user): void {
		Assert::assertSame($user, $this->getBrowserSessionUser(), 'The browser session is not logged in as ' . $user);
	}

	#[Then('the browser session has no access to the account of :user')]
	public function theBrowserSessionHasNoAccessToTheAccountOf(string $user): void {
		Assert::assertNotSame($user, $this->getBrowserSessionUser(), 'The browser session is logged in as ' . $user);
	}

	/**
	 * The user the browser session is fully logged in as, without following
	 * a redirect to a two-factor challenge
	 */
	private function getBrowserSessionUser(): ?string {
		$client = new Client();
		$this->response = $client->get($this->getServerUrl() . '/ocs/v2.php/cloud/user?format=json', [
			'cookies' => $this->cookieJar,
			'headers' => ['OCS-APIRequest' => 'true'],
			'allow_redirects' => false,
			'http_errors' => false,
		]);

		if ($this->response->getStatusCode() !== 200) {
			return null;
		}
		return json_decode($this->response->getBody()->getContents())->ocs->data->id;
	}

	private function getServerUrl(): string {
		return substr($this->baseUrl, 0, -5);
	}
}
