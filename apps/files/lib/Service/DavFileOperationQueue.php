<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use DomainException;
use InvalidArgumentException;
use OCA\Files\BackgroundJob\FileOperationWakeJob;
use OCP\BackgroundJob\IJobList;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Lockdown\ILockdownManager;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Server;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Throwable;

class DavFileOperationQueue {
	public const VERSION_HEADER = 'X-NC-Operation-Queue';
	public const REPLAY_HEADER = 'X-NC-Operation-Replay';
	public const REPLAY_METHOD = 'NC-FILE-OP-REPLAY';
	public const MODE_HEADER = 'X-NC-Operation-Mode';
	public const REQUEST_HEADER = 'X-NC-Operation-Request-Id';
	public const FILE_ID_HEADER = 'X-NC-Operation-File-Id';

	public function __construct(
		private IUserSession $session,
		private ILockdownManager $lockdown,
		private FileOperationExecutionSettings $settings,
		private FileOperationExecutor $executor,
		private FileOperationQueue $queue,
		private IJobList $jobs,
		private IURLGenerator $urlGenerator,
		private LoggerInterface $logger,
	) {
	}

	public function register(Server $server): void {
		$server->on('afterMethod:OPTIONS', $this->describe(...));
		// This separate HTTP method cannot turn into a legacy mutation if queue support disappears.
		$server->on('method:' . self::REPLAY_METHOD, function (RequestInterface $request, ResponseInterface $response) use ($server): bool {
			$verb = $request->getHeader(self::REPLAY_HEADER);
			if (!in_array($verb, ['MOVE', 'DELETE'], true) || $request->getHeader(self::FILE_ID_HEADER) === null
				|| ($verb === 'MOVE' && $request->getHeader('Overwrite') !== 'F')) {
				return $this->error($response, 400, 'invalid_operation_replay');
			}
			if ($this->submit($server, $request, $response, $verb)) {
				return $this->error($response, 409, 'operation_replay_unavailable');
			}
			return false;
		}, 10);
		foreach (['MOVE', 'COPY', 'DELETE'] as $method) {
			$server->on('method:' . $method, function (RequestInterface $request, ResponseInterface $response) use ($server): bool {
				return $this->submit($server, $request, $response);
			}, 10);
		}
	}

	private function describe(RequestInterface $request, ResponseInterface $response): void {
		$owner = $this->owner();
		if ($owner !== null && $request->getHeader(self::VERSION_HEADER) === '1' && $this->isOwnerPath($request->getPath(), $owner)) {
			$response->setHeader(self::VERSION_HEADER, '1');
			$response->setHeader(self::REPLAY_HEADER, self::REPLAY_METHOD);
			$response->setHeader(self::MODE_HEADER, $this->settings->getMode());
			$response->setHeader('Cache-Control', 'private, no-store');
		}
	}

	private function submit(Server $server, RequestInterface $request, ResponseInterface $response, ?string $replayVerb = null): bool {
		$owner = $this->owner();
		$source = $request->getPath();
		if ($owner === null || !$this->isOwnerPath($source, $owner) || $source === 'files/' . $owner
			|| $request->getHeader(self::VERSION_HEADER) !== '1'
			|| preg_match('/(?:^|,)\s*respond-async\s*(?:,|$)/i', $request->getHeader('Prefer') ?? '') !== 1) {
			return true;
		}

		$requestId = $request->getHeader(self::REQUEST_HEADER) ?? '';
		if (preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $requestId) !== 1) {
			return $this->error($response, 400, 'invalid_operation_request_id');
		}
		$requestId = 'dav:' . strtolower($requestId);
		$method = $replayVerb ?? $request->getMethod();
		$destination = $request->getHeader('Destination');
		$overwrite = $request->getHeader('Overwrite');
		$conditions = ['If', 'If-Match', 'If-None-Match', 'If-Modified-Since', 'If-Unmodified-Since', 'Lock-Token', 'X-NC-Skip-Trashbin'];
		$depth = $request->getHeader('Depth');
		$fileId = $request->getHeader(self::FILE_ID_HEADER);
		$hash = hash('sha256', serialize([
			$method, $source, $destination, $overwrite, $depth, $fileId,
			array_map($request->getHeader(...), $conditions),
		]));

		$requireTrash = $request->getHeader('X-NC-Require-Trash') === 'true';
		if ($requireTrash) {
			if ($method !== 'DELETE') {
				return $this->error($response, 400, 'invalid_operation_entry');
			}
			$hash = hash('sha256', $hash . ':require-trash');
		}
		$prior = $this->queue->findRequest($owner, $requestId);
		if ($prior !== null) {
			return hash_equals($prior['payload_hash'], $hash)
				? $this->accepted($response, $prior['id'])
				: $this->error($response, 409, 'request_id_conflict');
		}

