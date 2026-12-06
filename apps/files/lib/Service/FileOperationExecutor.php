<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use InvalidArgumentException;
use OC\AppFramework\Http\Request;
use OC\Files\Filesystem;
use OC\Files\View;
use OCA\DAV\Connector\Sabre\Node;
use OCA\DAV\Connector\Sabre\Server as SabreServer;
use OCA\DAV\Server as DavServer;
use OCA\Files_External\Config\ExternalMountPoint;
use OCA\Files_External\Lib\Auth\SMB\KerberosApacheAuth;
use OCA\Files_Trashbin\Sabre\ITrash;
use OCA\Files_Trashbin\Trash\ITrashItem;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCA\Files_Trashbin\Trash\LegacyTrashBackend;
use OCA\Files_Trashbin\Trash\TrashItem;
use OCA\Files_Trashbin\Storage as TrashStorage;
use OCA\Files_Trashbin\Trashbin;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\Config\IUserConfig;
use OCP\Encryption\IManager as EncryptionManager;
use OCP\Files\DavUtil;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ILockingStorage;
use OCP\Files\Storage\IStorage;
use OCP\Files\StorageNotAvailableException;
use OCP\IConfig;
use OCP\IRequestId;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use OCP\Lockdown\ILockdownManager;
use OCP\Server;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Auth\Backend\BackendInterface;
use Sabre\DAV\Exception as DavException;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\PreconditionFailed;
use Sabre\DAV\IFile;
use Sabre\HTTP\Request as DavRequest;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Sabre\HTTP\Sapi;
use Throwable;

class FileOperationExecutor {
	private const DAV_BASE = '/remote.php/dav/';

	public function __construct(
		private readonly IUserManager $users,
		private readonly IUserSession $session,
		private readonly IRootFolder $rootFolder,
		private readonly ISetupManager $setupManager,
		private readonly IAppManager $apps,
		private readonly IAppConfig $appConfig,
		private readonly EncryptionManager $encryption,
		private readonly ILockdownManager $lockdown,
		private readonly IUserConfig $userConfig,
		private readonly IRequestId $requestId,
		private readonly IConfig $config,
		private readonly LoggerInterface $logger,
		private readonly FileOperationIdentity $identity,
	) {
	}

	/**
	 * Validate a submission from the authenticated Files session and capture the source
	 * identity at submission time if it was missing from the client metadata.
	 */
	public function validate(string $uid, string $operation, array $entry, bool $inSession = false): array {
		$owner = $this->session->getUser();
		if ($owner === null || $owner->getUID() !== $uid || !$owner->isEnabled() || !$this->lockdown->canAccessFilesystem()) {
			throw new InvalidArgumentException('The file operation owner is unavailable');
		}

		$entry = $this->normalizeEntry($uid, $operation, $entry);
		$externalMounts = $this->externalMountFingerprint($entry, $inSession);
		if ($externalMounts !== null) {
			$entry['externalMounts'] = $externalMounts;
		}
		if (str_starts_with($entry['source'], 'files/')) {
			$root = $this->rootFolder->getUserFolder($uid);
			$sourcePath = $this->relativeFilePath($entry['source']);
			try {
				$node = $root->get($sourcePath);
				$source = $node->isReadable() ? $this->identity->forNode($node) : null;
				if ($source === null || (isset($entry['fileId']) && $entry['fileId'] !== $source['fileId'])) {
					$entry['admissionError'] = 'source_changed';
					return $entry;
				}
				$entry['fileId'] = $source['fileId'];
				if (isset($entry['destination'])) {
					$targetPath = $this->relativeFilePath($entry['destination']);
					$parentPath = dirname($targetPath);
					$parent = $parentPath === '.' ? $root : $root->get($parentPath);
					$rename = $operation === 'move' && dirname($sourcePath) === $parentPath;
					if (!$parent instanceof Folder
						|| ($rename ? !DavUtil::canRename($node, $parent) : !$parent->isCreatable())
						|| ($operation === 'move' && !$rename && !$node->isDeletable())) {
						$entry['admissionError'] = 'operation_forbidden';
						return $entry;
					}
					$target = $this->identity->forDestination($root, $targetPath);
					$entry['reservations'] = $target === null ? [$source] : [$source, $target];
				} elseif ($operation === 'delete' && !$node->isDeletable()) {
					$entry['admissionError'] = 'operation_forbidden';
					return $entry;
				} else {
					$entry['reservations'] = [$source];
				}
			} catch (NotFoundException|NotPermittedException|StorageNotAvailableException) {
				$entry['admissionError'] = 'operation_path_unavailable';
				return $entry;
			}
		} else {
			$entry['fileId'] ??= $this->findSourceId($owner, $entry['source']);
			if (isset($entry['fileId'])) {
				$entry['reservations'] = [FileOperationIdentity::forTrash(rawurldecode($entry['source']))];
				if ($operation === 'restore') {
					$target = $this->identity->forDestination($this->rootFolder->getUserFolder($uid), $this->relativeFilePath($entry['destination']));
					if ($target === null || $target['fileId'] !== null) {
						$entry['admissionError'] = 'destination_unavailable';
					} else {
						$entry['reservations'][] = $target;
					}
				}
			}
		}
		if (($entry['overwrite'] ?? false) && !isset($entry['destinationEtag'])) {
			try {
				$target = $this->rootFolder->getUserFolder($uid)->get($this->relativeFilePath($entry['destination']));
				$etag = '"' . $target->getEtag() . '"';
				if ($this->isValidEtag($etag)) {
					$entry['destinationEtag'] = $etag;
				} else {
					$entry['overwrite'] = false;
				}
			} catch (NotFoundException|NotPermittedException|StorageNotAvailableException) {
				// A replacement must never silently apply to a new destination entry.
				$entry['overwrite'] = false;
			}
		}
		return $entry;
	}

