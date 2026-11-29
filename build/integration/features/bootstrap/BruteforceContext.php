<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use Behat\Behat\Context\Context;
use Behat\Hook\AfterScenario;
use Behat\Hook\BeforeScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use GuzzleHttp\Client;
use PHPUnit\Framework\Assert;

class BruteforceContext implements Context {
	use OccRunner;

	private const ACCOUNT = 'admin';
	private const LOOPBACK_ADDRESSES = ['127.0.0.1', '::1'];

	private array $previousConfig = [];
	private ?string $appPassword = null;
	private ?int $tokenId = null;
	private int $status;
	private bool $protectionEnabled = false;

	public function __construct(
		private string $baseUrl,
	) {
	}

	#[BeforeScenario('@BruteforceProtection')]
	public function enableProtection(): void {
		if (($redisHost = getenv('TEST_REDIS_HOST')) !== false && $redisHost !== '') {
			$this->overrideConfig('redis', ['host' => $redisHost, 'port' => 6379]);
			$this->overrideConfig('memcache.distributed', '\OC\Memcache\Redis');
			$this->overrideConfig('auth.bruteforce.protection.force.database', false);
		}
		$this->overrideConfig('auth.bruteforce.protection.testing', true);
		$this->overrideConfig('auth.bruteforce.protection.enabled', true);
		$this->protectionEnabled = true;
		$this->resetAttempts();
	}

	#[AfterScenario('@BruteforceProtection')]
	public function restoreProtection(): void {
		try {
			if ($this->tokenId !== null) {
				$this->revokeAppPassword();
			}
		} finally {
			try {
				if ($this->protectionEnabled) {
					$this->resetAttempts();
				}
			} finally {
				foreach (array_reverse($this->previousConfig, true) as $key => $json) {
					if ($json === null) {
						$this->occ(['config:system:delete', $key]);
					} else {
						$this->occ(['config:system:set', $key, '--type=json', '--value=' . $json]);
					}
				}
			}
		}
	}

	#[Given('the admin has a WebDAV app password')]
	public function createAppPassword(): void {
		$name = 'behat-webdav-' . bin2hex(random_bytes(8));
		$output = $this->occ(['user:auth-tokens:add', '--no-interaction', '--name=' . $name, self::ACCOUNT]);
		$tokens = json_decode($this->occ(['user:auth-tokens:list', '--output=json', self::ACCOUNT]), true, flags: JSON_THROW_ON_ERROR);
		foreach ($tokens as $token) {
			if ($token['name'] === $name) {
				$this->tokenId = $token['id'];
				break;
			}
		}
		Assert::assertNotNull($this->tokenId, 'App password was not listed');
		Assert::assertSame(1, preg_match('/^([a-zA-Z0-9]{72})$/m', $output, $matches), 'App password was not returned');
		$this->appPassword = $matches[1];
	}

	#[When('the admin makes a WebDAV request with that app password')]
	public function makeRequest(): void {
		$baseUrl = getenv('TEST_SERVER_URL');
		$baseUrl = $baseUrl === false ? $this->baseUrl : substr($baseUrl, 0, -5);
		$this->status = (new Client())->request('PROPFIND', $baseUrl . '/remote.php/webdav/', [
			'auth' => [self::ACCOUNT, $this->appPassword],
			'headers' => ['Depth' => '0'],
			'http_errors' => false,
		])->getStatusCode();
	}

	#[When("the admin's WebDAV app password is revoked")]
	public function revokeAppPassword(): void {
		Assert::assertNotNull($this->tokenId);
		$this->occ(['user:auth-tokens:delete', self::ACCOUNT, (string)$this->tokenId]);
		$this->tokenId = null;
	}

	#[Then('the WebDAV app password request returns :status')]
	public function assertStatus(int $status): void {
		Assert::assertSame($status, $this->status);
	}

	#[Then('one failed WebDAV login is recorded')]
	public function assertAttempt(): void {
		$attempts = 0;
		foreach (self::LOOPBACK_ADDRESSES as $ip) {
			$result = json_decode($this->occ(['security:bruteforce:attempts', '--output=json', $ip, 'login']), true, flags: JSON_THROW_ON_ERROR);
			$attempts += $result['attempts'];
		}
		Assert::assertSame(1, $attempts);
	}

	private function resetAttempts(): void {
		foreach (self::LOOPBACK_ADDRESSES as $ip) {
			$this->occ(['security:bruteforce:reset', $ip]);
		}
	}

	private function overrideConfig(string $key, mixed $value): void {
		$previous = $this->occ([
			'config:system:get', '--output=json', $key, '--default-value',
		]);
		$this->previousConfig[$key] = $previous === 'null' ? null : $previous;
		$this->occ(['config:system:set', $key, '--type=json', '--value=' . json_encode($value, JSON_THROW_ON_ERROR)]);
	}

	private function occ(array $args): string {
		Assert::assertSame(0, $this->runOcc($args), 'occ ' . $args[0] . ' failed: ' . $this->lastStdErr);
		return trim($this->lastStdOut);
	}
}
