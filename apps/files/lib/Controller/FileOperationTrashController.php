<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Controller;

use DomainException;
use InvalidArgumentException;
use OCA\Files\BackgroundJob\FileOperationWakeJob;
use OCA\Files\Service\FileOperationClientProtocol;
use OCA\Files\Service\FileOperationExecutionSettings;
use OCA\Files\Service\FileOperationExecutor;
use OCA\Files\Service\FileOperationQueue;
use OCA\Files\Service\FileOperationRequiresClientSession;
use OCA\Files_Trashbin\Service\ConfigService;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCA\Files_Trashbin\Trash\LegacyTrashBackend;
use OCA\Files_Trashbin\Trash\TrashItem;
use OCA\Files_Trashbin\Trashbin;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\Route;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Lockdown\ILockdownManager;
use Psr\Log\LoggerInterface;
use Throwable;

class FileOperationTrashController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $session,
		private FileOperationExecutionSettings $settings,
		private FileOperationQueue $queue,
		private IJobList $jobs,
		private FileOperationExecutor $executor,
		private ILockdownManager $lockdown,
		private IAppManager $apps,
		private IConfig $config,
		private LoggerInterface $logger,
		private ?ITrashManager $trashManager = null,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'POST', url: '/api/v1/operation-batches/empty-trash')]
	#[UserRateLimit(limit: 15, period: 60)]
	public function emptyTrash(string $requestId, bool $compact = false): DataResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new DataResponse(['code' => 'authentication_required'], Http::STATUS_UNAUTHORIZED);
		}
		if (!$user->isEnabled() || !$this->lockdown->canAccessFilesystem()) {
			return new DataResponse(['code' => 'operation_forbidden'], Http::STATUS_FORBIDDEN);
		}
		if (str_starts_with($requestId, 'dav:') || str_starts_with($requestId, 'act:') || preg_match('/\A[a-zA-Z0-9_.:-]{1,64}\z/', $requestId) !== 1) {
			return new DataResponse(['code' => 'invalid_operation_batch'], Http::STATUS_BAD_REQUEST);
		}

		$owner = $user->getUID();
		$hash = hash('sha256', 'empty-trash');
		$existing = $this->queue->findRequest($owner, $requestId);
		if ($existing !== null) {
			return hash_equals($existing['payload_hash'], $hash)
				? $this->accepted($owner, $existing['id'], $compact)
				: new DataResponse(['code' => 'request_id_conflict'], Http::STATUS_CONFLICT);
		}
		if (!$this->settings->isServerMode()) {
			return new DataResponse(['code' => 'client_mode'], Http::STATUS_CONFLICT);
		}
		if ($this->trashManager === null || !$this->apps->isEnabledForUser('files_trashbin', $user)
			|| !ConfigService::getDeleteFromTrashEnabled($this->config)) {
			return new DataResponse(['code' => 'operation_forbidden'], Http::STATUS_FORBIDDEN);
		}
		if (!$this->config->getSystemValueBool('filelocking.enabled', true)) {
			return new DataResponse(['code' => 'requires_client_session'], Http::STATUS_CONFLICT);
		}

		$root = 'trashbin/' . rawurlencode($owner) . '/trash/';
		$entries = [];
		foreach ($this->trashManager->listTrashRoot($user) as $item) {
			if (!$item->isRootItem()) {
				continue;
			}
			$isLegacy = $item instanceof TrashItem && $item->getTrashBackend() instanceof LegacyTrashBackend;
			$name = $isLegacy ? ltrim($item->getTrashPath(), '/') : Trashbin::getTrashFilename($item->getName(), $item->getDeletedTime());
			$source = $root . rawurlencode($name);
			$fileId = $item->getId();
			$recordId = $isLegacy && $fileId > 0 ? $item->getTrashRecordId() : null;
			$entry = ['source' => $source, 'fileId' => $fileId > 0 ? $fileId : null, 'trashRecordId' => $recordId];
			if ($recordId !== null) {
				try {
					$entries[] = $this->executor->validate($owner, 'delete', $entry);
					continue;
				} catch (FileOperationRequiresClientSession) {
					return new DataResponse(['code' => 'requires_client_session'], Http::STATUS_CONFLICT);
				} catch (InvalidArgumentException) {
					$entry['trashRecordId'] = null;
				}
			}
			$entries[] = $entry;
		}

		try {
			$id = $this->queue->enqueue($owner, $requestId, 'delete', $hash, $entries, compactReceipt: FileOperationClientProtocol::requestsCompactReceipt($this->request), fullHistory: FileOperationClientProtocol::requestsFullHistory($this->request));
		} catch (DomainException) {
			return new DataResponse(['code' => 'request_id_conflict'], Http::STATUS_CONFLICT);
		}
		try {
			$this->jobs->add(FileOperationWakeJob::class, ['id' => $id]);
		} catch (Throwable $error) {
			$this->logger->error('Could not notify the file-operation worker', ['batchId' => $id, 'exception' => $error]);
		}
		return $this->accepted($owner, $id, $compact);
	}

	private function accepted(string $owner, string $id, bool $compact): DataResponse {
		$batch = $this->queue->get($owner, $id, compact: $compact);
		return $batch === null
			? new DataResponse(['code' => 'accepted_batch_unavailable', 'id' => $id], Http::STATUS_SERVICE_UNAVAILABLE)
			: new DataResponse($batch, Http::STATUS_ACCEPTED);
	}
}