	/**
	 * Execute one durable queue entry under its owner's current filesystem permissions.
	 * An indeterminate or partially applied request must never be replayed automatically.
	 *
	 * @return array{status: 'succeeded'|'failed'|'conflict'|'uncertain', error?: string}
	 */
	public function execute(string $uid, string $operation, array $entry, bool $inSession = false): array {
		$externalMounts = $entry['externalMounts'] ?? null;
		if ((isset($entry['sourceEtag']) || ($entry['requireTrash'] ?? false)) && !$this->config->getSystemValueBool('filelocking.enabled', true)) {
			return ['status' => 'failed', 'error' => 'undo_unavailable'];
		}
		try {
			$entry = $this->normalizeEntry($uid, $operation, $entry);
		} catch (InvalidArgumentException) {
			return ['status' => 'failed', 'error' => 'invalid_operation_entry'];
		}
		if (array_key_exists('trashRecordId', $entry)) {
			if (!isset($entry['trashRecordId'], $entry['fileId'])) {
				return ['status' => 'failed', 'error' => 'trash_snapshot_identity_unavailable'];
			}
			if (!$this->config->getSystemValueBool('filelocking.enabled', true)) {
				return ['status' => 'failed', 'error' => 'requires_client_session'];
			}
		}

		$owner = $this->users->get($uid);
		if ($owner === null || $owner->getUID() !== $uid || !$owner->isEnabled()) {
			return ['status' => 'failed', 'error' => 'operation_owner_unavailable'];
		}
		// The account object and user preferences are cached inside a long-lived worker.
		$this->userConfig->clearCache($uid);
		if (!$this->userConfig->getValueBool($uid, 'core', 'enabled', true) || $owner->getBackend()?->userExists($uid) === false) {
			return ['status' => 'failed', 'error' => 'operation_owner_unavailable'];
		}
		if (!isset($entry['fileId'])) {
			return ['status' => 'failed', 'error' => 'source_identity_unavailable'];
		}

		$previousUser = $this->session->getUser();
		if ($inSession && ($previousUser?->getUID() !== $uid || !$this->lockdown->canAccessFilesystem())) {
			return ['status' => 'failed', 'error' => 'operation_forbidden'];
		}
		$previousSetup = !$inSession && $previousUser !== null && $this->setupManager->isSetupComplete($previousUser);
		$mutationMayHaveStarted = false;
		try {
			if (!$inSession) {
				$this->setupManager->tearDown();
				$this->session->setVolatileActiveUser($owner);
				$this->setupManager->setupForUser($owner);
			}
			if ($this->externalMountFingerprint($entry, $inSession) !== $externalMounts) {
				return ['status' => 'conflict', 'error' => 'external_storage_changed'];
			}
			$result = $operation === 'restore'
				? $this->executeRestore($owner, $entry, $mutationMayHaveStarted)
				: $this->executeDav($owner, $operation, $entry, $mutationMayHaveStarted);
			if (isset($result['reverse'])) {
				try {
					$result['reverse']['externalMounts'] = $this->externalMountFingerprint($result['reverse']['entry'], $inSession);
				} catch (Throwable) {
					// The write completed, but its inverse cannot be bound to the current mounts.
					unset($result['reverse']);
				}
			}
			return $result;
		} catch (FileOperationRequiresClientSession) {
			return ['status' => 'failed', 'error' => 'requires_client_session'];
		} catch (LockedException $error) {
			return $mutationMayHaveStarted
				? $this->unexpectedResult($error, true)
				: $this->failureForStatus(423);
		} catch (DavException $error) {
			if ($mutationMayHaveStarted || $error->getHTTPCode() >= 500) {
				return $this->unexpectedResult($error, $mutationMayHaveStarted);
			}
			return $this->failureForStatus($error->getHTTPCode());
		} catch (Throwable $error) {
			return $this->unexpectedResult($error, $mutationMayHaveStarted);
		} finally {
			if (!$inSession) {
				try {
					$this->setupManager->tearDown();
				} finally {
					$this->session->setVolatileActiveUser($previousUser);
					if ($previousSetup) {
						$this->setupManager->setupForUser($previousUser);
					}
				}
			}
		}
	}

