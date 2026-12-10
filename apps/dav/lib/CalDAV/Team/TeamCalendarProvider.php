<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Team;

use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamFolder;
use OCP\Teams\TeamResource;

/**
 * Exposes team calendars on the Teams page. Permissions are checked by the
 * service against the team roles, not against the passed $isAdmin flag.
 */
class TeamCalendarProvider implements ITeamOwnedResourceProvider {
	public function __construct(
		private readonly TeamCalendarService $service,
		private readonly IURLGenerator $urlGenerator,
		private readonly IL10N $l10n,
	) {
	}

	#[\Override]
	public function getId(): string {
		return 'dav';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Calendar');
	}

	#[\Override]
	public function getIconSvg(): string {
		return (string)file_get_contents(__DIR__ . '/../../../img/calendar.svg');
	}

	#[\Override]
	public function getSharedWith(string $teamId): array {
		return $this->toResources($this->service->getCalendars($teamId));
	}

	#[\Override]
	public function isSharedWithTeam(string $teamId, string $resourceId): bool {
		return $this->service->getTeamId($resourceId) === $teamId;
	}

	#[\Override]
	public function getTeamsForResource(string $resourceId): array {
		$teamId = $this->service->getTeamId($resourceId);
		return $teamId === null ? [] : [$teamId];
	}

	#[\Override]
	public function getOwnedByTeam(string $teamId, string $userId, bool $isAdmin, ?TeamFolder $folder): array {
		if (!$this->service->isMember($teamId, $userId)) {
			return [];
		}
		return $this->toResources($this->service->getCalendars($teamId));
	}

	#[\Override]
	public function canCreateResource(string $teamId, string $userId, bool $isAdmin, ?TeamFolder $folder): bool {
		return $this->service->canManage($teamId, $userId);
	}

	#[\Override]
	public function createResource(string $teamId, string $teamName, string $userId, bool $isAdmin, ?TeamFolder $folder, string $name): string {
		return $this->service->create($teamId, $name, $userId);
	}

	#[\Override]
	public function canRenameResource(string $teamId, string $resourceId, string $userId, bool $isAdmin): bool {
		return $this->isSharedWithTeam($teamId, $resourceId) && $this->service->canManage($teamId, $userId);
	}

	#[\Override]
	public function renameResource(string $teamId, string $resourceId, string $name, string $userId, bool $isAdmin): void {
		$this->service->rename($teamId, $resourceId, $name, $userId);
	}

	#[\Override]
	public function canDeleteResource(string $teamId, string $resourceId, string $userId, bool $isAdmin): bool {
		return $this->isSharedWithTeam($teamId, $resourceId) && $this->service->canManage($teamId, $userId);
	}

	#[\Override]
	public function deleteResource(string $teamId, string $resourceId, string $userId, bool $isAdmin): void {
		$this->service->delete($teamId, $resourceId, $userId);
	}

	/**
	 * @param list<array{id: int, uri: string, displayname: string}> $calendars
	 * @return list<TeamResource>
	 */
	private function toResources(array $calendars): array {
		$url = $this->urlGenerator->linkToRouteAbsolute('calendar.view.index');
		if ($url === '') {
			// The calendar app is not available
			$url = $this->urlGenerator->getAbsoluteURL('/');
		}
		$resources = [];
		foreach ($calendars as $calendar) {
			$resources[] = new TeamResource(
				$this,
				$calendar['uri'],
				$calendar['displayname'],
				$url,
				iconSvg: $this->getIconSvg(),
			);
		}
		return $resources;
	}
}
