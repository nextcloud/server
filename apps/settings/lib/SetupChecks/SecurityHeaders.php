<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\SetupChecks;

use GuzzleHttp\TransferStats;
use OCP\Http\Client\IClientService;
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
		$url = $this->urlGenerator->linkToRoute('heartbeat');
		$effectiveScheme = null;
		$requestOptions = [
			'httpErrors' => false,
			'options' => [
				'on_stats' => static function (TransferStats $stats) use (&$effectiveScheme): void {
					$effectiveScheme = $stats->getEffectiveUri()->getScheme();
				},
			],
		];
		$response = null;
		$receivedResponse = false;
		$httpsResponse = null;
		foreach ($this->runRequest('GET', $url, $requestOptions) as $candidate) {
			$receivedResponse = true;
			if ($candidate->getStatusCode() !== 200) {
				continue;
			}
			$response ??= $candidate;
			if ($effectiveScheme === 'https') {
				$httpsResponse = $candidate;
				break;
			}
		}

		if ($response === null) {
			if ($receivedResponse) {
				return SetupResult::warning(
					$this->l10n->t('Could not check that your web server serves security headers correctly, unable to query `%s`', [$url]),
					$this->urlGenerator->linkToDocs('admin-security'),
				);
			}
			return SetupResult::info(
				$this->l10n->t('Could not check that your web server serves security headers correctly. Please check manually.'),
				$this->urlGenerator->linkToDocs('admin-security'),
			);
		}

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

		$msg = '';
		$msgParameters = [];
		foreach ($securityHeaders as $header => [$expected, $accepted]) {
			$normalizedValue = $normalize($response->getHeader($header));
			$normalizedExpected = $normalize($expected);
			$normalizedAccepted = $accepted !== null ? $normalize($accepted) : null;

			if ($normalizedValue !== $normalizedExpected) {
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

		if ($httpsResponse !== null) {
			$transportSecurityValidity = $httpsResponse->getHeader('Strict-Transport-Security');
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
		} else {
			$hstsUnverified = $this->l10n->t('Could not verify the Strict-Transport-Security header because no successful HTTPS response was received.');
			if ($msg === '') {
				return SetupResult::info($hstsUnverified, $this->urlGenerator->linkToDocs('admin-security'));
			}
			$msg .= '- ' . $hstsUnverified . "\n";
		}

		if ($msg !== '') {
			return SetupResult::warning(
				$this->l10n->t('Some headers are not set correctly on your instance') . "\n" . $msg,
				$this->urlGenerator->linkToDocs('admin-security'),
				$msgParameters,
			);
		}

		return SetupResult::success(
			$this->l10n->t('Your server is correctly configured to send security headers.')
		);
	}
}
