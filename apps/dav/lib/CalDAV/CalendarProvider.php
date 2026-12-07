<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV;

use OCA\DAV\CalDAV\Federation\FederatedCalendarImpl;
use OCA\DAV\Db\Property;
use OCA\DAV\Db\PropertyMapper;
use OCP\Calendar\ICalendar;
use OCP\Calendar\IPublicCalendarProvider;
use OCP\IConfig;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Exception\NotFound;
use Sabre\Uri;

class CalendarProvider implements IPublicCalendarProvider {
	/**
	 * Properties a user may store for their own view of a calendar. Everything
	 * else, in particular what access decisions are based on (read-only,
	 * owner-principal, ...), only comes from the backend.
	 */
	private const USER_PROPERTIES = [
		'{DAV:}displayname',
		'{urn:ietf:params:xml:ns:caldav}calendar-description',
		'{urn:ietf:params:xml:ns:caldav}calendar-timezone',
		'{http://apple.com/ns/ical/}calendar-order',
		'{http://apple.com/ns/ical/}calendar-color',
		'{http://nextcloud.com/ns}disable-alarm-notifications',
		'{http://owncloud.org/ns}calendar-enabled',
	];

	public function __construct(
		private CalDavBackend $calDavBackend,
		private IL10N $l10n,
		private IConfig $config,
		private LoggerInterface $logger,
		private PropertyMapper $propertyMapper,
		private PublicCalendarAccess $publicCalendarAccess,
	) {
	}

	#[\Override]
	public function getCalendars(string $principalUri, array $calendarUris = []): array {
		/** @var array{uri: string, principaluri: string}[] $calendarInfos */
		$calendarInfos = $this->calDavBackend->getCalendarsForUser($principalUri) ?? [];
		/** @var array{uri: string, principaluri: string}[] $federatedCalendarInfos */
		$federatedCalendarInfos = $this->calDavBackend->getFederatedCalendarsForUser($principalUri);

		if (!empty($calendarUris)) {
			$calendarInfos = array_filter($calendarInfos, function ($calendar) use ($calendarUris) {
				return in_array($calendar['uri'], $calendarUris, true);
			});

			$federatedCalendarInfos = array_filter($federatedCalendarInfos, function ($federatedCalendar) use ($calendarUris) {
				return in_array($federatedCalendar['uri'], $calendarUris, true);
			});
		}

		$iCalendars = [];

		$additionalProperties = $this->getAdditionalPropertiesForCalendars($calendarInfos);
		foreach ($calendarInfos as $calendarInfo) {
			$user = str_replace('principals/users/', '', $calendarInfo['principaluri']);
			$path = 'calendars/' . $user . '/' . $calendarInfo['uri'];

			$calendarInfo = array_merge($calendarInfo, $additionalProperties[$path] ?? []);

			$calendar = new Calendar($this->calDavBackend, $calendarInfo, $this->l10n, $this->config, $this->logger);
			$iCalendars[] = new CalendarImpl(
				$calendar,
				$calendarInfo,
				$this->calDavBackend,
			);
		}

		$additionalFederatedProps = $this->getAdditionalPropertiesForCalendars($federatedCalendarInfos);
		foreach ($federatedCalendarInfos as $calendarInfo) {
			$user = str_replace('principals/users/', '', $calendarInfo['principaluri']);
			$path = 'calendars/' . $user . '/' . $calendarInfo['uri'];
			if (isset($additionalFederatedProps[$path])) {
				$calendarInfo = array_merge($calendarInfo, $additionalFederatedProps[$path]);
			}

			$iCalendars[] = new FederatedCalendarImpl($calendarInfo, $this->calDavBackend);
		}

		return $iCalendars;
	}

	#[\Override]
	public function getCalendarByPublicToken(string $token): ?ICalendar {
		if (!$this->publicCalendarAccess->areLinksAllowed()) {
			return null;
		}

		try {
			$calendarInfo = $this->calDavBackend->getPublicCalendar($token);
		} catch (NotFound) {
			return null;
		}

		if (!$this->publicCalendarAccess->isOwnerVisible((string)$calendarInfo['principaluri'])) {
			return null;
		}

		$calendarInfo = $this->removeOwnerFromDisplayName($calendarInfo);
		return new PublicCalendarImpl($calendarInfo, $this->calDavBackend);
	}

	/**
	 * @param array<string, mixed> $calendarInfo
	 * @return array<string, mixed>
	 */
	private function removeOwnerFromDisplayName(array $calendarInfo): array {
		$displayName = $calendarInfo['{DAV:}displayname'] ?? null;
		if (!is_string($displayName) || $displayName === '') {
			return $calendarInfo;
		}

		$ownerPrincipal = $calendarInfo['{http://owncloud.org/ns}owner-principal'] ?? $calendarInfo['principaluri'];
		[, $ownerId] = Uri\split((string)$ownerPrincipal);
		$suffix = ' (' . $ownerId . ')';
		if (str_ends_with($displayName, $suffix)) {
			$calendarInfo['{DAV:}displayname'] = substr($displayName, 0, -strlen($suffix));
		}

		return $calendarInfo;
	}

	/**
	 * @param array{
	 *     principaluri: string,
	 *     uri: string,
	 * }[] $uris
	 * @return array<string, array<string, string|bool>>
	 */
	private function getAdditionalPropertiesForCalendars(array $uris): array {
		$calendars = [];
		foreach ($uris as $uri) {
			/** @var string $user */
			$user = str_replace('principals/users/', '', $uri['principaluri']);
			if (!array_key_exists($user, $calendars)) {
				$calendars[$user] = [];
			}
			$calendars[$user][] = 'calendars/' . $user . '/' . $uri['uri'];
		}

		$properties = $this->propertyMapper->findPropertiesByPathsAndUsers($calendars);

		$list = [];
		foreach ($properties as $property) {
			if ($property instanceof Property && in_array($property->getPropertyname(), self::USER_PROPERTIES, true)) {
				if (!isset($list[$property->getPropertypath()])) {
					$list[$property->getPropertypath()] = [];
				}

				$list[$property->getPropertypath()][$property->getPropertyname()] = match ($property->getPropertyname()) {
					'{http://owncloud.org/ns}calendar-enabled' => (bool)$property->getPropertyvalue(),
					default => $property->getPropertyvalue()
				};
			}
		}

		return $list;
	}
}
