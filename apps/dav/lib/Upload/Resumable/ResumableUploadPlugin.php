<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Connector\Sabre\Exception\InvalidPath;
use OCA\DAV\Connector\Sabre\File;
use OCP\AppFramework\Http;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Share\IShare;
use Override;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * Implementation of https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15
 *
 * Uploads are created on the URL of the target file and continued on the upload resource at resumable-uploads/<user>/<token>.
 */
final class ResumableUploadPlugin extends ServerPlugin {
	// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#appendix-B
	public const string UPLOAD_DRAFT_INTEROP_VERSION = '10';

	public const string MEDIA_TYPE_PARTIAL_UPLOAD = 'application/partial-upload';

	public const string MEDIA_TYPE_PROBLEM_JSON = 'application/problem+json';

	public const string HTTP_HEADER_LOCATION = 'Location';

	public const string HTTP_HEADER_CONTENT_LENGTH = 'Content-Length';

	public const string HTTP_HEADER_CONTENT_TYPE = 'Content-Type';

	public const string HTTP_HEADER_CONTENT_ENCODING = 'Content-Encoding';

	public const string HTTP_HEADER_CACHE_CONTROL = 'Cache-Control';

	public const string HTTP_HEADER_UPLOAD_DRAFT_INTEROP_VERSION = 'Upload-Draft-Interop-Version';

	public const string HTTP_HEADER_UPLOAD_COMPLETE = 'Upload-Complete';

	public const string HTTP_HEADER_UPLOAD_OFFSET = 'Upload-Offset';

	public const string HTTP_HEADER_UPLOAD_LENGTH = 'Upload-Length';

	public const string HTTP_HEADER_UPLOAD_LIMIT = 'Upload-Limit';

	public const string SF_TRUE = '?1';

	public const string SF_FALSE = '?0';

	private const array BASE_HEADERS = [
		self::HTTP_HEADER_UPLOAD_DRAFT_INTEROP_VERSION => self::UPLOAD_DRAFT_INTEROP_VERSION,
	];

	private ?Server $server = null;

	/** Public share the requests are authenticated for, null for requests of users */
	private ?IShare $share = null;

	public function __construct(
		private readonly ResumableUploadService $resumableUploadService,
		private readonly IUserSession $userSession,
		private readonly ILockingProvider $lockingProvider,
		private readonly IURLGenerator $urlGenerator,
		private readonly IFilenameValidator $filenameValidator,
		private readonly IRootFolder $rootFolder,
	) {
	}

	#[Override]
	public function initialize(Server $server): void {
		$this->server = $server;

		// Before the CorePlugin, which handles these methods for regular requests
		$server->on('method:PUT', $this->httpCreate(...), 90);
		$server->on('method:POST', $this->httpCreate(...), 90);
		$server->on('method:PATCH', $this->httpAppend(...), 90);
		$server->on('method:HEAD', $this->httpHead(...), 90);
		$server->on('method:DELETE', $this->httpDelete(...), 90);
	}

	/**
	 * Uploads of public share requests are written to the files of the share and are only accessible through the share.
	 */
	public function setShare(IShare $share): void {
		$this->share = $share;
	}

	#[Override]
	public function getPluginName(): string {
		return 'resumable-upload';
	}

	/**
	 * Creates an upload resource for the target file of the request.
	 *
	 * Requests without the interop version and targets on storages without support for resumable uploads
	 * are left to the regular handling, which is the expected fallback for clients.
	 *
	 * https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-6
	 */
	public function httpCreate(RequestInterface $request, ResponseInterface $response): bool {
		if ($request->getHeader(self::HTTP_HEADER_UPLOAD_DRAFT_INTEROP_VERSION) !== self::UPLOAD_DRAFT_INTEROP_VERSION) {
			return true;
		}

		$userId = $this->share instanceof IShare ? $this->share->getSharedBy() : $this->userSession->getUser()?->getUID();
		if ($userId === null) {
			return true;
		}

		[$parentPath, $name] = $this->splitPath($request->getPath());
		try {
			$parent = $this->getServer()->tree->getNodeForPath($parentPath);
		} catch (NotFound) {
			return true;
		}

		if (!$parent instanceof Directory) {
			return true;
		}

		if ($parent->childExists($name)) {
			$target = $parent->getChild($name);
			if (!$target instanceof File) {
				return true;
			}

			if (!$target->getFileInfo()->isUpdateable()) {
				throw new Forbidden();
			}
		} else {
			if (!$parent->getFileInfo()->isCreatable()) {
				throw new Forbidden();
			}

			try {
				$this->filenameValidator->validateFilename($name);
			} catch (InvalidPathException $invalidPathException) {
				throw new InvalidPath($invalidPathException->getMessage(), false, $invalidPathException);
			}
		}

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-6.1-1
		if ($this->getStructuredFieldBoolean($request, self::HTTP_HEADER_UPLOAD_COMPLETE) === null) {
			$this->respond($response, Http::STATUS_BAD_REQUEST, self::BASE_HEADERS);
			return false;
		}

		$upload = $this->resumableUploadService->create(
			$userId,
			$this->share?->getToken(),
			$parent->getFileInfo()->getPath() . '/' . $name,
			trim($request->getPath(), '/'),
		);
		if (!$upload instanceof ResumableUpload) {
			return true;
		}

		// Without a successful response the client can not learn the location of the upload resource, so it is removed
		try {
			$this->append($upload, true, $request, $response);
		} catch (\Throwable $throwable) {
			$this->resumableUploadService->delete($upload);
			throw $throwable;
		}

		if ($response->getStatus() >= 400) {
			$this->resumableUploadService->delete($upload);
		}

		return false;
	}

