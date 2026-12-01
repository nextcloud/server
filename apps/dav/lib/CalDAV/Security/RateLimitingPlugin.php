<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Security;

use OC\Security\RateLimiting\Exception\RateLimitExceededException;
use OC\Security\RateLimiting\Limiter;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\Connector\Sabre\Exception\TooManyRequests;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Sabre\DAV;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

use function count;
use function explode;

class RateLimitingPlugin extends ServerPlugin {

	public function __construct(
		private Limiter $limiter,
		private IUserManager $userManager,
		private CalDavBackend $calDavBackend,
		private LoggerInterface $logger,
		private IAppConfig $applicationConfig,
		private IConfig $systemConfig,
		private ?string $userId,
	) {
	}

	#[\Override]
	public function initialize(DAV\Server $server): void {
		$server->on('beforeBind', [$this, 'beforeBind'], 1);
		$server->on('beforeMethod:PUT', [$this, 'beforePut'], 1);
	}

	public function beforeBind(string $path): void {
		if ($this->userId === null) {
			// We only care about authenticated users here
			return;
		}
		$user = $this->userManager->get($this->userId);
		if ($user === null) {
			// We only care about authenticated users here
			return;
		}

		$pathParts = explode('/', $path);
		if (count($pathParts) === 3 && $pathParts[0] === 'calendars') {
			// Path looks like calendars/username/calendarname so a new calendar or subscription is created
			try {
				$this->limiter->registerUserRequest(
					'caldav-create-calendar',
					$this->applicationConfig->getValueInt('dav', 'rateLimitCalendarCreation', 10),
					$this->applicationConfig->getValueInt('dav', 'rateLimitPeriodCalendarCreation', 3600),
					$user
				);
			} catch (RateLimitExceededException $e) {
				throw new TooManyRequests('Too many calendars created', 0, $e);
			}

			$calendarLimit = $this->applicationConfig->getValueInt('dav', 'maximumCalendarsSubscriptions', 30);
			if ($calendarLimit === -1) {
				return;
			}
			$numCalendars = $this->calDavBackend->getCalendarsForUserCount('principals/users/' . $user->getUID());
			$numSubscriptions = $this->calDavBackend->getSubscriptionsForUserCount('principals/users/' . $user->getUID());

			if (($numCalendars + $numSubscriptions) >= $calendarLimit) {
				$this->logger->warning('Maximum number of calendars/subscriptions reached', [
					'calendars' => $numCalendars,
					'subscription' => $numSubscriptions,
					'limit' => $calendarLimit,
				]);
				throw new Forbidden('Calendar limit reached', 0);
			}
		}
	}

	public function beforePut(RequestInterface $request, ResponseInterface $response): bool {
		// ignore if the request is not for a calendar object
		$pathParts = explode('/', $request->getPath());
		if (count($pathParts) !== 4 && $pathParts[0] !== 'calendars') {
			return true;
		}

		if ($this->userId === null) {
			return true;
		}

		$user = $this->userManager->get($this->userId);
		if ($user === null) {
			return true;
		}

		$overrideLimits = $this->retrieveSystemLimitOverrides('caldav.object.write', 'user');
		$effectiveLimit = $overrideLimits['limit'] ?? 120;
		$effectivePeriod = $overrideLimits['period'] ?? 60;

		try {
			$this->limiter->registerUserRequest('caldav.object.write', $effectiveLimit, $effectivePeriod, $user);
		} catch (RateLimitExceededException $e) {
			throw new TooManyRequests('Too many consecutive write operations', 0, $e);
		}

		return true;
	}

	private function retrieveSystemLimitOverrides(string $identifier, string $scope): array {
		$overrides = $this->systemConfig->getSystemValue('ratelimit_overwrite', null);
		$limits = ['limit' => null, 'period' => null];

		// check if there are overrides for the given identifier and scope
		if (!is_array($overrides) || !isset($overrides[$identifier]) || !is_array($overrides[$identifier]) || !isset($overrides[$identifier][$scope])) {
			return $limits;
		}

		return $overrides[$identifier][$scope];
	}
}
