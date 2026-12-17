<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Command\Object;

use OC\Files\ObjectStore\PrimaryObjectStoreConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IMimeTypeLoader;
use OCP\Files\ObjectStore\IObjectStore;
use OCP\Files\ObjectStore\IObjectStoreMetaData;
use OCP\IDBConnection;

/**
 * Find file cache entries whose object is missing from the object store
 *
 * The object listing is sorted by name, so `urn:oid:10` comes before `urn:oid:9`. Within one
 * number of digits that order is the numeric one, so the file cache is read with one cursor per
 * number of digits, in file id order, and merged with the listing. Memory use doesn't depend on
 * the number of files.
 *
 * @psalm-type MissingObject = array{fileid: int, storage: string, path: string, size: int, object_size: ?int}
 */
class MissingObjectFinder {
	private const URN_PREFIX = 'urn:oid:';
	private const PAGE_SIZE = 1000;

	public function __construct(
		private readonly IDBConnection $connection,
		private readonly IMimeTypeLoader $mimeTypeLoader,
		private readonly PrimaryObjectStoreConfig $objectStoreConfig,
	) {
	}

	/**
	 * Get the storages with their objects in the given bucket
	 *
	 * @param ?string $bucket the bucket of a multibucket setup, null otherwise
	 * @return array<int, string> storage ids by numeric id
	 */
	public function getStorages(?string $bucket): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('numeric_id', 'id')
			->from('storages')
			->where($qb->expr()->like('id', $qb->createNamedParameter($this->connection->escapeLikeParameter('object::') . '%')))
			// Previews can be spread over their own buckets
			->andWhere($qb->expr()->notLike('id', $qb->createNamedParameter($this->connection->escapeLikeParameter('object::appdata::preview:') . '%')));
		$result = $qb->executeQuery();
		$storages = [];
		while ($row = $result->fetchAssociative()) {
			$storages[(int)$row['numeric_id']] = (string)$row['id'];
		}
		$result->closeCursor();

		$rootConfig = $this->objectStoreConfig->getObjectStoreConfigForRoot();
		if ($bucket === null || $rootConfig === null || !$rootConfig['arguments']['multibucket']) {
			return $storages;
		}

