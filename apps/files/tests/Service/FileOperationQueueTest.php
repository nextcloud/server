<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use DomainException;
use OCA\Files\Listener\CleanupFileOperationsListener;
use OCA\Files\Service\FileOperationIdentity;
use OCA\Files\Service\FileOperationQueue;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Server;
use OCP\User\Events\UserDeletedEvent;
use Override;
use Test\TestCase;

/**
 * @group DB
 */
class FileOperationQueueTest extends TestCase {
	private IDBConnection $db;
	private FileOperationQueue $queue;
	private string $owner;
	private int $now;
	private array $batchIds = [];

	#[Override]
	protected function setUp(): void {
		parent::setUp();
		$this->owner = 'operation-fixture-' . bin2hex(random_bytes(8));
		$this->now = time();
		$this->db = Server::get(IDBConnection::class);
		$clock = $this->createStub(ITimeFactory::class);
		$clock->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->queue = new FileOperationQueue($this->db, $clock);
	}

	#[Override]
	protected function tearDown(): void {
		if ($this->batchIds !== []) {
			foreach (['files_op_batches' => 'id', 'files_op_items' => 'batch_id'] as $table => $column) {
				$qb = $this->db->getQueryBuilder();
				$ids = $qb->createNamedParameter($this->batchIds, IQueryBuilder::PARAM_STR_ARRAY);
				$qb->delete($table)->where($qb->expr()->in($column, $ids))->executeStatement();
			}
		}
		parent::tearDown();
	}

