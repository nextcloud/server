<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Team;

use InvalidArgumentException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamFolder;
use OCP\Teams\TeamResource;

/**
 * Exposes team calendars on the Teams page. Permissions are checked by the
 * service against the team roles.
 */
class TeamCalendarProvider implements ITeamOwnedResourceProvider {
	private const ACTION_CREATE = 'calendar';
	/** Activity object type of calendar and calendar object activities */
	private const ACTIVITY_OBJECT_TYPE = 'calendar';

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
		$resources = [];
		foreach ($this->service->getCalendars($teamId) as $calendar) {
			$resources[] = $this->toResource($calendar['uri'], $calendar['displayname']);
		}
		return $resources;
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
	public function getOwnedByTeam(string $teamId, array $resourceIds): array {
		$resources = [];
		foreach ($this->service->getCalendars($teamId) as $calendar) {
			if (in_array($calendar['uri'], $resourceIds, true)) {
				$resources[] = $this->toResource($calendar['uri'], $calendar['displayname']);
			}
		}
		return $resources;
	}

	#[\Override]
	public function getCreateActions(string $teamId, string $userId, ?TeamFolder $folder): array {
		if (!$this->service->canManage($teamId, $userId)) {
			return [];
		}
		return [['id' => self::ACTION_CREATE, 'label' => $this->l10n->t('Add calendar')]];
	}

	#[\Override]
	public function createResourceForAction(string $actionId, string $teamId, string $teamName, string $userId, ?TeamFolder $folder): TeamResource {
		if ($actionId !== self::ACTION_CREATE) {
			throw new InvalidArgumentException('Unknown action');
		}
		$uri = $this->service->create($teamId, $teamName, $userId);
		return $this->toResource($uri, $teamName);
	}

	#[\Override]
	public function renameResource(string $teamId, string $resourceId, string $userId, string $name): TeamResource {
		$name = $this->service->rename($teamId, $resourceId, $name, $userId);
		return $this->toResource($resourceId, $name);
	}

	#[\Override]
	public function deleteResource(string $teamId, string $resourceId, string $userId): void {
		$this->service->delete($teamId, $resourceId, $userId);
	}

	#[\Override]
	public function getOwningTeamId(string $objectType, string $objectId): ?string {
		if ($objectType !== self::ACTIVITY_OBJECT_TYPE) {
			return null;
		}
		return $this->service->getTeamIdForCalendarId((int)$objectId);
	}

	private function toResource(string $uri, string $displayName): TeamResource {
		$url = $this->urlGenerator->linkToRouteAbsolute('calendar.view.index');
		if ($url === '') {
			// The calendar app is not available
			$url = $this->urlGenerator->getAbsoluteURL('/');
		}
		return new TeamResource(
			$this,
			$uri,
			$displayName,
			$url,
			iconSvg: $this->getIconSvg(),
			canRename: true,
			canDelete: true,
		);
	}
}