	/**
	 * https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8
	 */
	public function httpAppend(RequestInterface $request, ResponseInterface $response): bool {
		$resource = $this->getUploadResource($request);
		if (!$resource instanceof UploadResource) {
			return true;
		}

		if (!$this->isSupported($request)) {
			$this->respond($response, Http::STATUS_NOT_IMPLEMENTED, self::BASE_HEADERS);
			return false;
		}

		$this->append($resource->upload, false, $request, $response);
		return false;
	}

	/**
	 * https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-7
	 */
	public function httpHead(RequestInterface $request, ResponseInterface $response): bool {
		$resource = $this->getUploadResource($request);
		if (!$resource instanceof UploadResource) {
			return true;
		}

		if (!$this->isSupported($request)) {
			$this->respond($response, Http::STATUS_NOT_IMPLEMENTED, self::BASE_HEADERS);
			return false;
		}

		$upload = $resource->upload;
		$offset = $this->getOffset($upload, $this->resumableUploadService->getWriter($upload));

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-7.2-1
		$headers = [
			...self::BASE_HEADERS,
			self::HTTP_HEADER_CACHE_CONTROL => 'no-store',
			self::HTTP_HEADER_UPLOAD_COMPLETE => $upload->complete === true ? self::SF_TRUE : self::SF_FALSE,
			self::HTTP_HEADER_UPLOAD_OFFSET => (string)$offset,
			self::HTTP_HEADER_UPLOAD_LIMIT => $this->getUploadLimit($upload),
		];
		if ($upload->size !== null) {
			$headers[self::HTTP_HEADER_UPLOAD_LENGTH] = (string)$upload->size;
		}

		$this->respond($response, Http::STATUS_NO_CONTENT, $headers);
		return false;
	}

	/**
	 * https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-9
	 */
	public function httpDelete(RequestInterface $request, ResponseInterface $response): bool {
		$resource = $this->getUploadResource($request);
		if (!$resource instanceof UploadResource) {
			return true;
		}

		if (!$this->isSupported($request)) {
			$this->respond($response, Http::STATUS_NOT_IMPLEMENTED, self::BASE_HEADERS);
			return false;
		}

		$lock = $this->getLockPath($resource->upload);
		try {
			$this->lockingProvider->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			$this->respond($response, Http::STATUS_CONFLICT, self::BASE_HEADERS);
			return false;
		}

		try {
			$this->resumableUploadService->delete($resource->upload);
		} finally {
			$this->lockingProvider->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}

		$this->respond($response, Http::STATUS_NO_CONTENT, self::BASE_HEADERS);
		return false;
	}