	private function reversePublished(IStorage $storage, string $internal, array $original, string $operation): ?array {
		try {
			$cached = $storage->getCache()->get($internal);
			if (!$cached || $cached->getId() <= 0 || !$this->isValidEtag($etag = '"' . $cached->getEtag() . '"')) {
				return null;
			}
			$entry = ['source' => $original['destination'], 'fileId' => $cached->getId(), 'sourceEtag' => $etag];
			if ($operation === 'move') {
				$entry['destination'] = $original['source'];
			} else {
				$entry['requireTrash'] = true;
			}
			return ['operation' => $operation === 'move' ? 'move' : 'delete', 'entry' => $entry];
		} catch (Throwable) {
			return null;
		}
	}

	private function executeRestore(IUser $owner, array $entry, bool &$started): array {
		if (!$this->apps->isEnabledForUser('files_trashbin', $owner) || !$this->config->getSystemValueBool('filelocking.enabled', true)) {
			return ['status' => 'failed', 'error' => 'undo_unavailable'];
		}
		$name = rawurldecode(basename($entry['source']));
		$item = Server::get(ITrashManager::class)->getTrashRootItem($owner, $name);
		if (!$item instanceof TrashItem || !$item->getTrashBackend() instanceof LegacyTrashBackend
			|| $item->getTrashRecordId() !== $entry['trashRecordId'] || $item->getId() !== $entry['fileId']) {
			return ['status' => 'conflict', 'error' => 'source_changed'];
		}
		$root = '/' . $owner->getUID();
		$from = Filesystem::normalizePath($root . '/files_trashbin/files/' . $name);
		$to = Filesystem::normalizePath($root . '/files/' . $this->relativeFilePath($entry['destination']));
		$reverse = null;
		$ok = View::withMutationGuard(
			function (string $op, array $paths) use ($from, $to, $owner, $item, $entry, &$started): void {
				if ($op !== 'move' || !isset($paths[$from])) {
					return;
				}
				if (!isset($paths[$to]) || $paths[$to][0]->file_exists($paths[$to][1])) {
					throw new PreconditionFailed('Original destination is unavailable');
				}
				$current = Trashbin::getExtraData($owner->getUID(), (string)$item->getDeletedTime());
				if (($current[$item->getName()][$item->getDeletedTime()]['recordId'] ?? null) !== $entry['trashRecordId']) {
					throw new PreconditionFailed('Trash entry changed');
				}
				$this->checkLockedIdentity($paths[$from], $entry['fileId']);
				$started = true;
			},
			static fn () => Trashbin::restore($item->getTrashPath(), $item->getName(), $item->getDeletedTime()),
			null,
			function (string $path, IStorage $storage, string $internal) use ($to, $entry, &$reverse): void {
				if ($path === $to) {
					$reverse = $this->reversePublished($storage, $internal, $entry, 'restore');
				}
			}
		);
		if (!$ok || !$started) {
			return ['status' => $started ? 'uncertain' : 'failed', 'error' => 'restore_failed'];
		}
		return $reverse === null ? ['status' => 'succeeded'] : ['status' => 'succeeded', 'reverse' => $reverse];
	}

