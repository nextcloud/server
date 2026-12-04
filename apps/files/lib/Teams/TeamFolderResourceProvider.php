<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Teams;

use OCA\Circles\FileSharingTeamResourceProvider;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Teams\ITeamFolderNodeProvider;
use OCP\Teams\ITeamManager;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\TeamFolder;
use OCP\Teams\TeamResource;

class TeamFolderResourceProvider implements ITeamOwnedResourceProvider {
	public const ENTRY_ID = 'team-folder';

	public function __construct(
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urls,
		private readonly ITeamManager $teams,
		private readonly IUserSession $session,
		private readonly IRootFolder $root,
		private readonly ?FileSharingTeamResourceProvider $shares = null,
	) {
	}

	#[\Override]
	public function getId(): string {
		return 'files';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Files');
	}

	#[\Override]
	public function getIconSvg(): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M10 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-8z"/></svg>';
	}

	private function shares(): FileSharingTeamResourceProvider {
		if ($this->shares === null) {
			throw new \RuntimeException('Team file sharing provider is unavailable');
		}
		return $this->shares;
	}

	#[\Override]
	public function getSharedWith(string $teamId): array {
		return $this->shares()->getSharedWith($teamId);
	}

	public function getSharedWithList(array $teams, string $resourceId): array {
		return $this->shares()->getSharedWithList($teams, $resourceId);
	}

	#[\Override]
	public function isSharedWithTeam(string $teamId, string $resourceId): bool {
		return $this->shares()->isSharedWithTeam($teamId, $resourceId);
	}

	#[\Override]
	public function getTeamsForResource(string $resourceId): array {
		return $this->shares()->getTeamsForResource($resourceId);
	}

	public function getAccessibleFolder(string $teamId, string $userId): ?Folder {
		if ($this->session->getUser()?->getUID() !== $userId) {
			return null;
		}
		$member = false;
		foreach ($this->teams->getTeamsForUser($userId) as $team) {
			if ($team->getId() === $teamId) {
				$member = true;
				break;
			}
		}
		if (!$member) {
			return null;
		}
		$provider = $this->teams->getTeamFolderProvider();
		return $provider instanceof ITeamFolderNodeProvider ? $provider->getTeamFolderNode($teamId, $userId) : null;
	}

	public function getReferenceUrl(string $teamId): string {
		return $this->urls->getAbsoluteURL('/apps/files/team-folder-reference/' . rawurlencode($teamId));
	}

	#[\Override]
	public function getOwnedByTeam(string $teamId, string $userId, bool $isAdmin, ?TeamFolder $folder): array {
		if ($folder === null) {
			return [];
		}
		$node = $this->getAccessibleFolder($teamId, $userId);
		if ($node === null) {
			return [];
		}
		$relativePath = $this->root->getUserFolder($userId)->getRelativePath($node->getPath());
		if ($relativePath === null) {
			throw new \UnexpectedValueException('The team folder is outside the user filesystem');
		}
		return [new TeamResource(
			$this,
			self::ENTRY_ID,
			$this->getName(),
			$this->urls->linkToRouteAbsolute('files.view.index', ['dir' => '/' . ltrim($relativePath, '/')]),
			iconSvg: $this->getIconSvg(),
			referenceUrl: $this->getReferenceUrl($teamId),
		)];
	}

	#[\Override]
	public function canCreateResource(string $teamId, string $userId, bool $isAdmin, ?TeamFolder $folder): bool {
		return false;
	}

	#[\Override]
	public function createResource(string $teamId, string $teamName, string $userId, bool $isAdmin, ?TeamFolder $folder): string {
		throw new NotPermittedException('Team folders must be created through the team folder provider');
	}
}
