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
use OCP\IPreview;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\Server;
use Sabre\DAV\Tree;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Test\TestCase;

class PluginTest extends TestCase {
	public static function userAgentProvider(): array {
		return [
			'modern client' => [false, 'attachment; filename="file.txt"; filename*=UTF-8\'\'file.txt'],
			'legacy client' => [true, 'attachment; filename="file.txt"'],
		];
	}

	#[DataProvider('userAgentProvider')]
	public function testAfterGetReplacesExistingContentDisposition(bool $isLegacyUserAgent, string $expected): void {
		$version = $this->createMock(IVersion::class);
		$version->method('getSourceFileName')
			->willReturn('file.txt');
		$versionFile = $this->createMock(VersionFile::class);
		$versionFile->method('getVersion')
			->willReturn($version);

		$tree = $this->createMock(Tree::class);
		$tree->method('getNodeForPath')
			->willReturn($versionFile);

		$request = $this->createMock(IRequest::class);
		$request->method('isUserAgent')
			->willReturn($isLegacyUserAgent);

		$plugin = new Plugin($request, $this->createMock(IPreview::class));
		$plugin->initialize(new Server($tree));

		$response = new Response();
		$response->addHeader('Content-Disposition', 'attachment; filename*=UTF-8\'\'1796643980; filename="1796643980"');

		$plugin->afterGet(new Request('GET', 'versions/test/versions/42/1796643980'), $response);

		$this->assertSame([$expected], $response->getHeaderAsArray('Content-Disposition'));
	}
}
