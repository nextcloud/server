<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Security\Normalizer;

use OC\Security\Normalizer\IpAddress;
use OCP\IConfig;
use OCP\Server;
use Test\TestCase;

class IpAddressTest extends TestCase {
	public static function subnetDataProvider(): array {
		return [
			[
				'64.233.191.254',
				'64.233.191.254/32',
			],
			[
				'192.168.0.123',
				'192.168.0.123/32',
			],
			[
				'::ffff:192.168.0.123',
				'192.168.0.123/32',
			],
			[
				'0:0:0:0:0:ffff:192.168.0.123',
				'192.168.0.123/32',
			],
			[
				'0:0:0:0:0:ffff:c0a8:7b',
				'192.168.0.123/32',
			],
			[
				'2001:0db8:0000:0000:0000:8a2e:0370:7334',
				'2001:db8::/56',
			],
			[
				'2001:db8:3333:4444:5555:6666:7777:8888',
				'2001:db8:3333:4400::/56',
			],
			[
				'::1234:5678',
				'::/56',
			],
			[
				'[::1]',
				'::/56',
			],
		];
	}

	/**
	 *
	 * @param string $input
	 * @param string $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('subnetDataProvider')]
	public function testGetSubnet($input, $expected): void {
		$this->assertSame($expected, (new IpAddress($input))->getSubnet());
	}

	public static function ipv6SubnetSizeProvider(): array {
		return [
			[32, '2001:db8::/32'],
			[33, '2001:db8:8000::/33'],
			[40, '2001:db8:ff00::/40'],
			[52, '2001:db8:ffff:f000::/52'],
			[56, '2001:db8:ffff:ff00::/56'],
			[60, '2001:db8:ffff:fff0::/60'],
			[63, '2001:db8:ffff:fffe::/63'],
			[64, '2001:db8:ffff:ffff::/64'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('ipv6SubnetSizeProvider')]
	public function testGetSubnetWithCustomIpv6SubnetSize(int $size, string $expected): void {
		$config = Server::get(IConfig::class);
		$previous = $config->getSystemValue('security.ipv6_normalized_subnet_size', null);
		$config->setSystemValue('security.ipv6_normalized_subnet_size', $size);
		try {
			$this->assertSame($expected, (new IpAddress('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'))->getSubnet());
		} finally {
			if ($previous === null) {
				$config->deleteSystemValue('security.ipv6_normalized_subnet_size');
			} else {
				$config->setSystemValue('security.ipv6_normalized_subnet_size', $previous);
			}
		}
	}

	public function testToString(): void {
		$this->assertSame('127.0.0.1', (string)(new IpAddress('127.0.0.1')));
	}
}
