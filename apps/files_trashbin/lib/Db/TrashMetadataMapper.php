<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\ORM\Repository;

/**
 * @template-extends Repository<TrashMetadata>
 */
class TrashMetadataMapper extends Repository {
	public const string entityClass = TrashMetadata::class;

	/**
	 * @return list<TrashMetadata>
	 */
	public function findAllForUser(string $user): array {
		return iterator_to_array($this->findBy(['user' => $user]), false);
	}

	/**
	 * Find the metadata of a trash bin item by its file id, falling back to its
	 * name and deletion time for items trashed before the file id was stored.
	 */
	public function findForItem(string $user, ?int $fileId, string $name, int $timestamp): ?TrashMetadata {
		if ($fileId !== null) {
			try {
				return $this->findOneBy(['user' => $user, 'fileId' => $fileId]);
			} catch (DoesNotExistException) {
			}
		}

		try {
			return $this->findOneBy(['user' => $user, 'name' => $name, 'timestamp' => (string)$timestamp, 'fileId' => null]);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function deleteByName(string $user, string $name, int $timestamp): void {
		$this->deleteBy(['user' => $user, 'name' => $name, 'timestamp' => (string)$timestamp]);
	}

	/**
	 * @return int number of deleted rows
	 */
	public function deleteForUser(string $user): int {
		return $this->deleteBy(['user' => $user]);
	}
}
