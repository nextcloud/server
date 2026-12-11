<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\Tests\SetupChecks;

use OCA\Settings\SetupChecks\HttpsUrlGeneration;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class HttpsUrlGenerationTest extends TestCase {
	private IL10N&MockObject $l10n;
	private IURLGenerator&MockObject $urlGenerator;
	private IRequest&MockObject $request;
	private HttpsUrlGeneration $check;
	private bool $originalCli;

	protected function setUp(): void {
		parent::setUp();

		$this->originalCli = \OC::$CLI;
		\OC::$CLI = false;

		$this->l10n = $this->createMock(IL10N::class);
		$this->l10n->method('t')
			->willReturnArgument(0);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->urlGenerator->method('linkToDocs')
			->willReturn('https://docs.nextcloud.com');
		$this->request = $this->createMock(IRequest::class);

		$this->check = new HttpsUrlGeneration(
			$this->l10n,
			$this->urlGenerator,
			$this->request,
		);
	}

	protected function tearDown(): void {
		\OC::$CLI = $this->originalCli;
		parent::tearDown();
	}

	#[DataProvider(methodName: 'dataInsecureHttpHosts')]
	public function testInsecureHttpHosts(string $host, string $expectedSeverity): void {
		$this->request->method('getServerProtocol')
			->willReturn('http');
		$this->request->method('getInsecureServerHost')
			->willReturn($host);

		$this->assertSame($expectedSeverity, $this->check->run()->getSeverity());
	}

	public static function dataInsecureHttpHosts(): array {
		return [
			'localhost' => ['localhost', SetupResult::INFO],
			'localhost with port' => ['localhost:8080', SetupResult::INFO],
			'localhost uppercase' => ['LOCALHOST:8080', SetupResult::INFO],
			'ipv4 loopback' => ['127.0.0.1', SetupResult::INFO],
			'ipv4 loopback with port' => ['127.0.0.1:8080', SetupResult::INFO],
			'ipv6 loopback' => ['::1', SetupResult::INFO],
			'ipv6 loopback with brackets' => ['[::1]', SetupResult::INFO],
			'ipv6 loopback with brackets and port' => ['[::1]:8080', SetupResult::INFO],
			'onion domain' => ['example.onion', SetupResult::INFO],
			'onion domain with port' => ['example.onion:80', SetupResult::INFO],
			'public domain' => ['example.com', SetupResult::ERROR],
			'public domain with port' => ['example.com:8080', SetupResult::ERROR],
			'onion subdomain of public domain' => ['sub.onion.example.com', SetupResult::ERROR],
			'empty host' => ['', SetupResult::ERROR],
		];
	}

	public function testHttpsWithHttpsUrlGeneration(): void {
		$this->request->method('getServerProtocol')
			->willReturn('https');
		$this->urlGenerator->method('getAbsoluteURL')
			->with('index.php')
			->willReturn('https://example.com/index.php');

		$this->assertSame(SetupResult::SUCCESS, $this->check->run()->getSeverity());
	}

	public function testHttpsWithHttpUrlGeneration(): void {
		$this->request->method('getServerProtocol')
			->willReturn('https');
		$this->urlGenerator->method('getAbsoluteURL')
			->with('index.php')
			->willReturn('http://example.com/index.php');

		$this->assertSame(SetupResult::WARNING, $this->check->run()->getSeverity());
	}

	public function testCliWithHttpUrlGeneration(): void {
		\OC::$CLI = true;
		$this->urlGenerator->method('getAbsoluteURL')
			->with('index.php')
			->willReturn('http://example.com/index.php');

		$this->assertSame(SetupResult::INFO, $this->check->run()->getSeverity());
	}
}
