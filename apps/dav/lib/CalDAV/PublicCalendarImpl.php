<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV;

use OCP\Calendar\ICalendar;
use OCP\Calendar\ICalendarHasOwner;
use OCP\Calendar\ICalendarIsPublic;
use OCP\Calendar\ICalendarIsShared;
use OCP\Calendar\ICalendarIsWritable;
use OCP\Constants;

class PublicCalendarImpl implements ICalendar, ICalendarIsWritable, ICalendarIsShared, ICalendarIsPublic, ICalendarHasOwner {
	private const string OWNER_PRINCIPAL_PROPERTY = '{http://owncloud.org/ns}owner-principal';

	public function __construct(
		/** @var array<string, mixed> */
		private array $calendarInfo,
		private CalDavBackend $backend,
	) {
	}

	#[\Override]
	public function getKey(): string {
		return (string)$this->calendarInfo['id'];
	}

	#[\Override]
	public function getUri(): string {
		return (string)$this->calendarInfo['uri'];
	}

	#[\Override]
	public function getDisplayName(): ?string {
		$displayName = $this->calendarInfo['{DAV:}displayname'] ?? null;
		return is_string($displayName) ? $displayName : null;
	}

	#[\Override]
	public function getDisplayColor(): ?string {
		$color = $this->calendarInfo['{http://apple.com/ns/ical/}calendar-color'] ?? null;
		return is_string($color) ? $color : null;
	}

	#[\Override]
	public function search(string $pattern, array $searchProperties = [], array $options = [], ?int $limit = null, ?int $offset = null): array {
		return $this->backend->search($this->calendarInfo, $pattern, $searchProperties, $options, $limit, $offset);
	}

	#[\Override]
	public function getPermissions(): int {
		return Constants::PERMISSION_READ;
	}

	#[\Override]
	public function isDeleted(): bool {
		return false;
	}

	#[\Override]
	public function isWritable(): bool {
		return false;
	}

	#[\Override]
	public function isShared(): bool {
		return true;
	}

	#[\Override]
	public function getPublicToken(): ?string {
		return $this->getUri();
	}

	#[\Override]
	public function getOwnerPrincipalUri(): string {
		return (string)($this->calendarInfo[self::OWNER_PRINCIPAL_PROPERTY] ?? $this->calendarInfo['principaluri']);
	}
}