	private function externalMountFingerprint(array $entry, bool $inSession = false): ?string {
		if (!$inSession && $this->encryption->isEnabled() && ($this->encryption->getDefaultEncryptionModuleId() !== 'OC_DEFAULT_MODULE'
			|| !$this->appConfig->getValueBool('encryption', 'useMasterKey', true))) {
			throw new FileOperationRequiresClientSession();
		}

		$externalMounts = [];
		foreach ([$entry['source'], $entry['destination'] ?? null] as $role => $url) {
			if ($url === null || !str_starts_with($url, 'files/')) {
				continue;
			}
			[, $uid, $relativePath] = explode('/', rawurldecode($url), 3);
			$path = Filesystem::normalizePath('/' . $uid . '/files/' . $relativePath);
			$mounts = [$this->rootFolder->getMount($path), ...$this->rootFolder->getMountsIn($path)];
			foreach ($mounts as $mount) {
				if (!$inSession && $this->isSessionMount($mount)) {
					throw new FileOperationRequiresClientSession();
				}
				if ($mount instanceof ExternalMountPoint || $mount->getMountType() === 'external') {
					$config = $mount instanceof ExternalMountPoint ? $mount->getStorageConfig() : null;
					$externalMounts[$role . ':' . $mount->getMountPoint()] = [
						$mount->getMountProvider(),
						$mount->getMountId(),
						$mount->getNumericStorageId(),
						$config?->getBackend()->getIdentifier(),
						$config?->getAuthMechanism()->getIdentifier(),
						// The storage id can omit the port and scheme, e.g. for S3.
						$config?->getBackendOption('port'),
						$config?->getBackendOption('secure'),
						$config?->getBackendOption('use_ssl'),
					];
				}
			}
		}
		ksort($externalMounts, SORT_STRING);
		return $externalMounts === [] ? null : hash('sha256', json_encode($externalMounts, JSON_THROW_ON_ERROR));
	}

	private function isSessionMount(IMountPoint $mount): bool {
		return $mount->getMountType() === 'external-session'
			|| ($mount instanceof ExternalMountPoint && $mount->getStorageConfig()->getAuthMechanism() instanceof KerberosApacheAuth);
	}

