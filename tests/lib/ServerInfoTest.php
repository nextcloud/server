<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OC\ServerInfo;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

class ServerInfoTest extends TestCase {
	private ServerInfo $serverInfo;
	private IConfig&MockObject $config;

	public function setUp(): void {
		parent::setUp();
		$this->config = $this->getAutoMock(IConfig::class);
		$this->serverInfo = new ServerInfo($this->config);
	}

	#[DataProvider('expectedServerIds')]
	public function testGetServerId(int $config, int $expected): void {
		$this->config->expects($this->once())->method('getSystemValueInt')->with('serverid', -1)->willReturn($config);
		parent::setUp();
		$serverId = $this->serverInfo->getServerId();
		$this->assertEquals($expected, $serverId);
	}

	public static function expectedServerIds(): array {
		$generatedServerId = PHP_INT_SIZE === 8
			? hexdec(hash('xxh32', gethostname()))
			// Makes sure it doesn't overflow 32 bits int
			: hexdec(substr(hash('xxh32', gethostname()), -3));

		return [
			[0, 0],
			[42, 42],
			[511, 511],
			// Auto-generated from hostname
			[-1, $generatedServerId & 0x1FF],
			// Overflows (should not happen)
			[512, 0],
			[865765, 485],
		];
	}
}