		if (!$this->settings->isServerMode()) {
			// An explicitly asynchronous request may be a replay racing its first admission.
			return $this->error($response, 409, 'operation_mode_changed');
		}
		if (($depth !== null && strtolower($depth) !== 'infinity')
			|| array_any($conditions, static fn (string $name): bool => $request->getHeader($name) !== null)) {
			return $requireTrash ? $this->error($response, 409, 'requires_client_session') : true;
		}

		$entry = ['source' => $this->encodePath($source)];
		if ($requireTrash) {
			$entry['requireTrash'] = true;
		}
		if ($fileId !== null) {
			if (!ctype_digit($fileId) || (int)$fileId < 1 || (string)(int)$fileId !== ltrim($fileId, '0')) {
				return $this->error($response, 400, 'invalid_operation_file_id');
			}
			$entry['fileId'] = (int)$fileId;
		}
		if ($method !== 'DELETE') {
			if ($destination === null || ($overwrite !== null && !in_array($overwrite, ['T', 'F'], true))
				|| !$this->isLocalDestination($request, $destination)) {
				return true;
			}
			$destinationPath = $server->calculateUri($destination);
			if (!$this->isOwnerPath($destinationPath, $owner) || $destinationPath === 'files/' . $owner) {
				return true;
			}
			$entry['destination'] = $this->encodePath($destinationPath);
			$entry['overwrite'] = $overwrite !== 'F';
		}

		$operation = strtolower($method);
		try {
			$entry = $this->executor->validate($owner, $operation, $entry);
		} catch (FileOperationRequiresClientSession) {
			return $requireTrash ? $this->error($response, 409, 'requires_client_session') : true;
		} catch (InvalidArgumentException) {
			return $this->error($response, 400, 'invalid_operation_entry');
		}
		if (!isset($entry['fileId']) && !isset($entry['admissionError'])) {
			return $this->error($response, 404, 'source_identity_unavailable');
		}
		try {
			$id = $this->queue->enqueue($owner, $requestId, $operation, $hash, [$entry], fullHistory: $request->getHeader(FileOperationClientProtocol::HISTORY_HEADER) === 'full');
		} catch (DomainException) {
			return $this->error($response, 409, 'request_id_conflict');
		}

		try {
			if (($this->queue->get($owner, $id)['status'] ?? null) !== 'completed') {
				$this->jobs->add(FileOperationWakeJob::class, ['id' => $id]);
			}
		} catch (Throwable $error) {
			$this->logger->error('Could not notify the file-operation worker', ['batchId' => $id, 'exception' => $error]);
		}
		return $this->accepted($response, $id);
	}

	private function owner(): ?string {
		$owner = $this->session->getUser();
		return $owner !== null && $owner->isEnabled() && $this->lockdown->canAccessFilesystem() ? $owner->getUID() : null;
	}

	private function isOwnerPath(string $path, string $owner): bool {
		$root = 'files/' . $owner;
		return $path === $root || str_starts_with($path, $root . '/');
	}

	private function encodePath(string $path): string {
		return implode('/', array_map(rawurlencode(...), explode('/', $path)));
	}

	private function isLocalDestination(RequestInterface $request, string $destination): bool {
		$parts = parse_url($destination);
		if ($parts === false || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
			return false;
		}
		if (str_starts_with($destination, '/') && !str_starts_with($destination, '//')) {
			return true;
		}
		$host = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
		$origin = parse_url($this->urlGenerator->getAbsoluteURL('/'));
		$server = ($origin['host'] ?? '') . (isset($origin['port']) ? ':' . $origin['port'] : '');
		return in_array($parts['scheme'] ?? '', ['http', 'https'], true) && $host !== ''
			&& (strcasecmp($host, $request->getHeader('Host') ?? '') === 0 || strcasecmp($host, $server) === 0);
	}

	private function accepted(ResponseInterface $response, string $id): bool {
		$response->setStatus(202);
		$response->setHeader('Preference-Applied', 'respond-async');
		$response->setHeader('Cache-Control', 'private, no-store');
		$response->setHeader('Location', $this->urlGenerator->getWebroot() . '/ocs/v2.php/apps/files/api/v1/operation-batches/' . $id);
		$response->setHeader('Content-Length', '0');
		$response->setBody(static function (): void {
			// PHP defaults a Location header to 302 when Sabre emits it.
			http_response_code(202);
		});
		return false;
	}

	private function error(ResponseInterface $response, int $status, string $code): bool {
		$response->setStatus($status);
		$response->setHeader('Content-Type', 'application/json');
		$response->setHeader('Cache-Control', 'private, no-store');
		$response->setBody(json_encode(['code' => $code], JSON_THROW_ON_ERROR));
		return false;
	}
}
