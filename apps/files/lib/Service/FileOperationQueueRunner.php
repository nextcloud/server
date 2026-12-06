<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use Psr\Log\LoggerInterface;
use Throwable;

class FileOperationQueueRunner {
	public function __construct(
		private FileOperationQueue $queue,
		private FileOperationExecutor $executor,
		private LoggerInterface $logger,
		private PublicFileOperationExecutor $publicExecutor,
	) {
	}

	public function process(?string $id = null): bool {
		$batch = $this->queue->claim($id);
		if ($batch === null) {
			return false;
		}

		$deadline = microtime(true) + 45;
		try {
			do {
				$entry = $this->queue->claimEntry($batch['id'], $batch['claim_token']);
				if ($entry === null) {
					break;
				}
				$result = [];
				try {
					$result = isset($batch['public_context'])
						? $this->publicExecutor->execute(json_decode($batch['public_context'], true, flags: JSON_THROW_ON_ERROR), $batch['operation'], $entry['payload'])
						: $this->executor->execute($batch['owner'], $batch['operation'], $entry['payload']);
					$status = $result['status'] ?? null;
					$error = $result['error'] ?? null;
					if (!in_array($status, FileOperationQueue::TERMINAL_RESULT, true)) {
						$status = 'uncertain';
						$error = 'result_unknown';
					}
				} catch (Throwable $exception) {
					$this->logger->error('File operation did not return a confirmed result', [
						'batchId' => $batch['id'],
						'ordinal' => $entry['ordinal'],
						'exception' => $exception,
					]);
					$status = 'uncertain';
					$error = 'result_unknown';
				}
				$payload = $status === 'succeeded' && !isset($batch['public_context']) && isset($result['reverse'])
					? $entry['payload'] + ['reverse' => $result['reverse']] : null;
				if (!$this->queue->finishEntry($batch['id'], $batch['claim_token'], $entry['ordinal'], $status, $error, $payload)) {
					break;
				}
			} while (microtime(true) < $deadline);
		} finally {
			$hasPending = $this->queue->release($batch['id'], $batch['claim_token']);
		}
		return $hasPending;
	}
}
