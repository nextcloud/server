<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit;

use OCA\DAV\Connector\Sabre\PropfindCompressionPlugin;
use OCA\DAV\Server;
use OCP\IRequest;

/**
 * Class ServerTest
 *
 *
 * @package OCA\DAV\Tests\Unit
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class ServerTest extends \Test\TestCase {

	#[\PHPUnit\Framework\Attributes\TestWith([null, true], 'enabled by default')]
	#[\PHPUnit\Framework\Attributes\TestWith([true, true], 'explicitly enabled')]
	#[\PHPUnit\Framework\Attributes\TestWith([false, false], 'explicitly disabled')]
	public function testPropfindCompressionRegistration(?bool $configured, bool $expected): void {
		$this->overwriteSystemConfig('compression.enabled', $configured);
		$this->loginAsUser('admin');

		$server = new Server($this->createMock(IRequest::class), '/');

		$this->assertSame($expected, $server->server->getPlugin(PropfindCompressionPlugin::class) !== null);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesUris')]
	public function test(string $uri, array $plugins): void {
		/** @var IRequest | \PHPUnit\Framework\MockObject\MockObject $r */
		$r = $this->createMock(IRequest::class);
		$r->expects($this->any())->method('getRequestUri')->willReturn($uri);
		$this->loginAsUser('admin');
		$s = new Server($r, '/');
		$this->assertNotNull($s->server);
		foreach ($plugins as $plugin) {
			$this->assertNotNull($s->server->getPlugin($plugin));
		}
	}
	public static function providesUris(): array {
		return [
			'principals' => ['principals/users/admin', ['caldav', 'oc-resource-sharing', 'carddav']],
			'calendars' => ['calendars/admin', ['caldav', 'oc-resource-sharing']],
			'addressbooks' => ['addressbooks/admin', ['carddav', 'oc-resource-sharing']],
		];
	}
}