	private function executeDav(IUser $owner, string $operation, array $entry, bool &$mutationMayHaveStarted): array {
		$method = strtoupper($operation);
		$url = self::DAV_BASE . $entry['source'];
		$headers = ['Host' => 'localhost'];
		$destination = null;
		if (isset($entry['destination'])) {
			$destination = self::DAV_BASE . $entry['destination'];
			$headers['Destination'] = $destination;
			$headers['Overwrite'] = $entry['overwrite'] ? 'T' : 'F';
		}
		$davRequest = new DavRequest($method, $url, $headers);
		$davRequest->setBaseUrl(self::DAV_BASE);
		$request = new Request(['server' => [
			'REQUEST_METHOD' => $method,
			'REQUEST_URI' => $url,
			'HTTP_HOST' => $headers['Host'],
		]], $this->requestId, $this->config);

		// This backend only authenticates this exact, internally constructed request.
		$auth = new class($davRequest, $owner, $this->session) implements BackendInterface {
			public function __construct(
				private readonly RequestInterface $internalRequest,
				private readonly IUser $owner,
				private readonly IUserSession $session,
			) {
			}

			#[\Override]
			public function check(RequestInterface $request, ResponseInterface $response): array {
				if ($request !== $this->internalRequest || $this->session->getUser() !== $this->owner || !$this->owner->isEnabled()) {
					return [false, 'Operation owner unavailable'];
				}
				return [true, 'principals/users/' . $this->owner->getUID()];
			}

			#[\Override]
			public function challenge(RequestInterface $request, ResponseInterface $response): void {
			}
		};

		$server = (new DavServer($request, self::DAV_BASE, $auth))->server;
		$server->httpRequest = $davRequest;
		$server->sapi = new class extends Sapi {
			#[\Override]
			public static function sendResponse(ResponseInterface $response): void {
				// The worker consumes the response, including failed DAV preconditions.
			}
		};
		$source = rawurldecode($entry['source']);
		$fileRoot = '/' . $owner->getUID() . '/files/';
		$sourcePath = str_starts_with($source, 'files/')
			? Filesystem::normalizePath($fileRoot . $this->relativeFilePath($entry['source']))
			: null;
		$destinationPath = $destination !== null
			? Filesystem::normalizePath($fileRoot . $this->relativeFilePath($entry['destination']))
			: null;
		if ($destinationPath !== null && $this->pathsOverlap($sourcePath, $destinationPath)) {
			throw new PreconditionFailed('File operation source and destination overlap');
		}
		$replacementId = null;
		$server->on('beforeMethod:*', function () use ($server, $davRequest, $source, $destination, $entry, &$replacementId): void {
			if ($source !== $davRequest->getPath()
				|| ($destination !== null && rawurldecode($entry['destination']) !== $server->calculateUri($destination))) {
				throw new PreconditionFailed('File operation path did not resolve as submitted');
			}
			$this->checkSourceId($server, $source, $entry['fileId'], $entry['trashRecordId'] ?? null);
			if ($destination !== null && isset($entry['destinationEtag'])) {
				$node = $this->checkDestinationEtag($server, rawurldecode($entry['destination']), $entry['destinationEtag']);
				$replacementId = $node->getId();
				// Sabre's tagged HTTP precondition supports IFile, but not directories.
				if ($node instanceof IFile) {
					$davRequest->setHeader('If', '<' . $destination . '> ([' . $entry['destinationEtag'] . '])');
				}
			}
		}, 200);
		if ($sourcePath === null) {
			$server->on('beforeUnbind', function () use ($server, $source, $entry, $owner, &$sourcePath, &$mutationMayHaveStarted): void {
				$server->tree->markDirty($source);
				$node = $this->checkSourceId($server, $source, $entry['fileId'], $entry['trashRecordId'] ?? null);
				if ($node instanceof ITrash) {
					$item = $node->getFileInfo();
					// The legacy listing exposes original names without the on-disk .d timestamp.
					$sourcePath = $item instanceof ITrashItem && $item->getTrashBackend() instanceof LegacyTrashBackend
						? Filesystem::normalizePath('/' . $owner->getUID() . '/files_trashbin/files/' . ltrim($item->getTrashPath(), '/'))
						: Filesystem::normalizePath($item->getPath());
				}
				// Other trash deletes may remove versions before entering the View.
				$mutationMayHaveStarted = !isset($entry['trashRecordId']);
			}, 1000);
		}

		$response = $server->httpResponse;
		$beforeTrashDelete = null;
		$afterTrashDelete = null;
		$invoke = static fn () => $server->invokeMethod($davRequest, $response);
		$reverse = null;
		$invokeWithTrashGuard = $invoke;
		if ($operation === 'delete' && $sourcePath !== null && $this->apps->isEnabledForUser('files_trashbin', $owner)) {
			$invokeWithTrashGuard = static function () use ($owner, $entry, &$reverse, $invoke) {
				return Trashbin::observeDeletion(
					static function (string $uid, string $file, string $name, int $timestamp, IStorage $storage, string $internal) use ($owner, $entry, &$reverse): void {
						if ($uid !== $owner->getUID() || ltrim($file, '/') !== explode('/', rawurldecode($entry['source']), 3)[2]) {
							return;
						}
						// Receipt capture must not turn a successful storage deletion into a failure.
						try {
							$record = Trashbin::getExtraData($uid, (string)$timestamp)[$name][$timestamp]['recordId'] ?? null;
							$cached = $storage->getCache()->get($internal);
							if ($record && $cached && $cached->getId() > 0) {
								$reverse = ['operation' => 'restore', 'entry' => [
									'source' => 'trashbin/' . rawurlencode($uid) . '/trash/' . rawurlencode(Trashbin::getTrashFilename($name, $timestamp)),
									'fileId' => $cached->getId(), 'trashRecordId' => $record, 'destination' => $entry['source'],
								]];
							}
						} catch (Throwable) {
							// Backends without an exact deletion identity cannot offer undo.
						}
					},
					$invoke,
				);
			};
		}
		if ($entry['requireTrash'] ?? false) {
			if (!$this->apps->isEnabledForUser('files_trashbin', $owner) || pathinfo($source, PATHINFO_EXTENSION) === 'part'
				|| Server::get(\OCP\IRequest::class)->getHeader('X-NC-Skip-Trashbin') === 'true') {
				return ['status' => 'failed', 'error' => 'trash_unavailable'];
			}
			$trashDelete = $invokeWithTrashGuard;
			$invokeWithTrashGuard = static fn () => TrashStorage::requireTrash($entry['fileId'], $trashDelete);
		}
		if (isset($entry['trashRecordId'])) {
			$invokeWithTrashGuard = static function () use ($owner, $source, $entry, &$beforeTrashDelete, &$afterTrashDelete, $invoke): void {
				Trashbin::withSnapshotDeletion(
					$owner->getUID(),
					substr($source, strrpos($source, '/') + 1),
					$entry['trashRecordId'],
					static function (\Closure $before, \Closure $after) use (&$beforeTrashDelete, &$afterTrashDelete): void {
						$beforeTrashDelete = $before;
						$afterTrashDelete = $after;
					},
					$invoke,
				);
			};
		}
		View::withMutationGuard(
			function (string $mutation, array $paths) use ($server, $source, $operation, $entry, &$sourcePath, $destinationPath, &$replacementId, &$mutationMayHaveStarted, &$beforeTrashDelete): void {
				if ($mutation === 'delete' && $destinationPath !== null && isset($paths[$destinationPath])) {
					if ($replacementId === null || !isset($entry['destinationEtag'])) {
						throw new PreconditionFailed('File operation destination cannot be replaced');
					}
					$this->checkLockedIdentity($paths[$destinationPath], $replacementId, $entry['destinationEtag']);
				} elseif ($mutation !== $operation || $sourcePath === null || !isset($paths[$sourcePath])) {
					return;
				} else {
					$this->checkLockedIdentity($paths[$sourcePath], $entry['fileId'], $entry['sourceEtag'] ?? null);
					if (($entry['requireTrash'] ?? false) && ($paths[$sourcePath][1] === '' || !$paths[$sourcePath][0]?->instanceOfStorage(TrashStorage::class))) {
						throw new PreconditionFailed('This storage cannot move the object to the trash');
					}
					if (isset($entry['trashRecordId'])) {
						if (!$paths[$sourcePath][0]?->instanceOfStorage(ILockingStorage::class)) {
							throw new PreconditionFailed('The queued trash object cannot be locked');
						}
						$server->tree->markDirty($source);
						$this->checkSourceId($server, $source, $entry['fileId'], $entry['trashRecordId']);
						if ($beforeTrashDelete === null) {
							throw new PreconditionFailed('The queued trash deletion did not resolve to its backend');
						}
						$mutationMayHaveStarted = true;
						$beforeTrashDelete();
					}
					if ($destinationPath !== null) {
						[$storage, $internalPath] = $paths[$destinationPath] ?? [null, ''];
						if ($storage === null || $storage->file_exists($internalPath)) {
							throw new PreconditionFailed('File operation destination is no longer empty');
						}
					}
				}
				$mutationMayHaveStarted = true;
			},
			$invokeWithTrashGuard,
			isset($entry['trashRecordId'])
				? static function (string $path, mixed $result) use (&$sourcePath, &$afterTrashDelete): void {
					if ($path !== $sourcePath) {
						return;
					}
					if ($result !== true || $afterTrashDelete === null) {
						throw new NotPermittedException('The queued trash deletion did not remove its source');
					}
					$afterTrashDelete();
				}
				: null,
			function (string $path, IStorage $storage, string $internal) use ($destinationPath, $entry, $operation, &$reverse): void {
				if ($destinationPath === $path && !($entry['overwrite'] ?? false)) {
					$reverse = $this->reversePublished($storage, $internal, $entry, $operation);
				}
			},
		);
		$status = $response->getStatus();
		if (in_array($status, [200, 201, 204], true) && $mutationMayHaveStarted) {
			return $reverse === null ? ['status' => 'succeeded'] : ['status' => 'succeeded', 'reverse' => $reverse];
		}
		if ($mutationMayHaveStarted || $status === 207) {
			return ['status' => 'uncertain', 'error' => 'operation_result_uncertain'];
		}
		return $this->failureForStatus($status);
	}

