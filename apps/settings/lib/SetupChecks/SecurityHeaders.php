<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\SetupChecks;

use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\SetupCheck\CheckServerResponseTrait;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use Psr\Log\LoggerInterface;

class SecurityHeaders implements ISetupCheck {

	use CheckServerResponseTrait;

	public function __construct(
		protected IL10N $l10n,
		protected IConfig $config,
		protected IURLGenerator $urlGenerator,
		protected IClientService $clientService,
		protected LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'security';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('HTTP headers');
	}

	#[\Override]
	public function run(): SetupResult {
		$urls = [
			['get', $this->urlGenerator->linkToRoute('heartbeat'), [200]],
		];
		$securityHeaders = [
			'X-Content-Type-Options' => ['nosniff', null],
			'X-Robots-Tag' => ['noindex,nofollow', null],
			'X-Frame-Options' => ['sameorigin', 'deny'],
			'X-Permitted-Cross-Domain-Policies' => ['none', null],
		];

		// Normalize header values
		$normalize = static function (string $value): string {
			$values = array_map('trim', explode(',', strtolower($value)));
			sort($values);
			return implode(',', $values);
		};

		// These directives can safely co-exist
		$allowedRobotsDirectives = [
			'noindex',
			'nofollow',
			'noarchive',
			'nosnippet',
			'noimageindex',
			'notranslate',
		];

		foreach ($urls as [$verb,$url,$validStatuses]) {
			$works = null;
			foreach ($this->runRequest($verb, $url, [
				'httpErrors' => false,
				'httpsOnly' => true,
				'options' => ['allow_redirects' => ['protocols' => ['https']]],
			]) as $response) {
				// Check that the response status matches
				if (!in_array($response->getStatusCode(), $validStatuses, true)) {
					$works = false;
					continue;
				}
				$msg = '';
				$msgParameters = [];
				foreach ($securityHeaders as $header => [$expected, $accepted]) {
					$normalizedValue = $normalize($response->getHeader($header));
					$normalizedExpected = $normalize($expected);
					$normalizedAccepted = $accepted !== null ? $normalize($accepted) : null;

					if ($header === 'X-Robots-Tag') {
						// The header is commonly sent twice, by the web server and by PHP, so all lines are combined
						$lines = $this->getHeaderLines($response, $header);
						$isValid = $lines !== [];
						$directives = [];
						foreach ($lines as $line) {
							$lineDirectives = array_map('trim', explode(',', strtolower($line)));
							if (in_array('', $lineDirectives, true) || count($lineDirectives) !== count(array_unique($lineDirectives))) {
								$isValid = false;
							}
							$directives = array_merge($directives, $lineDirectives);
						}
						$isValid = $isValid
							&& array_diff($directives, $allowedRobotsDirectives) === []
							&& array_diff(['noindex', 'nofollow'], $directives) === [];
					} else {
						$isValid = $normalizedValue === $normalizedExpected;
					}

					if (!$isValid) {
						if ($normalizedAccepted !== null && $normalizedValue === $normalizedAccepted) {
							$msg .= $this->l10n->t(
								'- The `%1$s` HTTP header is not set to `%2$s`. Some features might not work correctly, as it is recommended to adjust this setting accordingly.',
								[$header, $expected]
							) . "\n";
						} else {
							$msg .= $this->l10n->t(
								'- The `%1$s` HTTP header is not set to `%2$s`. This is a potential security or privacy risk, as it is recommended to adjust this setting accordingly.',
								[$header, $expected]
							) . "\n";
						}
					}
				}

				$referrerPolicy = $response->getHeader('Referrer-Policy');
				if (!preg_match('/(no-referrer(-when-downgrade)?|strict-origin(-when-cross-origin)?|same-origin)(,|$)/', $referrerPolicy)) {
					$msg .= $this->l10n->t(
						'- The `%1$s` HTTP header is not set to `%2$s`, `%3$s`, `%4$s`, `%5$s` or `%6$s`. This can leak referer information. See the {w3c-recommendation}.',
						[
							'Referrer-Policy',
							'no-referrer',
							'no-referrer-when-downgrade',
							'strict-origin',
							'strict-origin-when-cross-origin',
							'same-origin',
						]
					) . "\n";
					$msgParameters['w3c-recommendation'] = [
						'type' => 'highlight',
						'id' => 'w3c-recommendation',
						'name' => 'W3C Recommendation',
						'link' => 'https://www.w3.org/TR/referrer-policy/',
					];
				}

				$transportSecurityValidity = $response->getHeader('Strict-Transport-Security');
				$minimumSeconds = 15552000;
				if (preg_match('/^max-age=(\d+)(;.*)?$/', $transportSecurityValidity, $m)) {
					$transportSecurityValidity = (int)$m[1];
					if ($transportSecurityValidity < $minimumSeconds) {
						$msg .= $this->l10n->t('- The `Strict-Transport-Security` HTTP header is not set to at least `%d` seconds (current value: `%d`). For enhanced security, it is recommended to use a long HSTS policy.', [$minimumSeconds, $transportSecurityValidity]) . "\n";
					}
				} elseif (!empty($transportSecurityValidity)) {
					$msg .= $this->l10n->t('- The `Strict-Transport-Security` HTTP header is malformed: `%s`. For enhanced security, it is recommended to enable HSTS.', [$transportSecurityValidity]) . "\n";
				} else {
					$msg .= $this->l10n->t('- The `Strict-Transport-Security` HTTP header is not set (should be at least `%d` seconds). For enhanced security, it is recommended to enable HSTS.', [$minimumSeconds]) . "\n";
				}

				if (!empty($msg)) {
					return SetupResult::warning(
						$this->l10n->t('Some headers are not set correctly on your instance') . "\n" . $msg,
						$this->urlGenerator->linkToDocs('admin-security'),
						$msgParameters,
					);
				}
				// Skip the other requests if one works
				$works = true;
				break;
			}
			// If 'works' is null then we could not connect to the server
			if ($works === null) {
				return SetupResult::info(
					$this->l10n->t('Could not check that your web server serves security headers correctly over HTTPS. Please check manually.'),
					$this->urlGenerator->linkToDocs('admin-security'),
				);
			}
			// Otherwise if we fail we can abort here
			if ($works === false) {
				return SetupResult::warning(
					$this->l10n->t('Could not check that your web server serves security headers correctly, unable to query `%s` over HTTPS.', [$url]),
					$this->urlGenerator->linkToDocs('admin-security'),
				);
			}
		}
		return SetupResult::success(
			$this->l10n->t('Your server is correctly configured to send security headers.')
		);
	}

	/**
	 * Values of all lines of a header, as the response may contain the same header more than once
	 *
	 * @return list<string>
	 */
	private function getHeaderLines(IResponse $response, string $name): array {
		$lines = [];
		foreach ($response->getHeaders() as $headerName => $values) {
			if (strcasecmp((string)$headerName, $name) === 0) {
				foreach ((array)$values as $value) {
					$lines[] = (string)$value;
				}
			}
		}
		return $lines;
	}
}
