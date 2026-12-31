<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Http\Client;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OC\Http\Client\ClientTlsMiddleware;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Test\TestCase;

class ClientTlsMiddlewareTest extends TestCase {
	private const CERT = '/etc/nextcloud/certs/example.crt';
	private const KEY = '/etc/nextcloud/certs/example.key';
	private const PASSWORD = 'secret';

	private MockHandler $handler;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->handler = new MockHandler();
	}

	/**
	 * @param array<string, mixed> $config
	 * @return array<string, mixed> The options the handler received
	 */
	private function send(string $uri, array $config = [], array $options = []): array {
		$middleware = new ClientTlsMiddleware(
			$this->configMock($config),
			new NullLogger(),
		);

		$middleware($this->handler)(new Request('GET', $uri), $options)->wait();

		return $this->handler->getLastOptions();
	}

	/**
	 * @param array<string, mixed> $config
	 */
	private function configMock(array $config): IConfig {
		$configMock = $this->createMock(IConfig::class);
		$configMock
			->method('getSystemValue')
			->with('http_client_tls', [])
			->willReturn($config);
		return $configMock;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function entry(?string $password = null): array {
		$entry = [
			'cert' => self::CERT,
			'key' => self::KEY,
		];
		if ($password !== null) {
			$entry['key_password'] = $password;
		}
		return $entry;
	}

	private function queueResponse(): void {
		$this->handler->append(new Response(200));
	}

	public function testRequestWithoutConfigurationIsPassedOnUnchanged(): void {
		$options = ['timeout' => 5];
		$this->queueResponse();

		$this->assertSame($options, $this->send('https://example.com', [], $options));
	}

	public function testMatchingHostAppliesCertAndKey(): void {
		$this->queueResponse();

		$received = $this->send('https://example.com', ['example.com' => $this->entry()]);

		$this->assertSame(self::CERT, $received['cert']);
		$this->assertSame(self::KEY, $received['ssl_key']);
	}

	public function testNonMatchingHostIsIgnored(): void {
		$this->queueResponse();

		$received = $this->send('https://example.com', ['other.com' => $this->entry()]);

		$this->assertArrayNotHasKey('cert', $received);
		$this->assertArrayNotHasKey('ssl_key', $received);
	}

	public function testSubdomainOfExactEntryIsIgnored(): void {
		$this->queueResponse();

		$received = $this->send('https://api.example.com', ['example.com' => $this->entry()]);

		$this->assertArrayNotHasKey('cert', $received);
	}

	public function testWildcardMatchesSubdomains(): void {
		$this->queueResponse();

		$received = $this->send('https://api.example.com', ['*.example.com' => $this->entry()]);

		$this->assertSame(self::CERT, $received['cert']);
		$this->assertSame(self::KEY, $received['ssl_key']);
	}

	public function testWildcardDoesNotMatchTheApexDomain(): void {
		$this->queueResponse();

		$received = $this->send('https://example.com', ['*.example.com' => $this->entry()]);

		$this->assertArrayNotHasKey('cert', $received);
	}

	public function testMostSpecificEntryWins(): void {
		$this->queueResponse();

		$received = $this->send('https://api.example.com', [
			'*.example.com' => [
				'cert' => '/wildcard.crt',
				'key' => '/wildcard.key',
			],
			'api.example.com' => $this->entry(),
		]);

		$this->assertSame(self::CERT, $received['cert']);
		$this->assertSame(self::KEY, $received['ssl_key']);
	}

	public function testLongerWildcardWins(): void {
		$this->queueResponse();

		$received = $this->send('https://api.example.com', [
			'*.com' => [
				'cert' => '/short.crt',
				'key' => '/short.key',
			],
			'*.example.com' => $this->entry(),
		]);

		$this->assertSame(self::CERT, $received['cert']);
	}

	public function testHostMatchingIsCaseInsensitive(): void {
		$this->queueResponse();

		$received = $this->send('https://API.Example.COM', ['api.example.com' => $this->entry()]);

		$this->assertSame(self::CERT, $received['cert']);
	}

	public function testTrailingDotInRequestHostStillMatches(): void {
		$this->queueResponse();

		$received = $this->send('https://example.com.', ['example.com' => $this->entry()]);

		$this->assertSame(self::CERT, $received['cert']);
	}

	public function testEncryptedKeyIsPassedWithPassword(): void {
		$this->queueResponse();

		$received = $this->send('https://example.com', ['example.com' => $this->entry(self::PASSWORD)]);

		$this->assertSame(self::CERT, $received['cert']);
		$this->assertSame([self::KEY, self::PASSWORD], $received['ssl_key']);
	}

	public function testHttpsOnly(): void {
		$this->queueResponse();

		$received = $this->send('http://example.com', ['example.com' => $this->entry()]);

		$this->assertArrayNotHasKey('cert', $received);
		$this->assertArrayNotHasKey('ssl_key', $received);
	}

	public function testRequestOptionsWinOverConfiguration(): void {
		$this->queueResponse();

		$received = $this->send('https://example.com', ['example.com' => $this->entry()], [
			'cert' => '/explicit.crt',
			'ssl_key' => '/explicit.key',
		]);

		$this->assertSame('/explicit.crt', $received['cert']);
		$this->assertSame('/explicit.key', $received['ssl_key']);
	}

	public function testOtherOptionsArePreserved(): void {
		$this->queueResponse();

		$received = $this->send('https://example.com', ['example.com' => $this->entry()], [
			'timeout' => 7,
			'headers' => ['Accept' => 'text/plain'],
		]);

		$this->assertSame(7, $received['timeout']);
		$this->assertSame(['Accept' => 'text/plain'], $received['headers']);
	}

	public static function provideInvalidEntries(): array {
		return [
			'missing cert' => [['key' => self::KEY]],
			'missing key' => [['cert' => self::CERT]],
			'empty cert' => [['cert' => '', 'key' => self::KEY]],
			'empty key' => [['cert' => self::CERT, 'key' => '']],
			'non string cert' => [['cert' => 42, 'key' => self::KEY]],
			'non string key' => [['cert' => self::CERT, 'key' => []]],
			'non string password' => [['cert' => self::CERT, 'key' => self::KEY, 'key_password' => 42]],
			'entry is not an array' => ['not an array'],
			'entry is null' => [null],
		];
	}

	#[DataProvider('provideInvalidEntries')]
	public function testInvalidEntryIsIgnored(mixed $entry): void {
		$this->queueResponse();

		$received = $this->send('https://example.com', ['example.com' => $entry]);

		$this->assertArrayNotHasKey('cert', $received);
		$this->assertArrayNotHasKey('ssl_key', $received);
	}

	public function testInvalidConfigValueIsIgnored(): void {
		$this->queueResponse();

		$received = $this->send('https://example.com', ['example.com' => 'broken']);

		$this->assertArrayNotHasKey('cert', $received);
	}

	public function testNonArrayConfigValueIsIgnored(): void {
		$configMock = $this->createMock(IConfig::class);
		$configMock
			->method('getSystemValue')
			->with('http_client_tls', [])
			->willReturn('broken');
		$middleware = new ClientTlsMiddleware($configMock, new NullLogger());

		$this->handler->append(new Response(200));
		$middleware($this->handler)(new Request('GET', 'https://example.com'), [])->wait();

		$this->assertSame([], $this->handler->getLastOptions());
	}

	public function testConfigIsNotReadForPlainHttp(): void {
		$configMock = $this->createMock(IConfig::class);
		$configMock
			->expects($this->never())
			->method('getSystemValue');
		$middleware = new ClientTlsMiddleware($configMock, new NullLogger());

		$this->handler->append(new Response(200));
		$middleware($this->handler)(new Request('GET', 'http://example.com'), []);
	}

	public function testInvalidEntryDoesNotAffectOtherHosts(): void {
		$this->queueResponse();

		$received = $this->send('https://other.com', [
			'example.com' => 'broken',
			'other.com' => $this->entry(),
		]);

		$this->assertSame(self::CERT, $received['cert']);
	}

	public function testEmptyPatternIsIgnored(): void {
		$this->queueResponse();

		$received = $this->send('https://example.com', ['' => $this->entry()]);

		$this->assertArrayNotHasKey('cert', $received);
	}

	public function testIntegerKeyPatternIsIgnored(): void {
		$this->queueResponse();

		$received = $this->send('https://127.0.0.1', [127 => $this->entry()]);

		$this->assertArrayNotHasKey('cert', $received);
	}

	public function testWildcardDoesNotMatchSuffixWithoutDomainSeparator(): void {
		$this->queueResponse();

		$received = $this->send('https://notexample.com', ['*.example.com' => $this->entry()]);

		$this->assertArrayNotHasKey('cert', $received);
	}

	public function testMiddlewareIsAppliedPerRequest(): void {
		$configMock = $this->configMock(['a.test' => $this->entry()]);
		$middleware = new ClientTlsMiddleware($configMock, new NullLogger());
		$handler = $middleware($this->handler);

		$this->handler->append(new Response(200));
		$handler(new Request('GET', 'https://a.test'), []);
		$this->assertSame(self::CERT, $this->handler->getLastOptions()['cert']);

		$this->handler->append(new Response(200));
		$handler(new Request('GET', 'https://b.test'), []);
		$this->assertArrayNotHasKey('cert', $this->handler->getLastOptions());
	}

	public function testPromiseResolvesToResponse(): void {
		$configMock = $this->configMock(['example.com' => $this->entry()]);
		$middleware = new ClientTlsMiddleware($configMock, new NullLogger());

		$this->handler->append(new Response(418));
		$response = $middleware($this->handler)(new Request('GET', 'https://example.com'), [])->wait();

		$this->assertSame(418, $response->getStatusCode());
	}
}