		$usersInBucket = $this->getUsersInBucket($bucket);
		$rootInBucket = ($rootConfig['arguments']['bucket'] ?? null) === $bucket;
		return array_filter($storages, static function (string $storageId) use ($usersInBucket, $rootInBucket): bool {
			if (str_starts_with($storageId, 'object::user:')) {
				return isset($usersInBucket[substr($storageId, strlen('object::user:'))]);
			}
			return $rootInBucket && str_starts_with($storageId, 'object::store:');
		});
	}

	/**
	 * @return array<string, true>
	 */
	private function getUsersInBucket(string $bucket): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('userid', 'configvalue')
			->from('preferences')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter('homeobjectstore')))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter('bucket')));
		$result = $qb->executeQuery();
		$users = [];
		while ($row = $result->fetchAssociative()) {
			// configvalue is a CLOB on some databases, compare it here
			if ($row['configvalue'] === $bucket) {
				$users[(string)$row['userid']] = true;
			}
		}
		$result->closeCursor();
		return $users;
	}

	/**
	 * @param array<int, string> $storages storage ids by numeric id, from {@see getStorages()}
	 * @param bool $sizeMismatch also report entries whose object has a different size, when the listing has sizes
	 * @return \Generator<MissingObject>
	 * @throws \UnexpectedValueException when the object store doesn't list its objects in order
	 */
	public function find(IObjectStore&IObjectStoreMetaData $objectStore, array $storages, bool $sizeMismatch): \Generator {
		/** @var array<int, \Generator<array{fileid: int, storage: int, path: string, size: int}>> $cursors */
		$cursors = [];
		/** @var array<int, int> $lastIds */
		$lastIds = [];

		foreach ($objectStore->listObjects(self::URN_PREFIX) as $object) {
			$id = substr($object['urn'], strlen(self::URN_PREFIX));
			if (!ctype_digit($id) || $id[0] === '0') {
				continue;
			}
			$digits = strlen($id);
			$fileId = (int)$id;
			if (isset($lastIds[$digits]) && $fileId <= $lastIds[$digits]) {
				throw new \UnexpectedValueException('The object store does not list its objects in order');
			}
			$lastIds[$digits] = $fileId;

			$cursor = $cursors[$digits] ??= $this->getEntries($digits, $storages);
			$entry = $cursor->current();
			while ($entry !== null && $entry['fileid'] < $fileId) {
				yield from $this->checkMissing($objectStore, $entry, $storages);
				$cursor->next();
				$entry = $cursor->current();
			}
			if ($entry !== null && $entry['fileid'] === $fileId) {
				$objectSize = $object['metadata']['size'] ?? null;
				if ($sizeMismatch && $objectSize !== null && $objectSize !== $entry['size']) {
					yield $this->format($entry, $storages, $objectSize);
				}
				$cursor->next();
			}
		}

		$maxDigits = strlen((string)$this->getMaxFileId());
		for ($digits = 1; $digits <= $maxDigits; $digits++) {
			$cursor = $cursors[$digits] ??= $this->getEntries($digits, $storages);
			while (($entry = $cursor->current()) !== null) {
				yield from $this->checkMissing($objectStore, $entry, $storages);
				$cursor->next();
			}
		}
	}

	/**
	 * Entries created during the run may show up before their object is written, check them again
	 *
	 * @param array{fileid: int, storage: int, path: string, size: int} $entry
	 * @param array<int, string> $storages
	 * @return \Generator<MissingObject>
	 */
	private function checkMissing(IObjectStore $objectStore, array $entry, array $storages): \Generator {
		if (!$objectStore->objectExists(self::URN_PREFIX . $entry['fileid'])) {
			yield $this->format($entry, $storages, null);
		}
	}

	/**
	 * @param array{fileid: int, storage: int, path: string, size: int} $entry
	 * @param array<int, string> $storages
	 * @return MissingObject
	 */
	private function format(array $entry, array $storages, ?int $objectSize): array {
		return [
			'fileid' => $entry['fileid'],
			'storage' => $storages[$entry['storage']],
			'path' => $entry['path'],
			'size' => $entry['size'],
			'object_size' => $objectSize,
		];
	}

	/**
	 * File entries with the given number of digits in their id, in file id order
	 *
	 * @param array<int, string> $storages
	 * @return \Generator<array{fileid: int, storage: int, path: string, size: int}>
	 */
	protected function getEntries(int $digits, array $storages): \Generator {
		$folderMimeType = $this->mimeTypeLoader->getId('httpd/unix-directory');
		$lastId = 10 ** ($digits - 1) - 1;
		$maxId = 10 ** $digits - 1;

		$qb = $this->connection->getQueryBuilder();
		$qb->select('fileid', 'storage', 'path', 'size')
			->from('filecache')
			->where($qb->expr()->gt('fileid', $qb->createParameter('last_id')))
			->andWhere($qb->expr()->lte('fileid', $qb->createNamedParameter($maxId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('mimetype', $qb->createNamedParameter($folderMimeType, IQueryBuilder::PARAM_INT)))
			->orderBy('fileid')
			->setMaxResults(self::PAGE_SIZE)
			->runAcrossAllShards();

		do {
			$qb->setParameter('last_id', $lastId, IQueryBuilder::PARAM_INT);
			$result = $qb->executeQuery();
			$rows = $result->fetchAllAssociative();
			$result->closeCursor();

			foreach ($rows as $row) {
				$lastId = (int)$row['fileid'];
				if (isset($storages[(int)$row['storage']])) {
					yield [
						'fileid' => $lastId,
						'storage' => (int)$row['storage'],
						'path' => (string)$row['path'],
						'size' => (int)$row['size'],
					];
				}
			}
		} while (count($rows) === self::PAGE_SIZE);
	}

	protected function getMaxFileId(): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->select($qb->func()->max('fileid'))
			->from('filecache')
			->runAcrossAllShards();
		$result = $qb->executeQuery();
		$maxId = (int)$result->fetchOne();
		$result->closeCursor();
		return $maxId;
	}
}