	public function testFirstAdmissionCreatesTheMissingMutexRow(): void {
		$drop = $this->db->getQueryBuilder();
		$drop->delete('files_op_admission')->where($drop->expr()->eq('id', $drop->createNamedParameter(1, IQueryBuilder::PARAM_INT)))->executeStatement();
		$this->batchIds[] = $this->queue->enqueue($this->owner, 'first-mutex', 'delete', hash('sha256', 'first'), [['source' => 'files/a/source']]);
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('files_op_admission')->where($qb->expr()->eq('id', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
		self::assertEquals([1], $qb->executeQuery()->fetchFirstColumn());
	}

	public function testForgetFinishesCurrentItemBeforeReleasingItsReservation(): void {
		$source = ['storage' => 999, 'fileId' => 123, 'path' => 'qa/test'];
		$this->batchIds[] = $id = $this->queue->enqueue($this->owner, 'cancel', 'delete', hash('sha256', 'cancel'), [
			['source' => 'files/a/test', 'reservations' => [$source]], ['source' => 'files/a/next'],
		]);
		$token = $this->queue->claim($id)['claim_token'];
		self::assertSame(0, $this->queue->claimEntry($id, $token)['ordinal']);
		self::assertSame(0, $this->queue->forget('another-user', $id));
		self::assertSame(1, $this->queue->forget($this->owner, $id));
		self::assertSame([], $this->queue->listRecent($this->owner));
		self::assertSame(['test'], $this->queue->busy(fn () => ['test' => $source]));
		self::assertNull($this->queue->claimEntry($id, $token));
		self::assertFalse($this->queue->release($id, $token));
		self::assertNull($this->queue->get($this->owner, $id));
		self::assertSame([], $this->queue->busy(fn () => ['test' => $source]));
	}

	public function testManagementReceiptIsPrivateAndAmbiguousWorkCannotBeRetried(): void {
		$payload = ['source' => 'files/a/test', 'fileId' => 17];
		$this->batchIds[] = $id = $this->queue->enqueue($this->owner, 'manage', 'delete', hash('sha256', 'manage'), [$payload, $payload]);
		$token = $this->queue->claim($id)['claim_token'];
		$this->queue->claimEntry($id, $token);
		$receipt = ['operation' => 'restore', 'entry' => ['trashRecordId' => 77]];
		$this->queue->finishEntry($id, $token, 0, 'succeeded', null, $payload + ['reverse' => $receipt]);
		$this->queue->claimEntry($id, $token);
		$this->queue->finishEntry($id, $token, 1, 'uncertain', 'worker_interrupted');
		$this->queue->release($id, $token);
		self::assertSame($receipt, $this->queue->managementEntries($this->owner, $id, 'undo', 0)['items'][0]['reverse']);
		self::assertNull($this->queue->managementEntries('another-user', $id, 'undo', null));
		self::assertSame([], $this->queue->managementEntries($this->owner, $id, 'retry', null)['items']);
		self::assertArrayNotHasKey('reverse', $this->queue->get($this->owner, $id)['entries'][0]);
	}

	public function testForgettingRunningNativeBatchKeepsItsOutcomeForReplay(): void {
		$request = 'dav:09766a0c-13f4-4889-8468-6dee95102ad9';
		$source = ['source' => 'files/a/in-progress'];
		$this->batchIds[] = $id = $this->queue->enqueue($this->owner, $request, 'delete', hash('sha256', $request), [$source, $source], fullHistory: true);
		$token = $this->queue->claim($id)['claim_token'];
		self::assertSame(0, $this->queue->claimEntry($id, $token)['ordinal']);
		self::assertSame(1, $this->queue->forget($this->owner, $id));
		self::assertSame([], $this->queue->listRecent($this->owner));
		self::assertTrue($this->queue->finishEntry($id, $token, 0, 'succeeded', null));
		self::assertNull($this->queue->claimEntry($id, $token));
		self::assertFalse($this->queue->release($id, $token));
		$receipt = $this->queue->get($this->owner, $id);
		self::assertSame('completed', $receipt['status']);
		self::assertSame(['succeeded', 'skipped'], array_column($receipt['entries'], 'status'));
		self::assertSame(['', ''], array_column($receipt['entries'], 'source'));
		self::assertSame($id, $this->queue->findRequest($this->owner, $request)['id']);
		self::assertSame('operation_cancelled', $receipt['entries'][1]['error']);
		self::assertSame(['succeeded' => 1, 'skipped' => 1], $this->queue->get($this->owner, $id, compact: true)['counts']);
		self::assertSame(['entries' => [$receipt['entries'][0]], 'nextAfter' => 0], $this->queue->entryPage($this->owner, $id, -1, 1));
		self::assertSame(['entries' => [$receipt['entries'][1]], 'nextAfter' => null], $this->queue->entryPage($this->owner, $id, 0, 1));
		$items = $this->db->getQueryBuilder();
		$items->select('ordinal')->from('files_op_items')->where($items->expr()->eq('batch_id', $items->createNamedParameter($id)));
		self::assertSame([], $items->executeQuery()->fetchFirstColumn());
		self::assertSame(1, $this->queue->forget($this->owner, $id));
		self::assertSame($receipt, $this->queue->get($this->owner, $id));
	}

	public function testNativeFullHistoryRetainsNamesUntilExplicitlyCleared(): void {
		$request = 'dav:d0248a06-a551-4245-a31a-384a053761b3';
		$source = 'files/alice/kept';
		$this->batchIds[] = $id = $this->queue->enqueue($this->owner, $request, 'move', hash('sha256', $request), [
			['source' => $source], ['source' => $source . '2'],
		], fullHistory: true);
		$token = $this->queue->claim($id)['claim_token'];
		foreach ([0, 1] as $ordinal) {
			self::assertSame($ordinal, $this->queue->claimEntry($id, $token)['ordinal']);
			self::assertTrue($this->queue->finishEntry($id, $token, $ordinal, 'succeeded', null));
		}
		self::assertFalse($this->queue->release($id, $token));
		self::assertSame($id, $this->queue->listRecent($this->owner)[0]['id']);
		$page = $this->queue->entryPage($this->owner, $id, -1, 1);
		self::assertSame($source, $page['entries'][0]['source']);
		self::assertSame(0, $page['nextAfter']);
		self::assertNull($this->queue->entryPage('other', $id, -1, 1));
		self::assertNull($this->queue->entryPage($this->owner, $id, 0, 1)['nextAfter']);
		self::assertSame(1, $this->queue->forget($this->owner, $id));
		self::assertSame([], $this->queue->listRecent($this->owner));
		self::assertSame($id, $this->queue->findRequest($this->owner, $request)['id']);
		self::assertSame(['', ''], array_column($this->queue->get($this->owner, $id)['entries'], 'source'));
	}

	public function testReservesAliasedSharedItemsAcrossOwnersAndAcceptsFreeEntries(): void {
		$shared = ['storage' => 401, 'fileId' => 333, 'path' => 'shared/leaf.txt'];
		$parent = ['storage' => 401, 'fileId' => 332, 'path' => 'shared'];
		$free = ['storage' => 402, 'fileId' => 334, 'path' => 'shared/leaf.txt'];
		$this->batchIds[] = $first = $this->queue->enqueue($this->owner, 'first', 'delete', hash('sha256', 'first'), [
			['source' => 'files/owner/original/leaf.txt', 'reservations' => [$shared]],
		]);
		self::assertSame(['alias'], $this->queue->busy(static fn () => ['alias' => $shared, 'unrelated' => $free]));
		$other = $this->owner . '-other';
		$this->batchIds[] = $second = $this->queue->enqueue($other, 'second', 'delete', hash('sha256', 'second'), [
			['source' => 'files/other/renamed-share', 'reservations' => [$parent]],
			['source' => 'files/other/free/leaf.txt', 'reservations' => [$free]],
		]);
		$result = $this->queue->get($other, $second);
		self::assertSame(['skipped', 'queued'], array_column($result['entries'], 'status'));
		self::assertSame('file_busy', $result['entries'][0]['error']);
		self::assertSame([$first], array_column($this->queue->listActive($this->owner), 'id'));
		$claim = $this->queue->claim($first);
		$this->queue->claimEntry($first, $claim['claim_token']);
		self::assertTrue($this->queue->finishEntry($first, $claim['claim_token'], 0, 'succeeded', null));
		$this->queue->release($first, $claim['claim_token']);
		self::assertSame([], $this->queue->busy(static fn () => ['alias' => $shared]));
	}

	public function testPrunesWebHistoryAt24HoursAndKeepsCompactDavResult(): void {
		$then = $this->now = 1700000000;
		$this->batchIds[] = $dav = $this->queue->enqueue($this->owner, 'dav:fixture', 'delete', hash('sha256', 'dav'), [
			['source' => 'files/owner/native.txt', 'admissionError' => 'file_busy'],
		]);
		$this->batchIds[] = $web = $this->queue->enqueue($this->owner, 'web', 'delete', hash('sha256', 'web'), [
			['source' => 'files/owner/web.txt', 'admissionError' => 'file_busy'],
		]);
		self::assertSame('', $this->queue->get($this->owner, $dav)['entries'][0]['source']);
		self::assertSame('file_busy', $this->queue->get($this->owner, $dav)['entries'][0]['error']);
		$summaries = $this->queue->listRecent($this->owner);
		self::assertSame([$web], array_column($summaries, 'id'));
		self::assertSame(['skipped' => 1], $summaries[0]['counts']);
		self::assertSame(['source' => 'files/owner/web.txt'], $summaries[0]['first']);
		self::assertFalse($summaries[0]['emptyTrash']);
		$this->now = $then + 86399;
		$this->queue->recoverAndPrune();
		self::assertNotNull($this->queue->get($this->owner, $web));
		$this->now++;
		self::assertSame([], $this->queue->listRecent($this->owner));
		$this->queue->recoverAndPrune();
		self::assertNull($this->queue->get($this->owner, $web));
		self::assertNull($this->queue->get($this->owner, $dav));
	}

	public function testNativeOcsReceiptKeepsPartialOutcomesAndOriginalUuidWithoutListingCompletedPaths(): void {
		$request = 'a0f12345-1234-1234-1234-123456789abc';
		$hash = hash('sha256', 'empty-trash');
		$entries = [['source' => 'trashbin/owner/trash/a.d1'], ['source' => 'trashbin/owner/trash/b.d2', 'admissionError' => 'file_busy']];
		$this->batchIds[] = $id = $this->queue->enqueue($this->owner, $request, 'delete', $hash, $entries, compactReceipt: true);
		self::assertSame($id, $this->queue->listRecent($this->owner)[0]['id']);
		self::assertSame($entries[0]['source'], $this->queue->get($this->owner, $id)['entries'][0]['source']);
		$claim = $this->queue->claim($id);
		self::assertSame(0, $this->queue->claimEntry($id, $claim['claim_token'])['ordinal']);
		self::assertTrue($this->queue->finishEntry($id, $claim['claim_token'], 0, 'succeeded', null));
		self::assertFalse($this->queue->release($id, $claim['claim_token']));
		// A repeated submission made by an older client has the same identity and cannot resnapshot trash.
		self::assertSame($id, $this->queue->enqueue($this->owner, $request, 'delete', $hash, []));
		self::assertSame($id, $this->queue->findRequest($this->owner, $request)['id']);
		self::assertNull($this->queue->findRequest('another-owner', $request));
		self::assertSame([], $this->queue->listRecent($this->owner));
		$receipt = $this->queue->get($this->owner, $id);
		self::assertTrue($receipt['emptyTrash']);
		self::assertSame(2, $receipt['total']);
		self::assertSame(['', ''], array_column($receipt['entries'], 'source'));
		self::assertSame(['succeeded', 'skipped'], array_column($receipt['entries'], 'status'));
		self::assertSame([null, 'file_busy'], array_column($receipt['entries'], 'error'));
		$this->now += 86400;
		$this->queue->recoverAndPrune();
		self::assertNull($this->queue->get($this->owner, $id));
	}

	public function testTrashReservationMatchesDescendantsOnlyInOwnersTrash(): void {
		$source = 'trashbin/' . $this->owner . '/trash/archive%20folder.d1000';
		$this->batchIds[] = $parent = $this->queue->enqueue($this->owner, 'trash-folder', 'delete', hash('sha256', $source), [[
			'source' => $source,
			'reservations' => [FileOperationIdentity::forTrash(rawurldecode($source))],
		]]);
		$child = $source . '/child.txt';
		$visible = '/nc/remote.php/dav/' . $child;
		$foreign = str_replace($this->owner, $this->owner . '-other', $visible);
		$identity = new FileOperationIdentity($this->db);
		self::assertSame([$visible], $this->queue->busy(fn () => $identity->fromTrashSources($this->owner, '/nc', [$visible, $foreign])));
		$this->batchIds[] = $second = $this->queue->enqueue($this->owner, 'trash-child', 'delete', hash('sha256', $child), [[
			'source' => $child,
			'reservations' => [FileOperationIdentity::forTrash(rawurldecode($child))],
		]]);
		self::assertSame('file_busy', $this->queue->get($this->owner, $second)['entries'][0]['error']);
		self::assertSame([$parent], array_column($this->queue->listActive($this->owner), 'id'));
	}

	public function testPublicBatchesAreScopedToTheirGuestSession(): void {
		$entry = ['source' => 'test.txt', 'fileId' => 31];
		$context = ['shareId' => 'ocinternal:1', 'seal' => 'server-proof'];
		$this->batchIds[] = $id = $this->queue->enqueue($this->owner, 'test-guest-request', 'delete', hash('sha256', 'guest'), [$entry], $context);
		self::assertNull($this->queue->get($this->owner, $id));
		self::assertNull($this->queue->get('another-guest', $id, true));
		self::assertNull($this->queue->findRequest($this->owner, 'test-guest-request'));
		self::assertSame([], $this->queue->listRecent($this->owner));
		$guestBatch = $this->queue->get($this->owner, $id, true);
		self::assertSame($id, $guestBatch['id']);
		self::assertSame([$entry['source']], array_column($guestBatch['entries'], 'source'));
		self::assertArrayNotHasKey('public_context', $guestBatch);
		self::assertSame($context, json_decode($this->queue->claim($id)['public_context'], true, flags: JSON_THROW_ON_ERROR));
		$this->queue->deleteForUser($this->owner);
		self::assertSame($id, $this->queue->get($this->owner, $id, true)['id']);
	}

	public function testRequestReplayAndOwnerIsolation(): void {
		$id = $this->enqueue();
		self::assertNull($this->queue->get('another-user', $id));
		self::assertSame([], $this->queue->listRecent('another-user'));
		self::assertSame($id, $this->enqueue());
		self::assertSame([$id], array_column($this->queue->listRecent($this->owner), 'id'));
		self::assertSame([0, 1], array_column($this->queue->get($this->owner, $id)['entries'], 'ordinal'));

		$this->expectException(DomainException::class);
		$this->enqueue(str_repeat('2', 64));
	}

	public function testClaimsAreExclusiveAndResultsAreKeptInSubmissionOrder(): void {
		$id = $this->enqueue();
		$batch = $this->queue->claim($id);
		self::assertNotNull($batch);
		self::assertNull($this->queue->claim($id));
		self::assertNull($this->queue->claimEntry($id, 'wrong-token'));
		$first = $this->queue->claimEntry($id, $batch['claim_token']);
		self::assertSame(0, $first['ordinal']);
		self::assertFalse($this->queue->release($id, $batch['claim_token']));
		self::assertTrue($this->queue->finishEntry($id, $batch['claim_token'], 0, 'conflict', 'destination_exists'));
		self::assertTrue($this->queue->release($id, $batch['claim_token']));
		$next = $this->queue->claim($id);
		self::assertNotNull($next);
		self::assertNotSame($batch['claim_token'], $next['claim_token']);
		self::assertNull($this->queue->claimEntry($id, $batch['claim_token']));
		self::assertSame(1, $this->queue->claimEntry($id, $next['claim_token'])['ordinal']);
		self::assertTrue($this->queue->finishEntry($id, $next['claim_token'], 1, 'succeeded', null));
		self::assertFalse($this->queue->release($id, $next['claim_token']));

		$result = $this->queue->get($this->owner, $id);
		self::assertSame('completed', $result['status']);
		self::assertSame(['conflict', 'succeeded'], array_column($result['entries'], 'status'));
		self::assertSame(['destination_exists', null], array_column($result['entries'], 'error'));
	}

	public function testRecoveryNeverRepeatsAnInterruptedWrite(): void {
		$realNow = $this->now;
		$this->now -= 43201;
		$id = $this->enqueue();
		$batch = $this->queue->claim($id);
		self::assertNotNull($batch);
		self::assertSame(0, $this->queue->claimEntry($id, $batch['claim_token'])['ordinal']);
		$this->now = $realNow;
		$this->queue->recoverAndPrune();

		self::assertFalse($this->queue->finishEntry($id, $batch['claim_token'], 0, 'succeeded', null));
		$result = $this->queue->get($this->owner, $id);
		self::assertSame('queued', $result['status']);
		self::assertSame(['uncertain', 'queued'], array_column($result['entries'], 'status'));

		$next = $this->queue->claim($id);
		self::assertNotNull($next);
		self::assertSame(1, $this->queue->claimEntry($id, $next['claim_token'])['ordinal']);
		self::assertTrue($this->queue->finishEntry($id, $next['claim_token'], 1, 'succeeded', null));
		self::assertFalse($this->queue->release($id, $next['claim_token']));

		$result = $this->queue->get($this->owner, $id);
		self::assertSame('completed', $result['status']);
		self::assertSame(['uncertain', 'succeeded'], array_column($result['entries'], 'status'));
	}

	public function testUserDeletionRemovesHistoryAndInvalidatesTheWorkerClaim(): void {
		$id = $this->enqueue();
		$batch = $this->queue->claim($id);
		self::assertNotNull($batch);
		self::assertSame(0, $this->queue->claimEntry($id, $batch['claim_token'])['ordinal']);

		$otherOwner = $this->owner . '-other';
		$otherId = $this->queue->enqueue($otherOwner, 'test-request', 'delete', str_repeat('1', 64), [
			['source' => 'files/' . $otherOwner . '/a.txt', 'fileId' => 47],
		]);
		$this->batchIds[] = $otherId;

		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn($this->owner);
		(new CleanupFileOperationsListener($this->queue))->handle(new UserDeletedEvent($user));

		self::assertNull($this->queue->findRequest($this->owner, 'test-request'));
		self::assertNull($this->queue->get($this->owner, $id));
		self::assertSame([], $this->queue->listRecent($this->owner));
		self::assertNull($this->queue->claimEntry($id, $batch['claim_token']));
		self::assertFalse($this->queue->finishEntry($id, $batch['claim_token'], 0, 'succeeded', null));
		self::assertFalse($this->queue->release($id, $batch['claim_token']));
		self::assertSame($otherId, $this->queue->get($otherOwner, $otherId)['id']);
		self::assertNotSame($id, $this->enqueue());

		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('ordinal')->from('files_op_items')
			->where($qb->expr()->eq('batch_id', $qb->createNamedParameter($id)))->executeQuery();
		try {
			self::assertFalse($result->fetchOne());
		} finally {
			$result->closeCursor();
		}
	}

	private function enqueue(string $hash = ''): string {
		$id = $this->queue->enqueue($this->owner, 'test-request', 'delete', $hash ?: str_repeat('1', 64), [
			['source' => 'files/' . $this->owner . '/a.txt', 'fileId' => 45],
			['source' => 'files/' . $this->owner . '/b.txt', 'fileId' => 46],
		]);
		$this->batchIds[] = $id;
		return $id;
	}
}