	/** @param array{?IStorage, string} $resolved */
	private function checkLockedIdentity(array $resolved, int $expectedId, ?string $expectedEtag = null): void {
		[$storage, $path] = $resolved;
		$current = $storage?->getCache()->get($path);
		if (!$current || $current->getId() !== $expectedId
			|| ($expectedEtag !== null && '"' . $current->getEtag() . '"' !== $expectedEtag)) {
			throw new PreconditionFailed('The locked file operation object changed');
		}
	}

	private function checkSourceId(SabreServer $server, string $source, int $expectedId, ?int $trashRecordId = null): Node|ITrash {
		try {
			$node = $server->tree->getNodeForPath($source);
		} catch (NotFound) {
			throw new PreconditionFailed('File operation source disappeared');
		}
		if ((($node instanceof Node && $node->getId() === $expectedId)
				|| ($node instanceof ITrash && $node->getFileId() === $expectedId))
			&& ($trashRecordId === null || $this->matchesTrashRecord($node, $trashRecordId))) {
			return $node;
		}
		throw new PreconditionFailed('File operation source changed');
	}

	private function matchesTrashRecord(Node|ITrash $node, int $recordId): bool {
		$item = $node instanceof ITrash ? $node->getFileInfo() : null;
		return $item instanceof TrashItem
			&& $item->getTrashBackend() instanceof LegacyTrashBackend
			&& $item->getTrashRecordId() === $recordId;
	}