	private function append(ResumableUpload $upload, bool $isCreation, RequestInterface $request, ResponseInterface $response): void {
		$headers = [
			...self::BASE_HEADERS,
			self::HTTP_HEADER_UPLOAD_COMPLETE => self::SF_FALSE,
		];

		if (!$isCreation) {
			// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.1-1
			if ($request->getHeader(self::HTTP_HEADER_CONTENT_TYPE) !== self::MEDIA_TYPE_PARTIAL_UPLOAD) {
				$this->respond($response, Http::STATUS_BAD_REQUEST, $headers);
				return;
			}

			// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-4
			if (($request->getHeader(self::HTTP_HEADER_CONTENT_ENCODING) ?? '') !== '') {
				$this->respond($response, Http::STATUS_UNSUPPORTED_MEDIA_TYPE, $headers);
				return;
			}
		}

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-3
		$isUploadComplete = $this->getStructuredFieldBoolean($request, self::HTTP_HEADER_UPLOAD_COMPLETE);
		if ($isUploadComplete === null) {
			$this->respond($response, Http::STATUS_BAD_REQUEST, $headers);
			return;
		}

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-10
		$lock = $this->getLockPath($upload);
		try {
			$this->lockingProvider->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			$this->respond($response, Http::STATUS_CONFLICT, $headers);
			return;
		}

		try {
			// Reload, as another request might have changed the upload while waiting for the lock
			$upload = $this->resumableUploadService->find($upload->userId, $upload->shareToken, $upload->token);
			if (!$upload instanceof ResumableUpload) {
				$this->respond($response, Http::STATUS_NOT_FOUND, $headers);
				return;
			}

			$this->appendLocked($upload, $isCreation, $isUploadComplete, $request, $response, $headers);
		} finally {
			$this->lockingProvider->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function appendLocked(ResumableUpload $upload, bool $isCreation, bool $isUploadComplete, RequestInterface $request, ResponseInterface $response, array $headers): void {
		$writer = $this->resumableUploadService->getWriter($upload);
		$offset = $this->getOffset($upload, $writer);
		$headers[self::HTTP_HEADER_UPLOAD_OFFSET] = (string)$offset;

		// No more representation data can be appended to a completed upload
		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-4.2-1
		if ($upload->complete === true) {
			$this->respond($response, Http::STATUS_BAD_REQUEST, $headers);
			return;
		}

		if (!$isCreation) {
			// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-3
			$uploadOffset = $this->getStructuredFieldNonNegativeInteger($request, self::HTTP_HEADER_UPLOAD_OFFSET);
			if ($uploadOffset === null) {
				$this->respond($response, Http::STATUS_BAD_REQUEST, $headers);
				return;
			}

			// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-14.1
			if ($uploadOffset !== $offset) {
				$this->respondProblem($response, Http::STATUS_CONFLICT, $headers, 'mismatching-upload-offset', 'offset from request does not match offset of resource', [
					'expected-offset' => $offset,
					'provided-offset' => $uploadOffset,
				]);
				return;
			}
		}

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-4.3
		$contentLength = $this->getContentLength($request);
		$lengthIndicators = [$this->getStructuredFieldNonNegativeInteger($request, self::HTTP_HEADER_UPLOAD_LENGTH)];
		if ($isUploadComplete && $contentLength !== null) {
			$lengthIndicators[] = $offset + $contentLength;
		}

		$length = $upload->size;
		foreach ($lengthIndicators as $lengthIndicator) {
			if ($lengthIndicator === null) {
				continue;
			}

			if ($length !== null && $length !== $lengthIndicator) {
				$this->respondInconsistentLength($response, $headers);
				return;
			}

			$length = $lengthIndicator;
		}

		if ($length !== null && $length < $offset) {
			$this->respondInconsistentLength($response, $headers);
			return;
		}

		// Without a length the completeness of the request content can not be verified
		if ($isUploadComplete && $length === null) {
			$this->respond($response, Http::STATUS_LENGTH_REQUIRED, $headers);
			return;
		}

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-8
		if ($length !== null && $contentLength !== null && $offset + $contentLength > $length) {
			$this->resumableUploadService->delete($upload);
			$this->respondInconsistentLength($response, $headers);
			return;
		}

		// The part file is not counted against the quota, so the space is checked against the length of the upload
		try {
			$parent = $this->rootFolder->get(dirname($upload->targetPath));
		} catch (NotFoundException $notFoundException) {
			throw new Conflict('The parent of the target does not exist anymore', 0, $notFoundException);
		}

		if (!$parent instanceof Folder) {
			throw new Conflict('The parent of the target is not a folder');
		}

		$free = $parent->getFreeSpace();
		$maxSize = $free >= 0 ? $free : null;
		$requiredSize = $length ?? ($contentLength === null ? null : $offset + $contentLength);
		if ($maxSize !== null && $requiredSize !== null && $requiredSize > $maxSize) {
			$this->respond($response, Http::STATUS_INSUFFICIENT_STORAGE, $headers);
			return;
		}

		if ($length !== $upload->size) {
			$upload->size = $length;
			$this->resumableUploadService->update($upload);
		}

		// Copying one byte more than allowed is enough to detect that a limit would be exceeded
		$limit = $length ?? $maxSize;
		$copied = $writer->append($request->getBodyAsStream(), $limit === null ? null : max(0, $limit - $offset + 1));

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-8
		if ($length !== null && $offset + $copied > $length) {
			$this->resumableUploadService->delete($upload);
			$this->respondInconsistentLength($response, $headers);
			return;
		}

		if ($maxSize !== null && $offset + $copied > $maxSize) {
			$this->resumableUploadService->delete($upload);
			$this->respond($response, Http::STATUS_INSUFFICIENT_STORAGE, $headers);
			return;
		}

		$offset += $copied;
		$headers[self::HTTP_HEADER_UPLOAD_OFFSET] = (string)$offset;

		// PHP does not report an interrupted request, the content just ends early.
		// The received data is kept so the client can resume, but the upload can not be complete.
		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-2
		if ($contentLength !== null && $copied < $contentLength) {
			$this->respond($response, Http::STATUS_BAD_REQUEST, $headers);
			return;
		}

		if ($isUploadComplete) {
			if ($offset !== $length) {
				$this->respondInconsistentLength($response, $headers);
				return;
			}

			$upload->complete = true;
			$this->resumableUploadService->update($upload);
			$this->complete($upload, $writer, $request, $response, $headers);
			return;
		}

		if ($isCreation) {
			// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-6.2-4
			$headers[self::HTTP_HEADER_LOCATION] = $this->urlGenerator->getAbsoluteURL(
				$this->getServer()->getBaseUri() . RootCollection::NAME . '/' . ($upload->shareToken ?? $upload->userId) . '/' . $upload->token,
			);
			$headers[self::HTTP_HEADER_UPLOAD_LIMIT] = $this->getUploadLimit($upload);
			$this->respond($response, Http::STATUS_CREATED, $headers);
			return;
		}

		$this->respond($response, Http::STATUS_NO_CONTENT, $headers);
	}

	/**
	 * Moves the part file to the target, the response is the one of the target resource.
	 *
	 * https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-4.1.1
	 *
	 * @param array<string, string> $headers
	 */
	private function complete(ResumableUpload $upload, IResumableUploadWriter $writer, RequestInterface $request, ResponseInterface $response, array $headers): void {
		$targetPath = $upload->davPath;
		[$parentPath, $name] = $this->splitPath($targetPath);
		try {
			$parent = $this->getServer()->tree->getNodeForPath($parentPath);
		} catch (NotFound $notFound) {
			throw new Conflict('The parent of the target does not exist anymore', 0, $notFound);
		}

		if (!$parent instanceof Directory) {
			throw new Conflict('The parent of the target is not a directory');
		}

		$target = $parent->childExists($name) ? $parent->getChild($name) : null;
		if ($target !== null && !$target instanceof File) {
			throw new Conflict('The target is not a file');
		}

		$isInPlace = $upload->partPath === $upload->targetPath;
		if (!$target instanceof File) {
			if ($isInPlace) {
				throw new Conflict('The target does not exist anymore');
			}

			$writer->complete();
			[$partStorage, $internalPartPath] = $writer->getPartFile();
			$parent->createFileFromPartFile($name, $partStorage, $internalPartPath);
			$status = Http::STATUS_CREATED;
		} else {
			// The LockPlugin only holds a shared lock on the target for PUT requests, like Directory::createFile() does for new files
			$lockTarget = $request->getMethod() !== 'PUT';
			if ($lockTarget) {
				$target->acquireLock(ILockingProvider::LOCK_SHARED);
			}

			try {
				if ($isInPlace) {
					$target->putInPlace($writer->complete(...));
				} else {
					$writer->complete();
					[$partStorage, $internalPartPath] = $writer->getPartFile();
					$target->putFromPartFile($partStorage, $internalPartPath);
				}
			} finally {
				if ($lockTarget) {
					$target->releaseLock(ILockingProvider::LOCK_SHARED);
				}
			}

			$status = Http::STATUS_NO_CONTENT;
		}

		$this->resumableUploadService->delete($upload);

		$this->getServer()->tree->markDirty($parentPath);
		try {
			$target = $this->getServer()->tree->getNodeForPath($targetPath);
		} catch (NotFound) {
			// The target can not be read, for example in a file drop
			$target = null;
		}

		if ($target instanceof File) {
			$headers['ETag'] = $target->getETag();
			$headers['OC-ETag'] = $target->getETag();
			$headers['OC-FileId'] = (string)$target->getFileId();
		}

		$headers[self::HTTP_HEADER_UPLOAD_COMPLETE] = self::SF_TRUE;
		$this->respond($response, $status, $headers);
	}

	/**
	 * An upload whose data is gone, for example because the folder of its part file was deleted, can not be continued.
	 *
	 * @return non-negative-int
	 * @throws NotFound
	 */
	private function getOffset(ResumableUpload $upload, IResumableUploadWriter $writer): int {
		try {
			return $writer->getOffset();
		} catch (NotFoundException $notFoundException) {
			$this->resumableUploadService->delete($upload);
			throw new NotFound('The data of the upload does not exist anymore', 0, $notFoundException);
		}
	}

	private function getServer(): Server {
		if (!$this->server instanceof Server) {
			throw new \LogicException('The plugin is not initialized');
		}

		return $this->server;
	}

	/**
	 * Splits a path of the DAV tree into the path of the parent and the name.
	 *
	 * @return array{string, string}
	 */
	private function splitPath(string $path): array {
		$path = trim($path, '/');
		$separator = strrpos($path, '/');
		if ($separator === false) {
			return ['', $path];
		}

		return [substr($path, 0, $separator), substr($path, $separator + 1)];
	}

	private function getUploadResource(RequestInterface $request): ?UploadResource {
		if (!str_starts_with($request->getPath(), RootCollection::NAME . '/')) {
			return null;
		}

		$node = $this->getServer()->tree->getNodeForPath($request->getPath());
		return $node instanceof UploadResource ? $node : null;
	}

	private function getLockPath(ResumableUpload $upload): string {
		return 'resumable-upload/' . $upload->token;
	}

	private function isSupported(RequestInterface $request): bool {
		return $request->getHeader(self::HTTP_HEADER_UPLOAD_DRAFT_INTEROP_VERSION) === self::UPLOAD_DRAFT_INTEROP_VERSION;
	}

	/**
	 * https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-5.1.5
	 */
	private function getUploadLimit(ResumableUpload $upload): string {
		return 'max-age=' . $this->resumableUploadService->getRemainingLifetime($upload);
	}

	/**
	 * Returns the bare item of a structured field item, ignoring its parameters.
	 */
	private function getStructuredFieldItem(RequestInterface $request, string $name): string {
		$value = $request->getHeader($name) ?? '';
		$parametersStart = strpos($value, ';');
		if ($parametersStart !== false) {
			$value = substr($value, 0, $parametersStart);
		}

		return trim($value, " \t");
	}

	/**
	 * Parses a structured field boolean, invalid values are ignored.
	 */
	private function getStructuredFieldBoolean(RequestInterface $request, string $name): ?bool {
		return match ($this->getStructuredFieldItem($request, $name)) {
			self::SF_TRUE => true,
			self::SF_FALSE => false,
			default => null,
		};
	}

	/**
	 * Parses a non-negative structured field integer, invalid values are ignored.
	 *
	 * @return ?non-negative-int
	 */
	private function getStructuredFieldNonNegativeInteger(RequestInterface $request, string $name): ?int {
		$value = $this->getStructuredFieldItem($request, $name);
		if (preg_match('/^\d{1,15}$/', $value) !== 1) {
			return null;
		}

		return max(0, (int)$value);
	}

	/**
	 * @return ?non-negative-int
	 */
	private function getContentLength(RequestInterface $request): ?int {
		$value = $request->getHeader(self::HTTP_HEADER_CONTENT_LENGTH) ?? '';
		if (preg_match('/^\d+$/', $value) !== 1) {
			return null;
		}

		return max(0, (int)$value);
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function respond(ResponseInterface $response, int $status, array $headers, string $body = ''): void {
		$response->setStatus($status);
		$response->setHeaders($headers);
		$response->setHeader(self::HTTP_HEADER_CONTENT_LENGTH, (string)strlen($body));
		$response->setBody($body);
	}

	/**
	 * Responds with a problem from https://iana.org/assignments/http-problem-types
	 *
	 * @param array<string, string> $headers
	 * @param array<string, int> $extensions
	 */
	private function respondProblem(ResponseInterface $response, int $status, array $headers, string $type, string $title, array $extensions = []): void {
		$body = json_encode([
			'type' => 'https://iana.org/assignments/http-problem-types#' . $type,
			'title' => $title,
			...$extensions,
		], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		$headers[self::HTTP_HEADER_CONTENT_TYPE] = self::MEDIA_TYPE_PROBLEM_JSON;
		$this->respond($response, $status, $headers, $body);
	}

	/**
	 * https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-14.2
	 *
	 * @param array<string, string> $headers
	 */
	private function respondInconsistentLength(ResponseInterface $response, array $headers): void {
		$this->respondProblem($response, Http::STATUS_BAD_REQUEST, $headers, 'inconsistent-upload-length', 'inconsistent length values for upload');
	}
}
