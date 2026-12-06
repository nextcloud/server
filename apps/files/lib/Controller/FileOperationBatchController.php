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
use OCA\Files\Service\FileOperationIdentity;
use OCA\Files\Service\FileOperationQueue;
use OCA\Files\Service\FileOperationRequiresClientSession;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\Route;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Lockdown\ILockdownManager;
use OCP\Security\ICrypto;
use OCP\Server;
use Psr\Log\LoggerInterface;
use Throwable;

class FileOperationBatchController extends OCSController {
	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $session,
		private FileOperationExecutionSettings $settings,
		private FileOperationQueue $queue,
		private IJobList $jobs,
		private FileOperationExecutor $executor,
		private ILockdownManager $lockdown,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'POST', url: '/api/v1/operation-batches')]
	#[UserRateLimit(limit: 60, period: 60)]
	public function submit(string $requestId, string $operation, array $entries): DataResponse {
		$owner = $this->session->getUser()?->getUID();
		if ($owner === null) {
			return new DataResponse(['code' => 'authentication_required'], Http::STATUS_UNAUTHORIZED);
		}
		if (!$this->lockdown->canAccessFilesystem()) {
			return new DataResponse(['code' => 'operation_forbidden'], Http::STATUS_FORBIDDEN);
		}
		if (str_starts_with($requestId, 'dav:') || str_starts_with($requestId, 'act:') || preg_match('/\A[a-zA-Z0-9_.:-]{1,64}\z/', $requestId) !== 1
			|| !in_array($operation, ['move', 'copy', 'delete'], true)
			|| !array_is_list($entries) || $entries === [] || count($entries) > 500) {
			return new DataResponse(['code' => 'invalid_operation_batch'], Http::STATUS_BAD_REQUEST);
		}
		$payload = json_encode([$operation, $entries]);
		if ($payload === false || strlen($payload) > 1024 * 1024) {
			return new DataResponse(['code' => 'invalid_operation_batch'], Http::STATUS_BAD_REQUEST);
		}
		$hash = hash('sha256', $payload);

		$existing = $this->queue->findRequest($owner, $requestId);
		if ($existing !== null) {
			if (!hash_equals($existing['payload_hash'], $hash)) {
				return new DataResponse(['code' => 'request_id_conflict'], Http::STATUS_CONFLICT);
			}
			return $this->accepted($owner, $existing['id']);
		}
		if (!$this->settings->isServerMode()) {
			return new DataResponse(['code' => 'client_mode'], Http::STATUS_CONFLICT);
		}

		$validated = [];
		$sessionOrdinals = [];
		foreach ($entries as $ordinal => $entry) {
			if (!is_array($entry)) {
				return new DataResponse(['code' => 'invalid_operation_entry', 'ordinal' => $ordinal], Http::STATUS_BAD_REQUEST);
			}
			try {
				$validated[] = $this->executor->validate($owner, $operation, $entry);
			} catch (FileOperationRequiresClientSession) {
				$sessionOrdinals[] = $ordinal;
			} catch (InvalidArgumentException $error) {
				return new DataResponse(['code' => 'invalid_operation_entry', 'ordinal' => $ordinal], Http::STATUS_BAD_REQUEST);
			}
		}

		if ($sessionOrdinals !== []) {
			return new DataResponse([
				'code' => 'requires_client_session',
				'ordinal' => $sessionOrdinals[0],
				'ordinals' => $sessionOrdinals,
			], Http::STATUS_CONFLICT);
		}

		try {
			$id = $this->queue->enqueue($owner, $requestId, $operation, $hash, $validated, compactReceipt: FileOperationClientProtocol::requestsCompactReceipt($this->request), fullHistory: FileOperationClientProtocol::requestsFullHistory($this->request));
		} catch (DomainException $error) {
			return new DataResponse(['code' => 'request_id_conflict'], Http::STATUS_CONFLICT);
		}

		$response = $this->accepted($owner, $id);
		try {
			if (($response->getData()['status'] ?? null) !== 'completed') {
				$this->jobs->add(FileOperationWakeJob::class, ['id' => $id]);
			}
		} catch (Throwable $error) {
			// The periodic job can pick up an accepted batch if the wake-up fails.
			$this->logger->error('Could not notify the file-operation worker', ['batchId' => $id, 'exception' => $error]);
		}
		return $response;
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'DELETE', url: '/api/v1/operation-batches/{id}')]
	public function forget(string $id): DataResponse {
		return $this->forgetOwned($id);
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'DELETE', url: '/api/v1/operation-batches')]
	public function clear(): DataResponse {
		return $this->forgetOwned(null);
	}

	private function forgetOwned(?string $id): DataResponse {
		$owner = $this->session->getUser()?->getUID();
		if ($owner === null || !$this->lockdown->canAccessFilesystem()) {
			return new DataResponse(['code' => 'operation_forbidden'], Http::STATUS_FORBIDDEN);
		}
		$count = $this->queue->forget($owner, $id);
		return $count === 0 && $id !== null
			? new DataResponse(['code' => 'operation_batch_not_found'], Http::STATUS_NOT_FOUND)
			: new DataResponse(['removed' => $count]);
	}

	/** Execute one foreground file command in its authenticated session and issue a private inverse receipt. */
	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'POST', url: '/api/v1/operation-batches/session/execute')]
	public function executeInSession(?string $operation = null, ?array $entry = null, ?string $receipt = null): DataResponse {
		$owner = $this->session->getUser()?->getUID();
		if ($owner === null || !$this->lockdown->canAccessFilesystem()) {
			return new DataResponse(['code' => 'operation_forbidden'], Http::STATUS_FORBIDDEN);
		}
		$crypto = Server::get(ICrypto::class);
		$clock = Server::get(ITimeFactory::class);
		if ($receipt !== null) {
			if ($operation !== null || $entry !== null || strlen($receipt) > 65536) {
				return new DataResponse(['code' => 'undo_unavailable'], Http::STATUS_CONFLICT);
			}
			try {
				$data = json_decode($crypto->decrypt($receipt), true, flags: JSON_THROW_ON_ERROR);
			} catch (Throwable) {
				return new DataResponse(['code' => 'undo_unavailable'], Http::STATUS_CONFLICT);
			}
			if (($data['purpose'] ?? null) !== 'files/session-inverse/v1' || $data['owner'] !== $owner || $data['expires'] <= $clock->getTime()) {
				return new DataResponse(['code' => 'undo_unavailable'], Http::STATUS_CONFLICT);
			}
			['operation' => $operation, 'entry' => $entry] = $data['command'];
		} elseif (!in_array($operation, ['move', 'copy', 'delete'], true) || $entry === null) {
			return new DataResponse(['code' => 'invalid_operation_entry'], Http::STATUS_BAD_REQUEST);
		}
		try {
			$validated = $this->executor->validate($owner, $operation, $entry, inSession: true);
		} catch (InvalidArgumentException) {
			return new DataResponse(['code' => 'invalid_operation_entry'], Http::STATUS_BAD_REQUEST);
		}
		if ($receipt !== null && ($data['command']['externalMounts'] ?? null) !== ($validated['externalMounts'] ?? null)) {
			return new DataResponse(['code' => 'external_storage_changed'], Http::STATUS_CONFLICT);
		}
		if (isset($validated['admissionError'])) {
			return new DataResponse(['code' => $validated['admissionError']], Http::STATUS_CONFLICT);
		}
		$result = $this->executor->execute($owner, $operation, $validated, inSession: true);
		if ($result['status'] !== 'succeeded') {
			return new DataResponse(['code' => $result['error'], 'status' => $result['status']], Http::STATUS_CONFLICT);
		}
		$data = ['status' => 'succeeded'];
		if (isset($result['reverse'])) {
			$data['receipt'] = $crypto->encrypt(json_encode([
				'purpose' => 'files/session-inverse/v1', 'owner' => $owner,
				'expires' => $clock->getTime() + 86400, 'command' => $result['reverse'],
			], JSON_THROW_ON_ERROR));
		}
		return new DataResponse($data);
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'POST', url: '/api/v1/operation-batches/{id}/{operationAction}', requirements: ['operationAction' => 'undo|redo|retry'])]
	#[UserRateLimit(limit: 60, period: 60)]
	public function manage(string $id, string $operationAction, string $requestId, ?int $ordinal = null): DataResponse {
		$owner = $this->session->getUser()?->getUID();
		if ($owner === null || !$this->lockdown->canAccessFilesystem()) {
			return new DataResponse(['code' => 'operation_forbidden'], Http::STATUS_FORBIDDEN);
		}
		if (!in_array($operationAction, ['undo', 'redo', 'retry'], true) || ($ordinal !== null && $ordinal < 0)
			|| preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $requestId) !== 1) {
			return new DataResponse(['code' => 'invalid_operation_entry'], Http::STATUS_BAD_REQUEST);
		}
		$key = 'act:' . $operationAction . ':' . strtolower($requestId);
		$hash = hash('sha256', json_encode([$id, $operationAction, $ordinal], JSON_THROW_ON_ERROR));
		$prior = $this->queue->findRequest($owner, $key);
		if ($prior !== null) {
			return hash_equals($prior['payload_hash'], $hash)
				? $this->acceptedAction($owner, $prior['id'])
				: new DataResponse(['code' => 'request_id_conflict'], Http::STATUS_CONFLICT);
		}
		if (!$this->settings->isServerMode()) {
			return new DataResponse(['code' => 'client_mode'], Http::STATUS_CONFLICT);
		}
		$batch = $this->queue->managementEntries($owner, $id, $operationAction, $ordinal);
		if ($batch === null) {
			return new DataResponse(['code' => 'operation_batch_not_found'], Http::STATUS_NOT_FOUND);
		}
		if ($operationAction === 'redo' && $batch['action'] !== 'undo') {
			return new DataResponse(['code' => 'redo_unavailable'], Http::STATUS_CONFLICT);
		}

		$entries = [];
		$operation = null;
		foreach ($batch['items'] as $original) {
			if ($operationAction === 'retry') {
				$command = ['operation' => $batch['operation'], 'entry' => $original];
			} else {
				$command = $original['reverse'] ?? null;
			}
			$entry = $command['entry'] ?? [];
			if (!isset($entry['fileId']) || empty($entry['source'])
				|| (str_starts_with($entry['source'], 'trashbin/') && !isset($entry['trashRecordId']))) {
				$entries[] = ['source' => $original['source'], 'admissionError' => $operationAction . '_unavailable'];
				continue;
			}
			$operation ??= $command['operation'];
			if ($operation !== $command['operation']) {
				return new DataResponse(['code' => $operationAction . '_unavailable'], Http::STATUS_CONFLICT);
			}
			try {
				$validated = $this->executor->validate($owner, $operation, $entry);
				$expectedMounts = $operationAction === 'retry' ? ($original['externalMounts'] ?? null) : ($command['externalMounts'] ?? null);
				if ($expectedMounts !== ($validated['externalMounts'] ?? null)) {
					$validated['admissionError'] = 'external_storage_changed';
				}
				$entries[] = $validated;
			} catch (FileOperationRequiresClientSession) {
				$entries[] = ['source' => $entry['source'], 'admissionError' => 'requires_client_session'];
			} catch (InvalidArgumentException) {
				$entries[] = ['source' => $entry['source'], 'admissionError' => 'invalid_operation_entry'];
			}
		}
		if ($operation === null) {
			return new DataResponse(['code' => $operationAction . '_unavailable'], Http::STATUS_CONFLICT);
		}
		try {
			$newId = $this->queue->enqueue($owner, $key, $operation, $hash, $entries);
		} catch (DomainException) {
			return new DataResponse(['code' => 'request_id_conflict'], Http::STATUS_CONFLICT);
		}
		try {
			$this->jobs->add(FileOperationWakeJob::class, ['id' => $newId]);
		} catch (Throwable $error) {
			$this->logger->error('Could not notify the file-operation worker', ['batchId' => $newId, 'exception' => $error]);
		}
		return $this->acceptedAction($owner, $newId);
	}

	private function acceptedAction(string $owner, string $id): DataResponse {
		$batch = $this->queue->get($owner, $id, compact: true);
		return $batch === null
			? new DataResponse(['code' => 'accepted_batch_unavailable', 'id' => $id], Http::STATUS_SERVICE_UNAVAILABLE)
			: new DataResponse($batch, Http::STATUS_ACCEPTED);
	}

	private function accepted(string $owner, string $id): DataResponse {
		$batch = $this->queue->get($owner, $id);
		if ($batch === null) {
			return new DataResponse(['code' => 'accepted_batch_unavailable', 'id' => $id], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		return new DataResponse($batch, Http::STATUS_ACCEPTED);
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'GET', url: '/api/v1/operation-batches')]
	public function list(): DataResponse {
		$owner = $this->session->getUser()?->getUID();
		if ($owner === null) {
			return new DataResponse(['code' => 'authentication_required'], Http::STATUS_UNAUTHORIZED);
		}
		if (!$this->lockdown->canAccessFilesystem()) {
			return new DataResponse(['code' => 'operation_forbidden'], Http::STATUS_FORBIDDEN);
		}
		return new DataResponse(['batches' => $this->queue->listRecent($owner)]);
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'GET', url: '/api/v1/operation-batches/active')]
	public function active(): DataResponse {
		$owner = $this->session->getUser()?->getUID();
		if ($owner === null || !$this->lockdown->canAccessFilesystem()) {
			return new DataResponse(['code' => 'operation_forbidden'], Http::STATUS_FORBIDDEN);
		}
		return new DataResponse(['batches' => $this->queue->listActive($owner)]);
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'POST', url: '/api/v1/operation-batches/busy')]
	#[UserRateLimit(limit: 180, period: 60)]
	public function busy(array $entries): DataResponse {
		$owner = $this->session->getUser()?->getUID();
		if ($owner === null || !$this->lockdown->canAccessFilesystem()) {
			return new DataResponse(['code' => 'operation_forbidden'], Http::STATUS_FORBIDDEN);
		}
		if (!array_is_list($entries) || count($entries) > 100) {
			return new DataResponse(['code' => 'invalid_operation_batch'], Http::STATUS_BAD_REQUEST);
		}
		if ($entries === []) {
			return new DataResponse(['busy' => []]);
		}
		$busy = $this->queue->busy(static function () use ($owner, $entries): array {
			$root = Server::get(IRootFolder::class)->getUserFolder($owner);
			$webroot = Server::get(IURLGenerator::class)->getWebroot();
			$prefix = $webroot . '/remote.php/dav/files/' . rawurlencode($owner) . '/';
			$identity = Server::get(FileOperationIdentity::class);
			return $identity->fromSources($root, $prefix, $entries)
				+ $identity->fromTrashSources($owner, $webroot, $entries);
		});
		return new DataResponse(['busy' => $busy]);
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'GET', url: '/api/v1/operation-batches/request/{requestId}')]
	public function showDavRequest(string $requestId): DataResponse {
		return $this->lookupRequest($requestId, 'dav:');
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'GET', url: '/api/v1/operation-batches/client-request/{requestId}')]
	public function showClientRequest(string $requestId, bool $compact = false): DataResponse {
		$response = $this->lookupRequest($requestId, '', $compact);
		if ($response->getStatus() !== Http::STATUS_FORBIDDEN && FileOperationClientProtocol::isNativeOcsClient($this->request)) {
			$response->addHeader(FileOperationClientProtocol::RECEIPT_HEADER, FileOperationClientProtocol::COMPACT_RECEIPT);
			$response->addHeader('Cache-Control', 'private, no-store');
		}
		return $response;
	}

	private function lookupRequest(string $requestId, string $namespace, bool $compact = false): DataResponse {
		$owner = $this->session->getUser()?->getUID();
		if ($owner === null || !$this->lockdown->canAccessFilesystem()) {
			return new DataResponse(['code' => 'operation_forbidden'], Http::STATUS_FORBIDDEN);
		}
		$request = preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $requestId) === 1
			? $this->queue->findRequest($owner, $namespace . strtolower($requestId))
			: null;
		return $request === null
			? new DataResponse(['code' => 'operation_batch_not_found'], Http::STATUS_NOT_FOUND)
			: $this->show($request['id'], $compact);
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'GET', url: '/api/v1/operation-batches/{id}/entries')]
	public function entries(string $id, int $after = -1, int $limit = 100): DataResponse {
		$owner = $this->session->getUser()?->getUID();
		if ($owner === null || !$this->lockdown->canAccessFilesystem()) {
			return new DataResponse(['code' => 'operation_forbidden'], Http::STATUS_FORBIDDEN);
		}
		if ($after < -1 || $limit < 1 || $limit > 250) {
			return new DataResponse(['code' => 'invalid_page'], Http::STATUS_BAD_REQUEST);
		}
		$page = $this->queue->entryPage($owner, $id, $after, $limit);
		return $page === null
			? new DataResponse(['code' => 'operation_batch_not_found'], Http::STATUS_NOT_FOUND)
			: new DataResponse($page);
	}

	#[NoAdminRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	#[Route(type: Route::TYPE_API, verb: 'GET', url: '/api/v1/operation-batches/{id}')]
	public function show(string $id, bool $compact = false): DataResponse {
		$owner = $this->session->getUser()?->getUID();
		if ($owner === null) {
			return new DataResponse(['code' => 'authentication_required'], Http::STATUS_UNAUTHORIZED);
		}
		if (!$this->lockdown->canAccessFilesystem()) {
			return new DataResponse(['code' => 'operation_forbidden'], Http::STATUS_FORBIDDEN);
		}
		$batch = preg_match('/\A[a-f0-9]{32}\z/', $id) === 1 ? $this->queue->get($owner, $id, compact: $compact) : null;
		return $batch === null
			? new DataResponse(['code' => 'operation_batch_not_found'], Http::STATUS_NOT_FOUND)
			: new DataResponse($batch);
	}
}
