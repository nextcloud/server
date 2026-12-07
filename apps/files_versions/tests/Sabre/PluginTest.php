<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Tests\Sabre;

use OCA\Files_Versions\Sabre\Plugin;
use OCA\Files_Versions\Sabre\VersionFile;
use OCA\Files_Versions\Versions\IVersion;
use OCA\Files_Versions\Versions\IVersionManager;
use OCP\IPreview;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\DAV\Server;
use Sabre\DAV\Tree;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Test\TestCase;

class PluginTest extends TestCase {
	private const PATH = 'versions/alice/versions/42/1700000000';

	private Server $server;
	private IRequest&MockObject $request;
	private Plugin $plugin;

	protected function setUp(): void {
		parent::setUp();

		$this->server = new Server($this->createMock(Tree::class));
		$this->request = $this->createMock(IRequest::class);
		$this->plugin = new Plugin($this->request, $this->createMock(IPreview::class));
		$this->plugin->initialize($this->server);

		$version = $this->createMock(IVersion::class);
		$version->method('getSourceFileName')
			->willReturn('report.md');
		$this->server->tree->method('getNodeForPath')
			->with(self::PATH)
			->willReturn(new VersionFile($version, $this->createMock(IVersionManager::class)));
	}

	public static function userAgentProvider(): array {
		return [
			'modern client' => [false, 'attachment; filename="report.md"; filename*=UTF-8\'\'report.md'],
			'legacy client' => [true, 'attachment; filename="report.md"'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'userAgentProvider')]
	public function testAfterGetReplacesContentDisposition(bool $isLegacyUserAgent, string $expected): void {
		$this->request->method('isUserAgent')
			->willReturn($isLegacyUserAgent);

		$response = new Response();
		$response->setHeader('Content-Disposition', 'attachment; filename*=UTF-8\'\'1700000000; filename="1700000000"');

		$this->plugin->afterGet(new Request('GET', '/' . self::PATH), $response);

		$this->assertSame([$expected], $response->getHeaderAsArray('Content-Disposition'));
	}
}
