<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Http\Client;

use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\RequestOptions;
use OCP\IConfig;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Guzzle middleware for the "http_client_tls" system configuration
 *
 * The configuration maps hostnames to a client certificate and key.
 * Nextcloud presents them during the TLS handshake of matching HTTPS
 * requests. This allows talking to backends that require client
 * certificate authentication, without sending the certificates to
 * unrelated hosts.
 *
 * Example configuration:
 *
 *   $CONFIG = [
 *     'http_client_tls' => [
 *       'internal.example.com' => [
 *         'cert' => '/etc/nextcloud/certs/example.crt',
 *         'key' => '/etc/nextcloud/certs/example.key',
 *       ],
 *     ],
 *   ];
 *
 * The passphrase of an encrypted key can be given with "key_password".
 * A pattern either names a single host, or it starts with "*." and
 * matches all subdomains of the remaining name. The most specific
 * pattern wins. Host matching is case-insensitive. Certificates are
 * only applied to HTTPS requests. Options that the caller of a request
 * sets always take precedence over the configuration.
 */
class ClientTlsMiddleware {
	public function __construct(
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	public function __invoke(callable $handler): callable {
		return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
			$settings = $this->getClientTlsSettings($request);
			if ($settings !== null) {
				// Options of the caller always win over the configuration
				if (!array_key_exists(RequestOptions::CERT, $options)) {
					$options[RequestOptions::CERT] = $settings['cert'];
				}
				if (!array_key_exists(RequestOptions::SSL_KEY, $options)) {
					$options[RequestOptions::SSL_KEY] = $settings['key'];
				}
			}

			return $handler($request, $options);
		};
	}

	/**
	 * Look up the client certificate and key configured for the request host
	 *
	 * @return array{cert: string, key: string|array<array-key, string>}|null
	 */
	private function getClientTlsSettings(RequestInterface $request): ?array {
		if ($request->getUri()->getScheme() !== 'https') {
			return null;
		}

		$host = strtolower(rtrim($request->getUri()->getHost(), '.'));
		if ($host === '') {
			return null;
		}

		$config = $this->config->getSystemValue('http_client_tls', []);
		if (!is_array($config)) {
			$this->logger->warning('Invalid system configuration value for "http_client_tls", it has to be an array', ['app' => 'http_client']);
			return null;
		}

		$entry = $this->findEntry($config, $host);
		if ($entry === null) {
			return null;
		}

		return $this->buildSettings($host, $entry);
	}

	/**
	 * Find the configuration entry that matches the host most specifically
	 *
	 * @param array<array-key, mixed> $config
	 * @return array<string, mixed>|null
	 */
	private function findEntry(array $config, string $host): ?array {
		$best = null;
		$bestScore = -1;

		foreach ($config as $pattern => $entry) {
			if (!is_string($pattern) || !is_array($entry)) {
				continue;
			}

			$pattern = strtolower(trim($pattern));
			if ($pattern === $host) {
				$score = PHP_INT_MAX;
			} elseif (str_starts_with($pattern, '*.') && str_ends_with($host, substr($pattern, 1))) {
				$score = strlen($pattern);
			} else {
				continue;
			}

			if ($score > $bestScore) {
				$best = $entry;
				$bestScore = $score;
			}
		}

		return $best;
	}

	/**
	 * Validate one configuration entry
	 *
	 * @param array<string, mixed> $entry
	 * @return array{cert: string, key: string|array}|null
	 */
	private function buildSettings(string $host, array $entry): ?array {
		$cert = $entry['cert'] ?? null;
		$key = $entry['key'] ?? null;
		$password = $entry['key_password'] ?? null;

		if (!is_string($cert) || $cert === '' || !is_string($key) || $key === '') {
			$this->logger->warning('Invalid "http_client_tls" entry for host "{host}", "cert" and "key" have to be non-empty strings', ['app' => 'http_client', 'host' => $host]);
			return null;
		}

		if ($password !== null && !is_string($password)) {
			$this->logger->warning('Invalid "http_client_tls" entry for host "{host}", "key_password" has to be a string', ['app' => 'http_client', 'host' => $host]);
			return null;
		}

		return [
			'cert' => $cert,
			'key' => $password === null ? $key : [$key, $password],
		];
	}
}
