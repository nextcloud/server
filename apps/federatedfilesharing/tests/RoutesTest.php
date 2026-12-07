<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FederatedFileSharing\Tests;

use OC\AppFramework\Routing\RouteParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Test\TestCase;

class RoutesTest extends TestCase {
	private function matcher(string $method): UrlMatcher {
		$routes = (new RouteParser())->parseOCSRoutes(require __DIR__ . '/../appinfo/routes.php', 'federatedfilesharing');

		return new UrlMatcher($routes, new RequestContext(method: $method));
	}

	public static function dataRevokePaths(): array {
		return [
			'revoke' => ['/cloud/shares/42/revoke'],
			// the path Notifications::sendRevokeShare() posts to
			'reshare undo' => ['/cloud/shares/42/reshare_undo'],
		];
	}

	#[DataProvider('dataRevokePaths')]
	public function testRevokePaths(string $path): void {
		$match = $this->matcher('POST')->match($path);

		$this->assertSame(['federatedfilesharing', 'RequestHandlerController', 'revoke'], $match['caller']);
		$this->assertSame('42', $match['id']);
	}

	#[DataProvider('dataRevokePaths')]
	public function testRevokePathsOnlyAcceptPost(string $path): void {
		$this->expectException(MethodNotAllowedException::class);

		$this->matcher('GET')->match($path);
	}
}
