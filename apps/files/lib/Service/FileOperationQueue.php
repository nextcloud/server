<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use DomainException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Throwable;

class FileOperationQueue {
	private const BATCHES = 'files_op_batches';
	private const ITEMS = 'files_op_items';
	private const HISTORY_SECONDS = 86400;
	public const TERMINAL_RESULT = ['succeeded', 'failed', 'conflict', 'uncertain', 'skipped'];

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $time,
	) {
	}

	public function findRequest(string $owner, string $requestId, bool $public = false): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'payload_hash')->from(self::BATCHES)
			->where($this->eq($qb, 'owner', $owner))
			->andWhere($this->eq($qb, 'request_id', $requestId))
			->andWhere($this->publicScope($qb, $public));
		return $this->one($qb);
	}

	/** A fresh installation can have the table before the data migration has seeded its row. */
	private function hasAdmissionRow(): bool {
		$probe = $this->db->getQueryBuilder();
		$probe->select('id')->from('files_op_admission')->where($this->eq($probe, 'id', 1));
		return $this->one($probe) !== null;
	}

	public function enqueue(string $owner, string $requestId, string $operation, string $payloadHash, array $entries, ?array $publicContext = null, bool $compactReceipt = false, bool $fullHistory = false): string {
		$id = bin2hex(random_bytes(16));
		$now = $this->time->getTime();
		if (!$this->hasAdmissionRow()) {
			// Seed before taking the exclusive lock. Concurrent first requests may both observe an empty table.
			$this->db->insertIgnoreConflict('files_op_admission', ['id' => 1]);
		}
		try {
			$this->transaction(function () use ($id, $owner, $requestId, $operation, $payloadHash, $entries, $now, $publicContext, $compactReceipt, $fullHistory): void {
				// Serialise enqueue decisions across request owners, including shared mounts.
				$lock = $this->db->getQueryBuilder()->update('files_op_admission');
				$lock->set('lock_token', $lock->createNamedParameter($id))
					->where($this->eq($lock, 'id', 1));
				if ($lock->executeStatement() !== 1) {
					throw new \RuntimeException('File operation admission lock is unavailable');
				}
				$occupied = $this->activeReservations();
				$batch = [
					'id' => $id,
					'owner' => $owner,
					'request_id' => $requestId,
					'operation' => $operation,
					'payload_hash' => $payloadHash,
					'state' => 'queued',
					'entry_count' => count($entries),
					'created_at' => $now,
					'updated_at' => $now,
				];
				if ($fullHistory) {
					$batch['full_history'] = true;
				} elseif ($compactReceipt) {
					$batch['compact_receipt'] = true;
				}
				if ($publicContext !== null) {
					$batch['public_context'] = json_encode($publicContext, JSON_THROW_ON_ERROR);
				}
				$this->insert(self::BATCHES, $batch);
				$hasQueued = false;
				foreach ($entries as $ordinal => $entry) {
					$identities = $entry['reservations'] ?? [];
					$error = $entry['admissionError'] ?? null;
					unset($entry['reservations'], $entry['admissionError']);
					if ($error === null && self::hasOverlap($identities, $occupied)) {
						$error = 'file_busy';
					}
					$item = [
						'batch_id' => $id,
						'ordinal' => $ordinal,
						'payload' => json_encode($entry, JSON_THROW_ON_ERROR),
						'state' => $error === null ? 'queued' : 'skipped',
					];
					if ($error === null) {
						$hasQueued = true;
						if ($identities !== []) {
							$item['reservations'] = json_encode($identities, JSON_THROW_ON_ERROR);
							foreach ($identities as $identity) {
								self::reserve($occupied, $identity);
							}
						}
					} else {
						$item['error'] = $error;
						$item['completed_at'] = $now;
					}
					$this->insert(self::ITEMS, $item);
				}
				if (!$hasQueued) {
					$done = $this->db->getQueryBuilder()->update(self::BATCHES);
					$done->set('state', $done->createNamedParameter('completed'))
						->set('completed_at', $done->createNamedParameter($now, IQueryBuilder::PARAM_INT))
						->where($this->eq($done, 'id', $id))->executeStatement();
					$this->compactClientResult($id);
				}
			});
		} catch (Exception $error) {
			if ($error->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $error;
			}
			$prior = $this->findRequest($owner, $requestId, $publicContext !== null);
			if ($prior === null) {
				throw $error;
			}
			if (!hash_equals($prior['payload_hash'], $payloadHash)) {
				throw new DomainException('request_id_conflict', previous: $error);
			}
			return $prior['id'];
		}
		return $id;
	}

	public function get(string $owner, string $id, bool $public = false, bool $compact = false): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::BATCHES)
			->where($this->eq($qb, 'owner', $owner))
			->andWhere($this->eq($qb, 'id', $id))
			->andWhere($this->publicScope($qb, $public));
		$batch = $this->one($qb);
		if ($batch === null) {
			return null;
		}
		if ($batch['state'] === 'completed' && $batch['packed_result'] !== null) {
			return $this->packedBatch($batch, $compact);
		}
		$items = $this->db->getQueryBuilder();
		if ($compact) {
			$items->select('state')->addSelect($items->func()->count('*', 'item_count'))->from(self::ITEMS)
				->where($this->eq($items, 'batch_id', $id))->groupBy('state');
			$counts = [];
			foreach ($this->all($items) as $row) {
				$counts[$row['state']] = (int)$row['item_count'];
			}
			if ($counts === [] && (int)$batch['entry_count'] > 0) {
				return $this->afterItemRemoval($owner, $id, $public, $compact);
			}
			return $this->presentBatch($batch) + ['entries' => [], 'counts' => $counts];
		}
		$items->select('*')->from(self::ITEMS)->where($this->eq($items, 'batch_id', $id))->orderBy('ordinal', 'ASC');
		$rows = $this->all($items);
		if ($rows === [] && (int)$batch['entry_count'] > 0) {
			return $this->afterItemRemoval($owner, $id, $public, $compact);
		}
		return $this->presentBatch($batch) + ['entries' => array_map($this->presentEntry(...), $rows)];
	}

	/** Clearing can commit after the header is read and before the entries are read. */
	private function afterItemRemoval(string $owner, string $id, bool $public, bool $compact): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from(self::BATCHES)->where($this->eq($q, 'id', $id))
			->andWhere($this->eq($q, 'owner', $owner))->andWhere($this->publicScope($q, $public));
		$batch = $this->one($q);
		if ($batch === null || $batch['packed_result'] === null || $batch['state'] !== 'completed') {
			return null;
		}
		return $this->packedBatch($batch, $compact);
	}

	private function packedBatch(array $batch, bool $compact): array {
		$page = $this->unpackResult($batch['packed_result'], -1, $compact ? 0 : (int)$batch['entry_count']);
		return $this->presentBatch($batch) + ($compact ? ['entries' => [], 'counts' => $page['counts']] : ['entries' => $page['entries']]);
	}

	public function entryPage(string $owner, string $id, int $after, int $limit): ?array {
		$query = $this->db->getQueryBuilder();
		$query->select('state', 'packed_result')->from(self::BATCHES)
			->where($this->eq($query, 'id', $id))->andWhere($this->eq($query, 'owner', $owner))
			->andWhere($this->publicScope($query, false));
		if (($batch = $this->one($query)) === null) {
			return null;
		}
		if ($batch['state'] === 'completed' && $batch['packed_result'] !== null) {
			$page = $this->unpackResult($batch['packed_result'], $after, $limit);
			return ['entries' => $page['entries'], 'nextAfter' => $page['nextAfter']];
		}
		$items = $this->db->getQueryBuilder();
		$items->select('*')->from(self::ITEMS)->where($this->eq($items, 'batch_id', $id))
			->andWhere($items->expr()->gt('ordinal', $items->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
			->orderBy('ordinal', 'ASC')->setMaxResults($limit + 1);
		$rows = $this->all($items);
		if ($rows === []) {
			$current = $this->one($query);
			if ($current === null) {
				return null;
			}
			if ($current['state'] === 'completed' && $current['packed_result'] !== null) {
				$page = $this->unpackResult($current['packed_result'], $after, $limit);
				return ['entries' => $page['entries'], 'nextAfter' => $page['nextAfter']];
			}
		}
		$more = count($rows) > $limit;
		if ($more) {
			array_pop($rows);
		}
		return ['entries' => array_map($this->presentEntry(...), $rows), 'nextAfter' => $more ? (int)end($rows)['ordinal'] : null];
	}

	public function listRecent(string $owner): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from(self::BATCHES)
			->where($this->eq($qb, 'owner', $owner))
			->andWhere($this->publicScope($qb, false))
			->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC');
		$recent = $this->db->getQueryBuilder();
		$recent->select('*')->from(self::BATCHES)
			->where($this->eq($recent, 'owner', $owner))
			->andWhere($this->publicScope($recent, false))
			->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')
			->andWhere($recent->expr()->orX(
				$recent->expr()->notLike('request_id', $recent->createNamedParameter('dav:%')),
				$recent->expr()->eq('full_history', $recent->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)),
			))
			->andWhere($recent->expr()->eq('compact_receipt', $recent->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
			->andWhere($recent->expr()->gt('completed_at', $recent->createNamedParameter($this->time->getTime() - self::HISTORY_SECONDS, IQueryBuilder::PARAM_INT)))
			->setMaxResults(50);
		$qb->andWhere($qb->expr()->isNull('completed_at'))->andWhere($qb->expr()->neq('state', $qb->createNamedParameter('stopping')));
		// Query active batches first so a completion between the two queries cannot disappear.
		$batches = array_column(array_map($this->presentBatch(...), [...$this->all($qb), ...$this->all($recent)]), null, 'id');
		foreach (array_chunk(array_keys($batches), 250) as $ids) {
			$items = $this->db->getQueryBuilder();
			$items->select('batch_id', 'state')->addSelect($items->func()->count('*', 'item_count'))->from(self::ITEMS)
				->where($items->expr()->in('batch_id', $items->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)))
				->groupBy('batch_id', 'state');
			foreach ($this->all($items) as $row) {
				$batches[$row['batch_id']]['counts'][$row['state']] = (int)$row['item_count'];
			}
			$first = $this->db->getQueryBuilder();
			$first->select('batch_id', 'payload')->from(self::ITEMS)
				->where($first->expr()->in('batch_id', $first->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($first->expr()->eq('ordinal', $first->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
			foreach ($this->all($first) as $row) {
				$entry = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);
				$batches[$row['batch_id']]['first'] = array_intersect_key($entry, ['source' => true, 'destination' => true]);
			}
		}
		return array_values($batches);
	}

	public function listActive(string $owner): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(self::BATCHES)
			->where($this->eq($qb, 'owner', $owner))
			->andWhere($this->publicScope($qb, false))
			->andWhere($qb->expr()->in('state', $qb->createNamedParameter(['queued', 'running'], IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC');
		$batches = array_map(fn (array $batch): ?array => $this->get($owner, $batch['id']), $this->all($qb));
		return array_values(array_filter($batches, static fn (?array $batch): bool => $batch !== null && $batch['status'] !== 'completed'));
	}

	/** @param callable(): array<string, array> $resolveIdentities Files indexed by the caller-visible key */
	public function busy(callable $resolveIdentities): array {
		$occupied = $this->activeReservations();
		if ($occupied === []) {
			return [];
		}
		return array_keys(array_filter(
			$resolveIdentities(),
			static fn (array $identity): bool => self::hasOverlap([$identity], $occupied),
		));
	}

	private function activeReservations(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('reservations')->from(self::ITEMS)
			->where($qb->expr()->in('state', $qb->createNamedParameter(['queued', 'running'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->isNotNull('reservations'));
		$occupied = [];
		foreach ($this->all($qb) as $entry) {
			foreach (json_decode($entry['reservations'], true, flags: JSON_THROW_ON_ERROR) as $identity) {
				self::reserve($occupied, $identity);
			}
		}
		return $occupied;
	}

	private static function ancestors(string $path): iterable {
		while ($path !== '') {
			$end = strrpos($path, '/');
			$path = $end === false ? '' : substr($path, 0, $end);
			yield $path;
		}
	}

	private static function reserve(array &$occupied, array $identity): void {
		$scope = &$occupied[$identity['storage']];
		$path = $identity['path'];
		$scope['paths'][$path] = true;
		if ($identity['fileId'] !== null) {
			$scope['ids'][$identity['fileId']] = true;
		}
		foreach (self::ancestors($path) as $ancestor) {
			$scope['parents'][$ancestor] = true;
		}
	}

	private static function hasOverlap(array $identities, array $occupied): bool {
		foreach ($identities as $identity) {
			$scope = $occupied[$identity['storage']] ?? [];
			$path = $identity['path'];
			if (isset($scope['paths'][$path]) || isset($scope['parents'][$path])
				|| ($identity['fileId'] !== null && isset($scope['ids'][$identity['fileId']]))) {
				return true;
			}
			foreach (self::ancestors($path) as $ancestor) {
				if (isset($scope['paths'][$ancestor])) {
					return true;
				}
			}
		}
		return false;
	}

	/** Stop queued work, retaining a running item's reservation until its current mutation returns. */
	public function forget(string $owner, ?string $id): int {
		$list = $this->db->getQueryBuilder();
		$list->select('id')->from(self::BATCHES)->where($this->eq($list, 'owner', $owner))
			->andWhere($this->publicScope($list, false));
		if ($id !== null) {
			$list->andWhere($this->eq($list, 'id', $id));
		} else {
			$list->andWhere($list->expr()->orX(
				$list->expr()->in('state', $list->createNamedParameter(['queued', 'running'], IQueryBuilder::PARAM_STR_ARRAY)),
				$list->expr()->andX(
					$this->eq($list, 'state', 'completed'),
					$list->expr()->eq('compact_receipt', $list->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)),
					$list->expr()->orX(
						$list->expr()->notLike('request_id', $list->createNamedParameter('dav:%')),
						$list->expr()->eq('full_history', $list->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)),
					),
				),
			));
		}
		$removed = 0;
		foreach ($this->all($list) as $candidate) {
			$removed += $this->transaction(function () use ($candidate, $owner): int {
				$id = $candidate['id'];
				$lock = $this->db->getQueryBuilder()->update(self::BATCHES);
				$lock->set('id', $lock->createNamedParameter($id))->where($this->eq($lock, 'id', $id))
					->andWhere($this->eq($lock, 'owner', $owner))->executeStatement();
				$row = $this->db->getQueryBuilder();
				$row->select('*')->from(self::BATCHES)->where($this->eq($row, 'id', $id))
					->andWhere($this->eq($row, 'owner', $owner))->andWhere($this->publicScope($row, false));
				$batch = $this->one($row);
				if ($batch === null) {
					return 0;
				}
				$native = $batch['full_history'] || $batch['compact_receipt'] || str_starts_with($batch['request_id'], 'dav:');
				if (!$native && !in_array($batch['state'], ['running', 'stopping'], true)) {
					$this->deleteBatches([$id]);
					return 1;
				}
				if ($native) {
					$hide = $this->db->getQueryBuilder()->update(self::BATCHES);
					if ($batch['full_history']) {
						// Marker for deferred packing when the current item is still executing.
						$hide->set('packed_result', $hide->createNamedParameter('[]'));
					}
					$hide->set('compact_receipt', $hide->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
						->set('full_history', $hide->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
						->where($this->eq($hide, 'id', $id))->executeStatement();
					if ($batch['state'] === 'completed') {
						$this->compactClientResult($id);
						return 1;
					}
				}
				$now = $this->time->getTime();
				$cancel = $this->db->getQueryBuilder()->update(self::ITEMS);
				$cancel->set('state', $cancel->createNamedParameter('skipped'))
					->set('error', $cancel->createNamedParameter('operation_cancelled'))
					->set('completed_at', $cancel->createNamedParameter($now, IQueryBuilder::PARAM_INT))
					->where($this->eq($cancel, 'batch_id', $id))->andWhere($this->eq($cancel, 'state', 'queued'))->executeStatement();
				if (!$native || $batch['state'] === 'running') {
					$stop = $this->db->getQueryBuilder()->update(self::BATCHES);
					$stop->set('state', $stop->createNamedParameter('stopping'))->where($this->eq($stop, 'id', $id))->executeStatement();
				} elseif ($batch['state'] === 'queued') {
					$done = $this->db->getQueryBuilder()->update(self::BATCHES);
					$done->set('state', $done->createNamedParameter('completed'))
						->set('completed_at', $done->createNamedParameter($now, IQueryBuilder::PARAM_INT))
						->where($this->eq($done, 'id', $id))->executeStatement();
					$this->compactClientResult($id);
				}
				return 1;
			});
		}
		return $removed;
	}

	/** Read trusted input and inverse receipts only after checking ownership. */
	public function managementEntries(string $owner, string $id, string $action, ?int $ordinal): ?array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from(self::BATCHES)->where($this->eq($query, 'id', $id))
			->andWhere($this->eq($query, 'owner', $owner))->andWhere($this->publicScope($query, false));
		$batch = $this->one($query);
		if ($batch === null) {
			return null;
		}
		$items = $this->db->getQueryBuilder();
		$items->select('state', 'payload')->from(self::ITEMS)->where($this->eq($items, 'batch_id', $id))
			->andWhere($items->expr()->in('state', $items->createNamedParameter($action === 'retry'
				? ['failed', 'conflict', 'skipped'] : ['succeeded'], IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('ordinal', $action === 'retry' ? 'ASC' : 'DESC');
		if ($ordinal !== null) {
			$items->andWhere($this->eq($items, 'ordinal', $ordinal));
		}
		return $this->presentBatch($batch) + ['items' => array_map(static fn ($row) => json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR), $this->all($items))];
	}

	public function deleteForUser(string $owner): void {
		do {
			$batches = $this->db->getQueryBuilder();
			$batches->select('id')->from(self::BATCHES)->where($this->eq($batches, 'owner', $owner))
				->andWhere($this->publicScope($batches, false))
				->orderBy('id', 'ASC')->setMaxResults(200);
			$ids = array_column($this->all($batches), 'id');
			$this->deleteBatches($ids);
		} while ($ids !== []);
	}

	/**
	 * @return array{id: string, owner: string, operation: string, claim_token: string, public_context: ?string}|null
	 */
	public function claim(?string $id = null): ?array {
		$select = $this->db->getQueryBuilder();
		$select->select('id', 'owner', 'operation', 'public_context')->from(self::BATCHES)
			->where($this->eq($select, 'state', 'queued'))
			->orderBy('updated_at', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults(1);
		if ($id !== null) {
			$select->andWhere($this->eq($select, 'id', $id));
		}
		$candidate = $this->one($select);
		if ($candidate === null) {
			return null;
		}

		$token = bin2hex(random_bytes(16));
		$update = $this->db->getQueryBuilder();
		$update->update(self::BATCHES)
			->set('state', $update->createNamedParameter('running'))
			->set('claim_token', $update->createNamedParameter($token))
			->set('updated_at', $update->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
			->where($this->eq($update, 'id', $candidate['id']))
			->andWhere($this->eq($update, 'state', 'queued'));
		return $update->executeStatement() === 1 ? $candidate + ['claim_token' => $token] : null;
	}

	/**
	 * @return array{ordinal:int,payload:array}|null
	 */
	public function claimEntry(string $id, string $token): ?array {
		return $this->transaction(function () use ($id, $token): ?array {
			$now = $this->time->getTime();
			$touch = $this->batchUpdate($id, $token);
			$touch->set('updated_at', $touch->createNamedParameter($now, IQueryBuilder::PARAM_INT))->executeStatement();
			if (!$this->isClaimed($id, $token)) {
				return null;
			}
			$select = $this->db->getQueryBuilder();
			$select->select('ordinal', 'payload')->from(self::ITEMS)
				->where($this->eq($select, 'batch_id', $id))
				->andWhere($this->eq($select, 'state', 'queued'))
				->orderBy('ordinal', 'ASC')->setMaxResults(1);
			$candidate = $this->one($select);
			if ($candidate === null) {
				return null;
			}

			$update = $this->db->getQueryBuilder();
			$update->update(self::ITEMS)
				->set('state', $update->createNamedParameter('running'))
				->set('started_at', $update->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->where($this->eq($update, 'batch_id', $id))
				->andWhere($this->eq($update, 'ordinal', (int)$candidate['ordinal']))
				->andWhere($this->eq($update, 'state', 'queued'));
			if ($update->executeStatement() !== 1) {
				return null;
			}
			return ['ordinal' => (int)$candidate['ordinal'], 'payload' => json_decode($candidate['payload'], true, flags: JSON_THROW_ON_ERROR)];
		});
	}

	public function finishEntry(string $id, string $token, int $ordinal, string $status, ?string $error, ?array $payload = null): bool {
		return $this->transaction(function () use ($id, $token, $ordinal, $status, $error, $payload): bool {
			$now = $this->time->getTime();
			$touch = $this->batchUpdate($id, $token, true);
			$touch->set('updated_at', $touch->createNamedParameter($now, IQueryBuilder::PARAM_INT))->executeStatement();
			if (!$this->isClaimed($id, $token, true)) {
				return false;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update(self::ITEMS)
				->set('state', $qb->createNamedParameter($status))
				->set('error', $qb->createNamedParameter($error))
				->set('completed_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->where($this->eq($qb, 'batch_id', $id))
				->andWhere($this->eq($qb, 'ordinal', $ordinal))
				->andWhere($this->eq($qb, 'state', 'running'));
			if ($payload !== null) {
				$qb->set('payload', $qb->createNamedParameter(json_encode($payload, JSON_THROW_ON_ERROR)));
			}
			return $qb->executeStatement() === 1;
		});
	}

	public function release(string $id, string $token): bool {
		return $this->transaction(function () use ($id, $token): bool {
			$qb = $this->db->getQueryBuilder();
			$lock = $this->db->getQueryBuilder()->update(self::BATCHES);
			$lock->set('id', $lock->createNamedParameter($id))->where($this->eq($lock, 'id', $id))
				->andWhere($this->eq($lock, 'claim_token', $token))->executeStatement();
			$stop = $this->db->getQueryBuilder();
			$stop->select('id', 'compact_receipt')->from(self::BATCHES)->where($this->eq($stop, 'id', $id))
				->andWhere($this->eq($stop, 'claim_token', $token))->andWhere($this->eq($stop, 'state', 'stopping'));
			if (($stopped = $this->one($stop)) !== null) {
				if ($stopped['compact_receipt']) {
					$done = $this->db->getQueryBuilder()->update(self::BATCHES);
					$done->set('state', $done->createNamedParameter('completed'))
						->set('completed_at', $done->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT))
						->set('claim_token', $done->createNamedParameter(null))
						->where($this->eq($done, 'id', $id))->executeStatement();
					$this->compactClientResult($id);
				} else {
					$this->deleteBatches([$id]);
				}
				return false;
			}
			$qb->selectDistinct('state')->from(self::ITEMS)->where($this->eq($qb, 'batch_id', $id))
				->andWhere($qb->expr()->in('state', $qb->createNamedParameter(['queued', 'running'], IQueryBuilder::PARAM_STR_ARRAY)));
			$states = array_column($this->all($qb), 'state');
			if (in_array('running', $states, true)) {
				return false;
			}
			$now = $this->time->getTime();
			$update = $this->batchUpdate($id, $token);
			$update->set('state', $update->createNamedParameter($states === [] ? 'completed' : 'queued'))
				->set('claim_token', $update->createNamedParameter(null))
				->set('updated_at', $update->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				->set('completed_at', $update->createNamedParameter($states === [] ? $now : null));
			if ($update->executeStatement() !== 1) {
				return false;
			}
			if ($states === []) {
				$this->compactClientResult($id);
				return false;
			}
			return true;
		});
	}

	private function compactClientResult(string $id): void {
		$select = $this->db->getQueryBuilder();
		$select->select('id', 'packed_result', 'entry_count')->from(self::BATCHES)->where($this->eq($select, 'id', $id))
			->andWhere($select->expr()->isNull('public_context'))
			->andWhere($select->expr()->eq('full_history', $select->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
			->andWhere($select->expr()->orX(
				$select->expr()->like('request_id', $select->createNamedParameter('dav:%')),
				$select->expr()->eq('compact_receipt', $select->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)),
			));
		if (($batch = $this->one($select)) === null) {
			return;
		}
		if ($batch['packed_result'] !== null) {
			if ($batch['packed_result'] === '[]') {
				$this->packResult($id, (int)$batch['entry_count']);
			}
			return;
		}
		$update = $this->db->getQueryBuilder()->update(self::ITEMS);
		$update->set('payload', $update->createNamedParameter('{"source":""}'))
			->set('reservations', $update->createNamedParameter(null))
			->where($this->eq($update, 'batch_id', $id))->executeStatement();
	}

	/** Store runs of identical outcomes, excluding file paths and storage credentials. */
	private function packResult(string $id, int $total): void {
		$items = $this->db->getQueryBuilder();
		$items->select('ordinal', 'state', 'error', 'started_at', 'completed_at')->from(self::ITEMS)
			->where($this->eq($items, 'batch_id', $id))->orderBy('ordinal', 'ASC');
		$result = $items->executeQuery();
		$runs = [];
		$previous = null;
		$count = 0;
		try {
			while (($row = $result->fetchNumeric()) !== false) {
				[$ordinal, $state, $error, $start, $end] = $row;
				if ((int)$ordinal !== $count++ || !in_array($state, self::TERMINAL_RESULT, true)) {
					throw new \RuntimeException('Incomplete file operation receipt');
				}
				$outcome = [$state, $error, $start === null ? null : (int)$start, $end === null ? null : (int)$end];
				if ($previous === $outcome) {
					$runs[array_key_last($runs)][0]++;
				} else {
					$runs[] = [1, ...$outcome];
					$previous = $outcome;
				}
			}
		} finally {
			$result->closeCursor();
		}
		if ($count !== $total) {
			throw new \RuntimeException('Incomplete file operation receipt');
		}
		$save = $this->db->getQueryBuilder();
		$save->update(self::BATCHES)->set('packed_result', $save->createNamedParameter(json_encode($runs, JSON_THROW_ON_ERROR)))
			->where($this->eq($save, 'id', $id))->executeStatement();
		$drop = $this->db->getQueryBuilder();
		$drop->delete(self::ITEMS)->where($this->eq($drop, 'batch_id', $id))->executeStatement();
	}

	private function unpackResult(string $packed, int $after, int $limit): array {
		$entries = [];
		$counts = [];
		$first = 0;
		foreach (json_decode($packed, true, flags: JSON_THROW_ON_ERROR) as [$count, $status, $error, $start, $end]) {
			$counts[$status] = ($counts[$status] ?? 0) + $count;
			$next = $first + $count;
			for ($ordinal = max($first, $after + 1); $ordinal < $next && count($entries) < $limit; $ordinal++) {
				$entries[] = [
					'ordinal' => $ordinal, 'source' => '', 'destination' => null, 'fileId' => null, 'overwrite' => false,
					'status' => $status, 'error' => $error, 'startedAt' => $start, 'completedAt' => $end,
				];
			}
			$first = $next;
		}
		$last = $entries === [] ? null : end($entries)['ordinal'];
		return ['entries' => $entries, 'counts' => $counts, 'nextAfter' => $last !== null && $last + 1 < $first ? $last : null];
	}

	public function recoverAndPrune(): void {
		$now = $this->time->getTime();
		// The native job runner does not reclaim its reservations for 12 hours.
		$stale = $now - 43200;
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'claim_token')->from(self::BATCHES)->where($qb->expr()->in('state', $qb->createNamedParameter(['running', 'stopping'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->lt('updated_at', $qb->createNamedParameter($stale, IQueryBuilder::PARAM_INT)))
			->setMaxResults(20);
		foreach ($this->all($qb) as $batch) {
			$this->transaction(function () use ($batch, $stale, $now): void {
				$update = $this->batchUpdate($batch['id'], $batch['claim_token'], true);
				$update->set('updated_at', $update->createNamedParameter($now, IQueryBuilder::PARAM_INT))
					->andWhere($update->expr()->lt('updated_at', $update->createNamedParameter($stale, IQueryBuilder::PARAM_INT)));
				if ($update->executeStatement() !== 1) {
					return;
				}
				$items = $this->db->getQueryBuilder();
				$items->update(self::ITEMS)->set('state', $items->createNamedParameter('uncertain'))
					->set('error', $items->createNamedParameter('worker_interrupted'))
					->set('completed_at', $items->createNamedParameter($now, IQueryBuilder::PARAM_INT))
					->where($this->eq($items, 'batch_id', $batch['id']))
					->andWhere($this->eq($items, 'state', 'running'));
				$items->executeStatement();
				// A started operation can have taken effect. Resume only entries that never started.
				$this->release($batch['id'], $batch['claim_token']);
			});
		}

		$history = $this->db->getQueryBuilder();
		$history->select('id')->from(self::BATCHES)->where($this->eq($history, 'state', 'completed'))
			->andWhere($history->expr()->lte('completed_at', $history->createNamedParameter($now - self::HISTORY_SECONDS, IQueryBuilder::PARAM_INT)))
			->orderBy('completed_at', 'ASC')->addOrderBy('id', 'ASC')
			->setMaxResults(20);
		$this->deleteBatches(array_column($this->all($history), 'id'));
	}

	private function deleteBatches(array $ids): void {
		if ($ids === []) {
			return;
		}
		$this->transaction(function () use ($ids): void {
			// Workers acquire the batch row before updating an entry. Deletion uses the same lock order.
			foreach ([self::BATCHES => 'id', self::ITEMS => 'batch_id'] as $table => $key) {
				$delete = $this->db->getQueryBuilder();
				$delete->delete($table)->where($delete->expr()->in($key, $delete->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)));
				$delete->executeStatement();
			}
		});
	}

	private function batchUpdate(string $id, string $token, bool $includeStopping = false): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		return $qb->update(self::BATCHES)->where($this->eq($qb, 'id', $id))
			->andWhere($this->eq($qb, 'claim_token', $token))
			->andWhere($qb->expr()->in('state', $qb->createNamedParameter($includeStopping ? ['running', 'stopping'] : ['running'], IQueryBuilder::PARAM_STR_ARRAY)));
	}

	private function isClaimed(string $id, string $token, bool $includeStopping = false): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from(self::BATCHES)->where($this->eq($qb, 'id', $id))
			->andWhere($this->eq($qb, 'claim_token', $token))
			->andWhere($qb->expr()->in('state', $qb->createNamedParameter($includeStopping ? ['running', 'stopping'] : ['running'], IQueryBuilder::PARAM_STR_ARRAY)));
		return $this->one($qb) !== null;
	}

	private function presentBatch(array $batch): array {
		return [
			'id' => $batch['id'],
			'operation' => $batch['operation'],
			'action' => str_starts_with($batch['request_id'], 'act:') ? explode(':', $batch['request_id'])[1] : null,
			'emptyTrash' => $batch['payload_hash'] === hash('sha256', 'empty-trash'),
			'mode' => 'server',
			'status' => $batch['state'],
			'total' => (int)$batch['entry_count'],
			'createdAt' => (int)$batch['created_at'],
			'updatedAt' => (int)$batch['updated_at'],
			'completedAt' => isset($batch['completed_at']) ? (int)$batch['completed_at'] : null,
		];
	}

	private function presentEntry(array $row): array {
		$payload = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);
		return [
			'ordinal' => (int)$row['ordinal'],
			'source' => $payload['source'],
			'destination' => $payload['destination'] ?? null,
			'fileId' => $payload['fileId'] ?? null,
			'overwrite' => $payload['overwrite'] ?? false,
			'status' => $row['state'],
			'error' => $row['error'],
			'startedAt' => isset($row['started_at']) ? (int)$row['started_at'] : null,
			'completedAt' => isset($row['completed_at']) ? (int)$row['completed_at'] : null,
		];
	}

	private function publicScope(IQueryBuilder $qb, bool $public): string {
		return $public ? $qb->expr()->isNotNull('public_context') : $qb->expr()->isNull('public_context');
	}

	private function eq(IQueryBuilder $qb, string $name, string|int $value): mixed {
		return $qb->expr()->eq($name, $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
	}

	private function one(IQueryBuilder $qb): ?array {
		$result = $qb->executeQuery();
		try {
			return $result->fetchAssociative() ?: null;
		} finally {
			$result->closeCursor();
		}
	}

	private function all(IQueryBuilder $qb): array {
		$result = $qb->executeQuery();
		try {
			return $result->fetchAll();
		} finally {
			$result->closeCursor();
		}
	}

	private function insert(string $table, array $values): void {
		$qb = $this->db->getQueryBuilder()->insert($table);
		foreach ($values as $column => $value) {
			$type = match (true) {
				is_int($value) => IQueryBuilder::PARAM_INT,
				is_bool($value) => IQueryBuilder::PARAM_BOOL,
				default => IQueryBuilder::PARAM_STR,
			};
			$qb->setValue($column, $qb->createNamedParameter($value, $type));
		}
		$qb->executeStatement();
	}

	private function transaction(callable $callback): mixed {
		$this->db->beginTransaction();
		try {
			$result = $callback();
			$this->db->commit();
			return $result;
		} catch (Throwable $error) {
			$this->db->rollBack();
			throw $error;
		}
	}
}
