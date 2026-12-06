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
use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Connector\Sabre\Node;
use OCA\DAV\Connector\Sabre\ServerFactory;
use OCA\DAV\Files\Sharing\PublicFileOperationShareView;
use OCA\DAV\Files\Sharing\PublicLinkCheckPlugin;
use OCP\App\IAppManager;
use OCP\BeforeSabrePubliclyLoadedEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Folder;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IRequestId;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Auth\Backend\BackendInterface;
use Sabre\DAV\Auth\Plugin;
use Sabre\DAV\Exception as DavException;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\PreconditionFailed;
use Sabre\HTTP\Request as DavRequest;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Sabre\HTTP\Sapi;
use Throwable;

class PublicFileOperationExecutor {
	private const DAV_BASE = '/public.php/dav/';
	private const WRAPPER_PREFIX = 'queuedPublicFileOperation.';

	public function __construct(
		private readonly PublicFileOperationShare $access,
		private readonly ServerFactory $serverFactory,
		private readonly PublicFileOperationShareView $shareView,
		private readonly ISetupManager $setup,
		private readonly IAppManager $apps,
		private readonly IAppConfig $appConfig,
		private readonly IConfig $config,
		private readonly IRequestId $requestId,
		private readonly IEventDispatcher $events,
		private readonly LoggerInterface $logger,
	) {
	}

	/** @return array{shareId: string, seal: string, expiresAt: int} */
	public function bind(IShare $authenticatedShare): array {
		return $this->access->bind($authenticatedShare);
	}

	public function validate(IShare $authenticatedShare, string $operation, array $entry, ?array $binding = null): array {
		if (!$this->config->getSystemValueBool('filelocking.enabled', true)) {
			throw new FileOperationRequiresClientSession();
		}
		return $this->access->validate($authenticatedShare, $operation, $entry, $binding);
	}

	/** @return array{status: 'succeeded'|'failed'|'conflict'|'uncertain', error?: string} */
	public function execute(array $binding, string $operation, array $entry): array {
		try {
			$entry = $this->access->normalize($operation, $entry);
		} catch (InvalidArgumentException|FileOperationRequiresClientSession) {
			return ['status' => 'failed', 'error' => 'invalid_operation_entry'];
		}
		if (!isset($entry['fileId']) || (isset($entry['destination']) && !isset($entry['destinationParentId']))) {
			return ['status' => 'failed', 'error' => 'source_identity_unavailable'];
		}
		if (!$this->config->getSystemValueBool('filelocking.enabled', true)) {
			return ['status' => 'failed', 'error' => 'requires_client_session'];
		}

		$previousIncognito = \OC_User::isIncognitoMode();
		$mutationMayHaveStarted = false;
		$setupStarted = false;
		try {
			\OC_User::setIncognitoMode(true);
			$share = $this->authorize($binding, $operation, $entry);
			$this->apps->loadApps(['filesystem', 'authentication', 'logging']);
			$setupStarted = true;
			$this->setup->tearDown();
			return $this->executeDav($binding, $share, $operation, $entry, $mutationMayHaveStarted);
		} catch (DavException $exception) {
			if (!$mutationMayHaveStarted && $exception->getHTTPCode() < 500) {
				return $this->failureForStatus($exception->getHTTPCode());
			}
			return $this->unexpectedResult($exception, $mutationMayHaveStarted);
		} catch (ShareNotFound|InvalidArgumentException $exception) {
			return $mutationMayHaveStarted
				? $this->unexpectedResult($exception, true)
				: ['status' => 'failed', 'error' => 'operation_forbidden'];
		} catch (FileOperationRequiresClientSession $exception) {
			return $mutationMayHaveStarted
				? $this->unexpectedResult($exception, true)
				: ['status' => 'failed', 'error' => 'requires_client_session'];
		} catch (Throwable $exception) {
			return $this->unexpectedResult($exception, $mutationMayHaveStarted);
		} finally {
			try {
				if ($setupStarted) {
					try {
						$this->shareView->removeStorageWrappers(self::WRAPPER_PREFIX);
					} finally {
						$this->setup->tearDown();
					}
				}
			} finally {
				\OC_User::setIncognitoMode($previousIncognito);
			}
		}
	}

	private function authorize(array $binding, string $operation, array $entry): IShare {
		$this->appConfig->clearCache();
		$share = $this->access->resolve($binding);
		$this->access->checkPermissions($share, $operation, $entry);
		return $share;
	}

