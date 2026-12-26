<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\AppFramework\Http\Attributes;

use Attribute;
use OC\AppFramework\Utility\QueryNotFoundException;
use OCA\Federation\TrustedServers;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\Federation\ICloudIdManager;
use OCP\IRequest;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Server;

/**
 * Attribute for controller methods that want to limit the times a not logged-in
 * guest can call the endpoint in a given time period.
 *
 * Unlike regular AnonRateLimit, signed requests from trusted servers are excluded from the rate limit.
 */
#[Attribute(Attribute::TARGET_METHOD)]
class FederationRateLimit extends AnonRateLimit {
	private readonly IOCMDiscoveryService $discoveryService;
	private readonly ICloudIdManager $cloudIdManager;
	private readonly ?TrustedServers $trustedServers;

	public function __construct(int $limit, int $period) {
		parent::__construct($limit, $period);

		$this->discoveryService = Server::get(IOCMDiscoveryService::class);
		$this->cloudIdManager = Server::get(ICloudIdManager::class);
		try {
			$this->trustedServers = Server::get(TrustedServers::class);
		} catch (QueryNotFoundException) {
			$this->trustedServers = null;
		}
	}

	#[\Override]
	public function shouldApply(IRequest $request): bool {
		if ($this->trustedServers === null) {
			return true;
		}

		$owner = $request->getParam('owner');
		if (!is_string($owner)) {
			return true;
		}

		// Checked before the signature, so requests from other servers count without any remote lookup
		try {
			$remote = $this->cloudIdManager->resolveCloudId(trim($owner, '@'))->getRemote();
		} catch (\InvalidArgumentException) {
			return true;
		}
		if (!$this->trustedServers->isTrustedServer($remote)) {
			return true;
		}

		try {
			$signedRequest = $this->discoveryService->getIncomingSignedRequest($owner);
			if (!$signedRequest) {
				return true;
			}
			return !$this->trustedServers->isTrustedServer($signedRequest->getOrigin());
		} catch (\Exception) {
			// no or invalid signature, or unresolvable origin
			return true;
		}
	}
}
