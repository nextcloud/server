<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre;

use OCA\DAV\Connector\Sabre\Server;
use OCA\DAV\Tests\unit\Connector\Sabre\RequestTest\Sapi;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Test\TestCase;

class ServerTest extends TestCase {
	/**
	 * @return array{0: Server, 1: Sapi, 2: Response, 3: \Throwable|null}
	 */
	private function startFailingDownload(bool $headersAlreadySent): array {
		$server = new class extends Server {
			public bool $headersAlreadySent = false;

			#[\Override]
			protected function headersSent(): bool {
				return $this->headersAlreadySent;
			}
		};
		$server->headersAlreadySent = $headersAlreadySent;

		$request = new Request('GET', '/file.txt');
		$response = new Response(200, ['Content-Length' => '11'], 'partial');
		$sapi = new Sapi($request);
		$server->httpRequest = $request;
		$server->httpResponse = $response;
		$server->sapi = $sapi;
		$server->setBaseUri('/');

		$caught = null;
		$server->on('exception', function (\Throwable $exception) use (&$caught): void {
			$caught = $exception;
		});
		$server->on('method:GET', function (): void {
			throw new \RuntimeException('read failed');
		}, 200);

		$server->start();

		return [$server, $sapi, $response, $caught];
	}

	public function testExceptionBeforeOutputReturnsXmlError(): void {
		[, $sapi, , $caught] = $this->startFailingDownload(false);

		$this->assertInstanceOf(\RuntimeException::class, $caught);
		$this->assertSame('read failed', $caught->getMessage());

		$sentResponse = $sapi->getResponse();
		$this->assertNotNull($sentResponse);
		$this->assertSame(500, $sentResponse->getStatus());
		$this->assertStringContainsString('<d:error', $sentResponse->getBodyAsString());
		$this->assertStringContainsString('read failed', $sentResponse->getBodyAsString());
	}

	public function testExceptionAfterOutputDoesNotAppendXmlError(): void {
		[, $sapi, $response, $caught] = $this->startFailingDownload(true);

		$this->assertInstanceOf(\RuntimeException::class, $caught);
		$this->assertSame('read failed', $caught->getMessage());
		$this->assertNull($sapi->getResponse());
		$this->assertSame(200, $response->getStatus());
		$this->assertSame('partial', $response->getBodyAsString());
	}
}
