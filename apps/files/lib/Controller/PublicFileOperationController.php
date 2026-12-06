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
use OCA\Files\Service\FileOperationExecutionSettings;
use OCA\Files\Service\FileOperationIdentity;
use OCA\DAV\Files\Sharing\PublicFileOperationShareView;
use OCA\Files\Service\FileOperationQueue;
use OCA\Files\Service\FileOperationRequiresClientSession;
use OCA\Files\Service\PublicFileOperationExecutor;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\Route;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\PublicShareController;
use OCP\Constants;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\ISession;
use OCP\Server;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;
use Override;
use Psr\Log\LoggerInterface;
use Throwable;

class PublicFileOperationController extends PublicShareController {
	private const SESSION_SCOPE = 'files_public_operation_scope';
	private IShare $share;

	public function __construct(
		string $appName,
		IRequest $request,
		ISession $session,
		private IManager $shares,
		private FileOperationExecutionSettings $settings,
		private FileOperationQueue $queue,
		private IJobList $jobs,
		private PublicFileOperationExecutor $executor,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request, $session);
	}

	#[Override]
	public function isValidToken(): bool {
		try {
			$this->share = $this->shares->getShareByToken($this->getToken());
			return $this->share->getShareType() === IShare::TYPE_LINK
				&& ($this->share->getPermissions() & Constants::PERMISSION_READ) !== 0
				&& (!$this->share->isPasswordProtected()
					|| ($this->share->getPasswordExpirationTime()?->getTimestamp() ?? PHP_INT_MAX) > time());
		} catch (ShareNotFound) {
			return false;
		}
	}

	#[Override]
	protected function isPasswordProtected(): bool {
		return $this->share->isPasswordProtected();
	}

	#[Override]
	protected function getPasswordHash(): ?string {
		return $this->share->getPassword();
	}

	#[PublicPage]
	#[UseSession]
	#[AnonRateLimit(limit: 30, period: 60)]
	#[UserRateLimit(limit: 30, period: 60)]
	#[Route(type: Route::TYPE_FRONTPAGE, verb: 'POST', url: '/public-operation-batches/{token}')]
	public function submit(string $token, string $requestId, string $operation, array $entries): DataResponse {
		if (preg_match('/\A[a-zA-Z0-9_.:-]{1,64}\z/', $requestId) !== 1
			|| !in_array($operation, ['move', 'copy', 'delete'], true)
			|| !array_is_list($entries) || $entries === [] || count($entries) > 500) {
			return new DataResponse(['code' => 'invalid_operation_batch'], Http::STATUS_BAD_REQUEST);
		}
		$payload = json_encode([$operation, $entries]);
		if ($payload === false || strlen($payload) > 1024 * 1024) {
			return new DataResponse(['code' => 'invalid_operation_batch'], Http::STATUS_BAD_REQUEST);
		}
		$hash = hash('sha256', $payload);
		$owner = $this->getGuestScope(true);
		$existing = $this->queue->findRequest($owner, $requestId, true);
		if ($existing !== null) {
			return hash_equals($existing['payload_hash'], $hash)
				? $this->accepted($owner, $existing['id'])
				: new DataResponse(['code' => 'request_id_conflict'], Http::STATUS_CONFLICT);
		}
		if (!$this->settings->isServerMode()) {
			return new DataResponse(['code' => 'client_mode'], Http::STATUS_CONFLICT);
		}

		$validated = [];
		try {
			$context = $this->executor->bind($this->share);
			foreach ($entries as $entry) {
				if (!is_array($entry)) {
					throw new InvalidArgumentException();
				}
				$validated[] = $this->executor->validate($this->share, $operation, $entry, $context);
			}
		} catch (FileOperationRequiresClientSession) {
			return new DataResponse(['code' => 'requires_client_session'], Http::STATUS_CONFLICT);
		} catch (InvalidArgumentException) {
			return new DataResponse(['code' => 'invalid_operation_entry'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$id = $this->queue->enqueue($owner, $requestId, $operation, $hash, $validated, $context);
		} catch (DomainException) {
			return new DataResponse(['code' => 'request_id_conflict'], Http::STATUS_CONFLICT);
		}
		$response = $this->accepted($owner, $id);
		try {
			if (($response->getData()['status'] ?? null) !== 'completed') {
				$this->jobs->add(FileOperationWakeJob::class, ['id' => $id]);
			}
		} catch (Throwable $error) {
			$this->logger->error('Could not notify the public file-operation worker', ['batchId' => $id, 'exception' => $error]);
		}
		return $response;
	}

	#[PublicPage]
	#[Route(type: Route::TYPE_FRONTPAGE, verb: 'GET', url: '/public-operation-batches/{token}/{id}')]
	public function show(string $token, string $id): DataResponse {
		$owner = $this->getGuestScope();
		$batch = $owner !== null && preg_match('/\A[a-f0-9]{32}\z/', $id) === 1
			? $this->queue->get($owner, $id, true)
			: null;
		return $batch === null
			? new DataResponse(['code' => 'operation_batch_not_found'], Http::STATUS_NOT_FOUND)
			: new DataResponse($this->statusOnly($batch));
	}

	#[PublicPage]
	#[UseSession]
	#[AnonRateLimit(limit: 180, period: 60)]
	#[UserRateLimit(limit: 180, period: 60)]
	#[Route(type: Route::TYPE_FRONTPAGE, verb: 'POST', url: '/public-operation-busy/{token}')]
	public function busy(string $token, array $entries): DataResponse {
		if (!array_is_list($entries) || count($entries) > 100) {
			return new DataResponse(['code' => 'invalid_operation_batch'], Http::STATUS_BAD_REQUEST);
		}
		if ($entries === []) {
			return new DataResponse(['busy' => []]);
		}
		try {
			$busy = $this->queue->busy(function () use ($token, $entries): array {
				$root = Server::get(PublicFileOperationShareView::class)->getRoot($this->share);
				$prefix = Server::get(IURLGenerator::class)->getWebroot() . '/public.php/dav/files/' . rawurlencode($token);
				$identity = Server::get(FileOperationIdentity::class);
				$identities = $root instanceof Folder ? $identity->fromSources($root, $prefix . '/', $entries) : [];
				if ($root->isReadable() && ($rootIdentity = $identity->forNode($root)) !== null) {
					foreach ($entries as $entry) {
						if (is_string($entry) && strlen($entry) <= 8192
							&& rtrim((string)parse_url($entry, PHP_URL_PATH), '/') === $prefix) {
							$identities[$entry] = $rootIdentity;
						}
					}
				}
				return $identities;
			});
			return new DataResponse(['busy' => $busy]);
		} catch (NotFoundException|NotPermittedException|StorageNotAvailableException) {
			return new DataResponse(['busy' => []]);
		}
	}

	private function accepted(string $owner, string $id): DataResponse {
		$batch = $this->queue->get($owner, $id, true);
		return $batch === null
			? new DataResponse(['code' => 'accepted_batch_unavailable'], Http::STATUS_SERVICE_UNAVAILABLE)
			: new DataResponse($this->statusOnly($batch), Http::STATUS_ACCEPTED);
	}

	/** Do not return persisted names, paths or filesystem IDs on a public endpoint. */
	private function statusOnly(array $batch): array {
		$fields = array_fill_keys(['ordinal', 'status', 'error', 'startedAt', 'completedAt'], true);
		$batch['entries'] = array_map(static fn (array $entry) => array_intersect_key($entry, $fields), $batch['entries']);
		return $batch;
	}

	/** @return ($create is true ? string : ?string) */
	private function getGuestScope(bool $create = false): ?string {
		$secret = $this->session->get(self::SESSION_SCOPE);
		if (!is_string($secret)) {
			if (!$create) {
				return null;
			}
			$secret = bin2hex(random_bytes(32));
			$this->session->set(self::SESSION_SCOPE, $secret);
		}

		$link = json_encode([
			$this->share->getFullId(),
			$this->share->getToken(),
			$this->share->getPassword(),
		], JSON_THROW_ON_ERROR);
		return hash_hmac('sha256', $link, $secret);
	}
}