	private function executeDav(array $binding, IShare $share, string $operation, array $entry, bool &$mutationMayHaveStarted): array {
		$method = strtoupper($operation);
		$token = $share->getToken();
		$prefix = 'files/' . $token;
		$encodedPrefix = self::DAV_BASE . 'files/' . rawurlencode($token) . '/';
		$source = $prefix . '/' . rawurldecode($entry['source']);
		$destination = isset($entry['destination']) ? $encodedPrefix . $entry['destination'] : null;
		$url = $encodedPrefix . $entry['source'];
		$headers = ['Host' => 'localhost'];
		if ($destination !== null) {
			$headers['Destination'] = $destination;
			$headers['Overwrite'] = 'F';
		}
		$davRequest = new DavRequest($method, $url, $headers);
		$davRequest->setBaseUrl(self::DAV_BASE);
		$request = new Request(['server' => [
			'REQUEST_METHOD' => $method,
			'REQUEST_URI' => $url,
			'HTTP_HOST' => $headers['Host'],
		]], $this->requestId, $this->config);

		$auth = new class($davRequest, $token) implements BackendInterface {
			public function __construct(private readonly RequestInterface $internalRequest, private readonly string $token) {
			}

			#[\Override]
			public function check(RequestInterface $request, ResponseInterface $response): array {
				if ($request !== $this->internalRequest || !\OC_User::isIncognitoMode()) {
					return [false, 'Public file operation context is unavailable'];
				}
				return [true, 'principals/shares/' . $this->token];
			}

			#[\Override]
			public function challenge(RequestInterface $request, ResponseInterface $response): void {
			}
		};

		$root = null;
		$linkCheck = new PublicLinkCheckPlugin();
		$server = $this->serverFactory->createServer(true, self::DAV_BASE, $url, new Plugin($auth), function () use (
			$share, $entry, $linkCheck, &$root
		): View {
			$this->shareView->addStorageWrappers($share, false, self::WRAPPER_PREFIX);
			try {
				$root = $this->access->getRoot($share);
				$this->access->checkMounts($root, $entry);
			} catch (NotFoundException) {
				throw new NotFound('Public file operation root is unavailable');
			}
			$linkCheck->setFileInfo($root);
			return new View($root->getPath());
		}, $request);
		$server->httpRequest = $davRequest;
		$server->sapi = new class extends Sapi {
			#[\Override]
			public static function sendResponse(ResponseInterface $response): void {
			}
		};
		$server->addPlugin($linkCheck);
		$this->events->dispatchTyped(new BeforeSabrePubliclyLoadedEvent($server));

		$destinationPath = $destination !== null ? $prefix . '/' . rawurldecode($entry['destination']) : null;
		$server->on('beforeMethod:*', function () use ($server, $davRequest, $source, $destination, $destinationPath, $entry): void {
			if ($source !== $davRequest->getPath()
				|| ($destination !== null && $destinationPath !== $server->calculateUri($destination))) {
				throw new PreconditionFailed('Public file operation path did not resolve as submitted');
			}
			try {
				$node = $server->tree->getNodeForPath($source);
				$parent = $destinationPath === null ? null : $server->tree->getNodeForPath(PublicFileOperationShare::parentPath($destinationPath));
			} catch (NotFound) {
				throw new PreconditionFailed('Public file operation path disappeared');
			}
			if (!$node instanceof Node || $node->getId() !== $entry['fileId']
				|| ($destinationPath !== null && (!$parent instanceof Directory || $parent->getId() !== $entry['destinationParentId']))) {
				throw new PreconditionFailed('Public file operation identity changed');
			}
		}, 40);

		$response = $server->httpResponse;
		View::withMutationGuard(
			function (string $mutation, array $paths) use ($binding, $operation, $entry, &$root, &$mutationMayHaveStarted): void {
				if (!$root instanceof Folder || $mutation !== $operation) {
					throw new PreconditionFailed('Unexpected public file operation');
				}
				$this->checkLockedPaths($root, $entry, $paths);
				try {
					$this->authorize($binding, $operation, $entry);
					$this->access->checkMounts($root, $entry);
				} catch (ShareNotFound|InvalidArgumentException) {
					throw new Forbidden('Public file operation permission changed');
				}
				$mutationMayHaveStarted = true;
			},
			static fn () => $server->invokeMethod($davRequest, $response),
		);
		$status = $response->getStatus();
		if (in_array($status, [200, 201, 204], true) && $mutationMayHaveStarted) {
			return ['status' => 'succeeded'];
		}
		if ($mutationMayHaveStarted || $status === 207) {
			return ['status' => 'uncertain', 'error' => 'operation_result_uncertain'];
		}
		return $this->failureForStatus($status);
	}

	private function checkLockedPaths(Folder $root, array $entry, array $paths): void {
		$rootPath = Filesystem::normalizePath($root->getPath());
		$sourcePath = Filesystem::normalizePath($rootPath . '/' . rawurldecode($entry['source']));
		[$storage, $source] = $paths[$sourcePath] ?? [null, ''];
		if (!$storage instanceof IStorage || !$this->matchesId($storage, $source, $entry['fileId'])) {
			throw new PreconditionFailed('The locked public file operation source changed');
		}

		[$rootStorage, $internalRoot] = Filesystem::resolvePath($rootPath);
		if ($rootStorage !== $storage || !$this->matchesId($storage, $internalRoot, $root->getId())
			|| $source === '' || ($internalRoot !== '' && !str_starts_with($source, $internalRoot . '/'))) {
			throw new PreconditionFailed('The locked public file operation root changed');
		}

		if (isset($entry['destination'])) {
			$destinationPath = Filesystem::normalizePath($rootPath . '/' . rawurldecode($entry['destination']));
			[$destinationStorage, $destination] = $paths[$destinationPath] ?? [null, ''];
			$parent = PublicFileOperationShare::parentPath($destination);
			if ($destinationStorage !== $storage || $destination === ''
				|| ($internalRoot !== '' && !str_starts_with($destination, $internalRoot . '/'))
				|| !$this->matchesId($storage, $parent, $entry['destinationParentId'])
				|| $storage->file_exists($destination)) {
				throw new PreconditionFailed('The locked public file operation destination changed');
			}
		}
	}

	private function matchesId(IStorage $storage, string $path, int $id): bool {
		$entry = $storage->getCache()->get($path);
		return $entry && $entry->getId() === $id;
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

	private function unexpectedResult(Throwable $exception, bool $mutationMayHaveStarted): array {
		$this->logger->warning('A queued public file operation could not complete', ['exceptionType' => $exception::class]);
		return $mutationMayHaveStarted
			? ['status' => 'uncertain', 'error' => 'operation_result_uncertain']
			: ['status' => 'failed', 'error' => 'operation_failed'];
	}
}