	private function checkDestinationEtag(SabreServer $server, string $path, string $etag): Node {
		try {
			$target = $server->tree->getNodeForPath($path);
		} catch (NotFound) {
			throw new PreconditionFailed('File operation destination disappeared');
		}
		if (!$target instanceof Node || $target->getETag() !== $etag) {
			throw new PreconditionFailed('File operation destination changed');
		}
		return $target;
	}

	private function failureForStatus(int $status): array {
		return match ($status) {
			409, 412 => ['status' => 'conflict', 'error' => 'operation_conflict'],
			401, 403 => ['status' => 'failed', 'error' => 'operation_forbidden'],
			404 => ['status' => 'failed', 'error' => 'operation_not_found'],
			423 => ['status' => 'failed', 'error' => 'operation_locked'],
			507 => ['status' => 'failed', 'error' => 'insufficient_storage'],
			default => ['status' => 'failed', 'error' => 'operation_failed'],
		};
	}

	private function unexpectedResult(Throwable $error, bool $mutationMayHaveStarted): array {
		$this->logger->warning('A queued file operation could not complete', ['exception' => $error]);
		return $mutationMayHaveStarted
			? ['status' => 'uncertain', 'error' => 'operation_result_uncertain']
			: ['status' => 'failed', 'error' => 'operation_failed'];
	}

	private function findSourceId(IUser $owner, string $path): ?int {
		$segments = explode('/', rawurldecode($path));
		try {
			if ($segments[0] === 'files') {
				$id = $this->rootFolder->getUserFolder($owner->getUID())->get($this->relativeFilePath($path))->getId();
			} elseif (count($segments) === 4 && $this->apps->isEnabledForUser('files_trashbin', $owner)) {
				$id = Server::get(ITrashManager::class)->getTrashRootItem($owner, $segments[3])?->getId();
			} else {
				return null;
			}
		} catch (NotFoundException|NotPermittedException|StorageNotAvailableException) {
			return null;
		}
		return $id > 0 ? $id : null;
	}

	private function relativeFilePath(string $path): string {
		return explode('/', rawurldecode($path), 3)[2];
	}

	private function isValidEtag(mixed $etag): bool {
		return is_string($etag) && preg_match('~\A"[^"\[\]\x00-\x20\x7f-\xff]{1,256}"\z~', $etag) === 1;
	}

