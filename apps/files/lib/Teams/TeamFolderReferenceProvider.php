<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Teams;

use OCP\Collaboration\Reference\IReference;
use OCP\Collaboration\Reference\IReferenceProvider;
use OCP\Collaboration\Reference\Reference;
use OCP\Files\IRootFolder;
use OCP\IURLGenerator;
use OCP\IUserSession;

class TeamFolderReferenceProvider implements IReferenceProvider {
	public function __construct(
		private readonly TeamFolderResourceProvider $provider,
		private readonly IUserSession $session,
		private readonly IRootFolder $root,
		private readonly IURLGenerator $urls,
	) {
	}

	private function getTeamId(string $reference): ?string {
		$prefix = $this->urls->getAbsoluteURL('/apps/files/team-folder-reference/');
		if (!str_starts_with($reference, $prefix)) {
			return null;
		}
		$encoded = substr($reference, strlen($prefix));
		$teamId = rawurldecode($encoded);
		return $teamId !== '' && rawurlencode($teamId) === $encoded ? $teamId : null;
	}

	#[\Override]
	public function matchReference(string $referenceText): bool {
		return $this->getTeamId($referenceText) !== null;
	}

	#[\Override]
	public function resolveReference(string $referenceText): ?IReference {
		$teamId = $this->getTeamId($referenceText);
		if ($teamId === null) {
			return null;
		}
		$reference = new Reference($referenceText);
		$userId = $this->session->getUser()?->getUID();
		$node = $userId === null ? null : $this->provider->getAccessibleFolder($teamId, $userId);
		if ($node === null) {
			$reference->setAccessible(false);
			$reference->setRichObject('team-folder', null);
			return $reference;
		}
		$path = $this->root->getUserFolder($userId)->getRelativePath($node->getPath());
		if ($path === null) {
			throw new \UnexpectedValueException('The team folder is outside the user filesystem');
		}
		$path = '/' . ltrim($path, '/');
		$url = $this->urls->linkToRouteAbsolute('files.view.index', ['dir' => $path]);
		$reference->setTitle($node->getName());
		$reference->setUrl($url);
		$reference->setRichObject('team-folder', ['id' => $node->getId(), 'path' => $path, 'url' => $url]);
		return $reference;
	}

	#[\Override]
	public function getCachePrefix(string $referenceId): string {
		return $referenceId;
	}

	#[\Override]
	public function getCacheKey(string $referenceId): ?string {
		$userId = $this->session->getUser()?->getUID();
		$teamId = $this->getTeamId($referenceId);
		$node = $userId !== null && $teamId !== null ? $this->provider->getAccessibleFolder($teamId, $userId) : null;
		return $userId . ':' . ($node === null ? 'inaccessible' : $node->getId() . ':' . $node->getPath());
	}
}
