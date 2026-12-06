<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IDBConnection;

class FileOperationIdentity {
	public function __construct(private IDBConnection $db) {
	}

	/** @return array{storage: int, fileId: int|null, path: string}|null */
	public function forNode(Node $node): ?array {
		$id = $node->getId();
		if ($id <= 0) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('storage', 'path')->from('filecache')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		try {
			$row = $result->fetchAssociative();
		} finally {
			$result->closeCursor();
		}
		return $row === false ? null : [
			'storage' => (int)$row['storage'],
			'fileId' => $id,
			'path' => (string)$row['path'],
		];
	}

	public function forPath(Folder $root, string $path): ?array {
		try {
			$node = $root->get($path);
			return $node->isReadable() ? $this->forNode($node) : null;
		} catch (NotFoundException|NotPermittedException|StorageNotAvailableException) {
			return null;
		}
	}

	public function forDestination(Folder $root, string $path): ?array {
		try {
			return $this->forNode($root->get($path));
		} catch (NotFoundException) {
			try {
				$parent = $root->get(dirname($path) === '.' ? '' : dirname($path));
				$identity = $parent instanceof Folder ? $this->forNode($parent) : null;
				if ($identity !== null) {
					$identity['fileId'] = null;
					$identity['path'] = ltrim($identity['path'] . '/' . basename($path), '/');
				}
				return $identity;
			} catch (NotFoundException|NotPermittedException|StorageNotAvailableException) {
				return null;
			}
		} catch (NotPermittedException|StorageNotAvailableException) {
			return null;
		}
	}

	/** Resolve only file paths in the already authorised tree. */
	public function fromSources(Folder $root, string $prefix, array $sources): array {
		$resolved = [];
		foreach ($sources as $source) {
			$relative = $this->relativeFromSource($source, $prefix);
			if ($relative === null) {
				continue;
			}
			$identity = $this->forPath($root, $relative);
			if ($identity !== null) {
				$resolved[$source] = $identity;
			}
		}
		return $resolved;
	}

	/** The trash listing uses the owner's private DAV namespace, independent of its backend. */
	public static function forTrash(string $path): array {
		return ['storage' => 0, 'fileId' => null, 'path' => $path];
	}

	public function fromTrashSources(string $owner, string $webroot, array $sources): array {
		$prefix = $webroot . '/remote.php/dav/trashbin/' . rawurlencode($owner) . '/trash/';
		$resolved = [];
		foreach ($sources as $source) {
			$relative = $this->relativeFromSource($source, $prefix);
			if ($relative !== null) {
				$resolved[$source] = self::forTrash('trashbin/' . $owner . '/trash/' . $relative);
			}
		}
		return $resolved;
	}

	private function relativeFromSource(mixed $source, string $prefix): ?string {
		if (!is_string($source) || strlen($source) > 8192) {
			return null;
		}
		$path = parse_url($source, PHP_URL_PATH);
		if (!is_string($path) || !str_starts_with($path, $prefix)) {
			return null;
		}
		$segments = array_map('rawurldecode', explode('/', rtrim(substr($path, strlen($prefix)), '/')));
		if (array_any($segments, static fn (string $segment): bool => in_array($segment, ['', '.', '..'], true)
			|| strpbrk($segment, '/\\') !== false || str_contains($segment, "\0"))) {
			return null;
		}
		return implode('/', $segments);
	}

	public static function overlaps(array $a, array $b): bool {
		if ($a['storage'] !== $b['storage']) {
			return false;
		}
		$left = $a['path'];
		$right = $b['path'];
		return ($a['fileId'] !== null && $a['fileId'] === $b['fileId'])
			|| $left === $right
			|| $left === ''
			|| $right === ''
			|| str_starts_with($left, $right . '/')
			|| str_starts_with($right, $left . '/');
	}
}