	private function normalizeEntry(string $uid, string $operation, array $entry): array {
		if (!in_array($operation, ['move', 'copy', 'delete', 'restore'], true)) {
			throw new InvalidArgumentException('Unsupported file operation');
		}
		$normalized = ['source' => $this->normalizePath($uid, $entry['source'] ?? null, in_array($operation, ['delete', 'restore'], true))];
		if ($operation !== 'delete') {
			$destination = $this->normalizePath($uid, $entry['destination'] ?? null);
			if ($this->pathsOverlap($normalized['source'], $destination)) {
				throw new InvalidArgumentException('Source and destination overlap');
			}
			$overwrite = $entry['overwrite'] ?? false;
			if (!is_bool($overwrite)) {
				throw new InvalidArgumentException('Invalid overwrite value');
			}
			$normalized['destination'] = $destination;
			$normalized['overwrite'] = $overwrite;
			if (isset($entry['destinationEtag'])) {
				$etag = $entry['destinationEtag'];
				if (!$overwrite || !$this->isValidEtag($etag)) {
					throw new InvalidArgumentException('Invalid destination ETag');
				}
				$normalized['destinationEtag'] = $etag;
			}
		}
		if (isset($entry['fileId'])) {
			if (!is_int($entry['fileId']) || $entry['fileId'] <= 0) {
				throw new InvalidArgumentException('Invalid source file ID');
			}
			$normalized['fileId'] = $entry['fileId'];
		}
		if (array_key_exists('trashRecordId', $entry)) {
			if (!in_array($operation, ['delete', 'restore'], true) || !str_starts_with($normalized['source'], 'trashbin/')
				|| substr_count($normalized['source'], '/') !== 3
				|| ($entry['trashRecordId'] !== null && (!isset($normalized['fileId']) || !is_int($entry['trashRecordId']) || $entry['trashRecordId'] <= 0))) {
				throw new InvalidArgumentException('Invalid source trash record ID');
			}
			$normalized['trashRecordId'] = $entry['trashRecordId'];
		}
		if (isset($entry['requireTrash'])) {
			if (!is_bool($entry['requireTrash']) || $operation !== 'delete' || !str_starts_with($normalized['source'], 'files/')) {
				throw new InvalidArgumentException('Invalid trash requirement');
			}
			$normalized['requireTrash'] = $entry['requireTrash'];
		}
		if (isset($entry['sourceEtag'])) {
			if (!$this->isValidEtag($entry['sourceEtag'])) {
				throw new InvalidArgumentException('Invalid source ETag');
			}
			$normalized['sourceEtag'] = $entry['sourceEtag'];
		}
		return $normalized;
	}

	private function pathsOverlap(string $source, string $destination): bool {
		return $source === $destination
			|| str_starts_with($destination, $source . '/')
			|| str_starts_with($source, $destination . '/');
	}

	private function normalizePath(string $uid, mixed $path, bool $allowTrash = false): string {
		if (!is_string($path) || strlen($path) > 4096 || strpbrk($path, '?#') !== false
			|| preg_match('/%(?![a-fA-F0-9]{2})/', $path) === 1) {
			throw new InvalidArgumentException('Invalid file operation path');
		}
		if (str_starts_with($path, '/')) {
			$path = substr($path, 1);
		}
		$segments = array_map('rawurldecode', explode('/', $path));
		foreach ($segments as $segment) {
			if (in_array($segment, ['', '.', '..'], true) || strpbrk($segment, '/\\') !== false
				|| preg_match('/\A[^\x00-\x1F\x7F]+\z/u', $segment) !== 1) {
				throw new InvalidArgumentException('Invalid file operation path segment');
			}
		}
		if (($segments[1] ?? null) !== $uid
			|| !(($segments[0] === 'files' && count($segments) >= 3)
				|| ($allowTrash && $segments[0] === 'trashbin' && ($segments[2] ?? null) === 'trash' && count($segments) >= 4))) {
			throw new InvalidArgumentException('Path outside of owner file resources');
		}
		$path = implode('/', array_map('rawurlencode', $segments));
		if (strlen($path) > 4096) {
			throw new InvalidArgumentException('File operation path is too long');
		}
		return $path;
	}
}
