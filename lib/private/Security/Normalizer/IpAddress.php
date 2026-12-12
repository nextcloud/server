<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Security\Normalizer;

use OCP\IConfig;
use OCP\Server;

/**
 * Class IpAddress is used for normalizing IPv4 and IPv6 addresses in security
 * relevant contexts in Nextcloud.
 *
 * @package OC\Security\Normalizer
 */
class IpAddress {
	/**
	 * @param string $ip IP to normalize
	 */
	public function __construct(
		private string $ip,
	) {
	}

	/**
	 * Return the given subnet for an IPv6 address
	 * Rely on security.ipv6_normalized_subnet_size, defaults to 56
	 */
	private function getIPv6Subnet(string $ip): string {
		if (str_starts_with($ip, '[') && str_ends_with($ip, ']')) {
			$ip = substr($ip, 1, -1);
		}

		// Remove explicit interface if present (e.g., %enp2s0)
		$pos = strpos($ip, '%');
		if ($pos !== false) {
			$ip = substr($ip, 0, $pos);
		}

		$config = Server::get(IConfig::class);
		$maskSize = min(64, max(32, $config->getSystemValueInt('security.ipv6_normalized_subnet_size', 56)));

		$binary = inet_pton($ip);
		if ($binary === false) {
			return $ip . '/' . $maskSize;
		}

		// Build the network mask byte by byte (network order), so that prefix lengths
		// which are not a multiple of 8 set the *most* significant bits of the last
		// partial byte (e.g. /60 => ...:fff0 and not ...:ff0f).
		$mask = str_repeat("\xff", intdiv($maskSize, 8));
		$remainingBits = $maskSize % 8;
		if ($remainingBits > 0) {
			$mask .= chr((0xff << (8 - $remainingBits)) & 0xff);
		}
		$mask = str_pad($mask, 16, "\x00");

		return inet_ntop($binary & $mask) . '/' . $maskSize;
	}

	/**
	 * Returns the IPv4 address embedded in an IPv6 if applicable.
	 * The detected format is "::ffff:x.x.x.x" using the binary form.
	 *
	 * @return string|null embedded IPv4 string or null if none was found
	 */
	private function getEmbeddedIpv4(string $ipv6): ?string {
		$binary = inet_pton($ipv6);
		if ($binary === false) {
			return null;
		}

		$mask = inet_pton('::FFFF:FFFF');
		if (($binary & ~$mask) !== inet_pton('::FFFF:0.0.0.0')) {
			return null;
		}

		return inet_ntop(substr($binary, -4));
	}

	/**
	 * Gets either the /32 (IPv4) or the /56 (default for IPv6) subnet of an IP address
	 */
	public function getSubnet(): string {
		if (filter_var($this->ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			return $this->ip . '/32';
		}

		$ipv4 = $this->getEmbeddedIpv4($this->ip);
		if ($ipv4 !== null) {
			return $ipv4 . '/32';
		}

		return $this->getIPv6Subnet($this->ip);
	}

	/**
	 * Returns the specified IP address
	 */
	public function __toString(): string {
		return $this->ip;
	}
}
