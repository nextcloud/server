<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Controller;

use OCA\Files\Db\ResumableUpload;
use OCA\Files\Db\ResumableUploadMapper;
use OCA\Files\Response\InconsistentLengthResponse;
use OCA\Files\Response\MismatchingOffsetResponse;
use OCA\Files\Service\ResumableUploadService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;
use OCP\Server;

/**
 * Implementation of https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15
 * All functionality described by the draft RFC is excluded from OpenAPI, only the custom endpoint to finish the upload is included.
 */
final class ResumableUploadController extends Controller {
	// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#appendix-B
	public const string UPLOAD_DRAFT_INTEROP_VERSION = '10';

	public const string MEDIA_TYPE_PARTIAL_UPLOAD = 'application/partial-upload';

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

	private const int TOKEN_LENGTH = 32;

	private const array BASE_HEADERS = [
		self::HTTP_HEADER_UPLOAD_DRAFT_INTEROP_VERSION => self::UPLOAD_DRAFT_INTEROP_VERSION,
	];

	// Some constraints are only for append, not create
	private bool $isCreation = false;

	public function __construct(
		string $appName,
		IRequest $request,
		private readonly ?string $userId,
		private readonly IURLGenerator $urlGenerator,
		private readonly ResumableUploadMapper $mapper,
		private readonly ResumableUploadService $resumableUploadService,
		private readonly ISecureRandom $secureRandom,
		/**
		 * Only meant for testing, there is no way to mock it otherwise
		 * @var ?resource $inputHandle
		 */
		private readonly mixed $inputHandle = null,
	) {
		parent::__construct($appName, $request);
	}

	private function isSupported(): bool {
		return $this->request->getHeader(self::HTTP_HEADER_UPLOAD_DRAFT_INTEROP_VERSION) === self::UPLOAD_DRAFT_INTEROP_VERSION;
	}

	/**
	 * Returns the bare item of a structured field item, ignoring its parameters.
	 */
	private function getStructuredFieldItem(string $name): string {
		$value = $this->request->getHeader($name);
		$parametersStart = strpos($value, ';');
		if ($parametersStart !== false) {
			$value = substr($value, 0, $parametersStart);
		}

		return trim($value, " \t");
	}

	/**
	 * Parses a structured field boolean, invalid values are ignored.
	 */
	private function getStructuredFieldBoolean(string $name): ?bool {
		return match ($this->getStructuredFieldItem($name)) {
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
	private function getStructuredFieldNonNegativeInteger(string $name): ?int {
		$value = $this->getStructuredFieldItem($name);
		if (preg_match('/^\d{1,15}$/', $value) !== 1) {
			return null;
		}

		return max(0, (int)$value);
	}

	/**
	 * @return ?non-negative-int
	 */
	private function getContentLength(): ?int {
		$value = $this->request->getHeader(self::HTTP_HEADER_CONTENT_LENGTH);
		if (preg_match('/^\d+$/', $value) !== 1) {
			return null;
		}

		return max(0, (int)$value);
	}

	private function getContentType(): ?string {
		$value = $this->request->getHeader(self::HTTP_HEADER_CONTENT_TYPE);
		if ($value !== '') {
			return $value;
		}

		return null;
	}

	/**
	 * @return non-negative-int|false
	 */
	private function getOffset(ResumableUpload $upload): int|false {
		clearstatcache(true, $upload->path);
		if (!is_file($upload->path)) {
			return false;
		}

		$size = filesize($upload->path);
		if ($size === false) {
			return false;
		}

		return max(0, $size);
	}

	/**
	 * https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-5.1.5
	 */
	private function getUploadLimit(ResumableUpload $upload): string {
		return 'max-age=' . $this->resumableUploadService->getRemainingLifetime($upload);
	}

	/**
	 * Headers of responses generated by the resumable upload protocol, as opposed to the target resource.
	 *
	 * @return array<string, string>
	 */
	private function getIncompleteHeaders(): array {
		return [
			...self::BASE_HEADERS,
			self::HTTP_HEADER_UPLOAD_COMPLETE => self::SF_FALSE,
		];
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'POST', url: '/upload', postfix: 'post')]
	#[FrontpageRoute(verb: 'PUT', url: '/upload', postfix: 'put')]
	#[FrontpageRoute(verb: 'PATCH', url: '/upload', postfix: 'patch')]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	public function createResource(): Response {
		if ($this->userId === null) {
			return new Response(Http::STATUS_UNAUTHORIZED, self::BASE_HEADERS); // @codeCoverageIgnore
		}

		if (!$this->isSupported()) {
			return new Response(Http::STATUS_NOT_IMPLEMENTED, self::BASE_HEADERS);
		}

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-6.1-1
		if ($this->getStructuredFieldBoolean(self::HTTP_HEADER_UPLOAD_COMPLETE) === null) {
			return new Response(Http::STATUS_BAD_REQUEST, self::BASE_HEADERS);
		}

		$token = $this->secureRandom->generate(self::TOKEN_LENGTH, ISecureRandom::CHAR_ALPHANUMERIC);

		$upload = new ResumableUpload();
		$upload->userId = $this->userId;
		$upload->token = $token;
		// TODO: Generate a proper path
		$upload->path = sys_get_temp_dir() . '/upload-' . $token;

		$this->mapper->insert($upload);

		if (touch($upload->path) === false) {
			$this->mapper->delete($upload); // @codeCoverageIgnore
			return new Response(Http::STATUS_INTERNAL_SERVER_ERROR, self::BASE_HEADERS); // @codeCoverageIgnore
		}

		$this->isCreation = true;
		$response = $this->appendResource($token);

		// Without a successful response the client can not learn the location of the upload resource, so it is removed
		if ($response->getStatus() >= 400) {
			$upload = $this->mapper->findByToken($this->userId, $token);
			if ($upload instanceof ResumableUpload) {
				$this->resumableUploadService->delete($upload);
			}
		}

		return $response;
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'PATCH', url: '/upload/{token}')]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	public function appendResource(string $token): Response {
		if ($this->userId === null) {
			return new Response(Http::STATUS_UNAUTHORIZED, self::BASE_HEADERS); // @codeCoverageIgnore
		}

		if (!$this->isSupported()) {
			return new Response(Http::STATUS_NOT_IMPLEMENTED, self::BASE_HEADERS);
		}

		$headers = $this->getIncompleteHeaders();

		if (!$this->isCreation) {
			// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.1-1
			if ($this->getContentType() !== self::MEDIA_TYPE_PARTIAL_UPLOAD) {
				return new Response(Http::STATUS_BAD_REQUEST, $headers);
			}

			// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-4
			if ($this->request->getHeader(self::HTTP_HEADER_CONTENT_ENCODING) !== '') {
				return new Response(Http::STATUS_UNSUPPORTED_MEDIA_TYPE, $headers);
			}
		}

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-3
		$isUploadComplete = $this->getStructuredFieldBoolean(self::HTTP_HEADER_UPLOAD_COMPLETE);
		if ($isUploadComplete === null) {
			return new Response(Http::STATUS_BAD_REQUEST, $headers);
		}

		$upload = $this->resumableUploadService->find($this->userId, $token);
		if (!$upload instanceof ResumableUpload) {
			return new Response(Http::STATUS_NOT_FOUND, $headers);
		}

		$offset = $this->getOffset($upload);
		if ($offset === false) {
			return new Response(Http::STATUS_INTERNAL_SERVER_ERROR, $headers); // @codeCoverageIgnore
		}

		$headers[self::HTTP_HEADER_UPLOAD_OFFSET] = (string)$offset;

		// No more representation data can be appended to a completed upload
		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-4.2-1
		if ($upload->complete === true) {
			return new Response(Http::STATUS_BAD_REQUEST, $headers);
		}

		if (!$this->isCreation) {
			// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-3
			$uploadOffset = $this->getStructuredFieldNonNegativeInteger(self::HTTP_HEADER_UPLOAD_OFFSET);
			if ($uploadOffset === null) {
				return new Response(Http::STATUS_BAD_REQUEST, $headers);
			}

			// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-3
			if ($uploadOffset !== $offset) {
				return new MismatchingOffsetResponse($offset, $uploadOffset, $headers);
			}
		}

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-4.3
		$contentLength = $this->getContentLength();
		$lengthIndicators = [$this->getStructuredFieldNonNegativeInteger(self::HTTP_HEADER_UPLOAD_LENGTH)];
		if ($isUploadComplete && $contentLength !== null) {
			$lengthIndicators[] = $offset + $contentLength;
		}

		$length = $upload->size;
		foreach ($lengthIndicators as $lengthIndicator) {
			if ($lengthIndicator === null) {
				continue;
			}

			if ($length !== null && $length !== $lengthIndicator) {
				return new InconsistentLengthResponse($headers);
			}

			$length = $lengthIndicator;
		}

		if ($length !== null && $length < $offset) {
			return new InconsistentLengthResponse($headers);
		}

		// Without a length the completeness of the request content can not be verified
		if ($isUploadComplete && $length === null) {
			return new Response(Http::STATUS_LENGTH_REQUIRED, $headers);
		}

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-8
		if ($length !== null && $contentLength !== null && $offset + $contentLength > $length) {
			$this->resumableUploadService->delete($upload);
			return new InconsistentLengthResponse($headers);
		}

		if ($length !== $upload->size) {
			$upload->size = $length;
			$this->mapper->update($upload);
		}

		$tmpFileHandle = fopen($upload->path, 'ab');
		if ($tmpFileHandle === false) {
			return new Response(Http::STATUS_INTERNAL_SERVER_ERROR, $headers); // @codeCoverageIgnore
		}

		$bodyHandle = $this->inputHandle ?? fopen('php://input', 'rb');
		if ($bodyHandle === false) {
			fclose($tmpFileHandle); // @codeCoverageIgnore
			return new Response(Http::STATUS_INTERNAL_SERVER_ERROR, $headers); // @codeCoverageIgnore
		}

		// Copying one byte more than allowed is enough to detect that the length would be exceeded
		$copied = stream_copy_to_stream($bodyHandle, $tmpFileHandle, $length === null ? null : $length - $offset + 1);
		fclose($bodyHandle);
		fclose($tmpFileHandle);
		if ($copied === false) {
			return new Response(Http::STATUS_INTERNAL_SERVER_ERROR, $headers); // @codeCoverageIgnore
		}

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-8
		if ($length !== null && $offset + $copied > $length) {
			$this->resumableUploadService->delete($upload);
			return new InconsistentLengthResponse($headers);
		}

		$offset += $copied;
		$headers[self::HTTP_HEADER_UPLOAD_OFFSET] = (string)$offset;

		// PHP does not report an interrupted request, the content just ends early.
		// The received data is kept so the client can resume, but the upload can not be complete.
		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-8.2-2
		if ($contentLength !== null && $copied < $contentLength) {
			return new Response(Http::STATUS_BAD_REQUEST, $headers);
		}

		if ($isUploadComplete) {
			if ($offset !== $length) {
				return new InconsistentLengthResponse($headers);
			}

			$upload->complete = true;
			$this->mapper->update($upload);
			$headers[self::HTTP_HEADER_UPLOAD_COMPLETE] = self::SF_TRUE;
		}

		if ($this->isCreation) {
			// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-6.2-4
			$headers[self::HTTP_HEADER_LOCATION] = $this->urlGenerator->linkToRouteAbsolute('files.ResumableUpload.appendResource', ['token' => $token]);
			$headers[self::HTTP_HEADER_UPLOAD_LIMIT] = $this->getUploadLimit($upload);
			return new Response(Http::STATUS_CREATED, $headers);
		}

		return new Response(Http::STATUS_NO_CONTENT, $headers);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	// The webserver will convert the HEAD request into a GET request, so we have to handle it this way
	#[FrontpageRoute(verb: 'GET', url: '/upload/{token}')]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	public function checkResource(string $token): Response {
		if ($this->userId === null) {
			return new Response(Http::STATUS_UNAUTHORIZED, self::BASE_HEADERS); // @codeCoverageIgnore
		}

		if (!$this->isSupported()) {
			return new Response(Http::STATUS_NOT_IMPLEMENTED, self::BASE_HEADERS);
		}

		$upload = $this->resumableUploadService->find($this->userId, $token);
		if (!$upload instanceof ResumableUpload) {
			return new Response(Http::STATUS_NOT_FOUND, self::BASE_HEADERS);
		}

		$offset = $this->getOffset($upload);
		if ($offset === false) {
			return new Response(Http::STATUS_INTERNAL_SERVER_ERROR, self::BASE_HEADERS); // @codeCoverageIgnore
		}

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-7.2-1
		$headers = [
			...self::BASE_HEADERS,
			self::HTTP_HEADER_CACHE_CONTROL => 'no-store',
			self::HTTP_HEADER_UPLOAD_COMPLETE => $upload->complete === true ? self::SF_TRUE : self::SF_FALSE,
			self::HTTP_HEADER_UPLOAD_OFFSET => (string)$offset,
			self::HTTP_HEADER_UPLOAD_LIMIT => $this->getUploadLimit($upload),
		];

		$length = $upload->size;
		if ($length !== null) {
			$headers[self::HTTP_HEADER_UPLOAD_LENGTH] = (string)$length;
		}

		return new Response(Http::STATUS_NO_CONTENT, $headers);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/upload/{token}')]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	public function deleteResource(string $token): Response {
		if ($this->userId === null) {
			return new Response(Http::STATUS_UNAUTHORIZED, self::BASE_HEADERS); // @codeCoverageIgnore
		}

		if (!$this->isSupported()) {
			return new Response(Http::STATUS_NOT_IMPLEMENTED, self::BASE_HEADERS);
		}

		$upload = $this->resumableUploadService->find($this->userId, $token);
		if (!$upload instanceof ResumableUpload) {
			return new Response(Http::STATUS_NOT_FOUND, self::BASE_HEADERS);
		}

		// https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-15#section-9.2-1
		$this->resumableUploadService->delete($upload);

		return new Response(Http::STATUS_NO_CONTENT, self::BASE_HEADERS);
	}

	/**
	 * Finish the upload.
	 *
	 * @param string $token The token of the upload
	 * @param string $path The final path where the file will be moved to
	 * @param int $createdTimestamp The unix timestamp of when the file was created
	 * @param int $lastModifiedTimestamp The unix timestamp of when the file was last modified
	 * @param bool $overwrite Whether an existing file should be overwritten
	 * @return Response<Http::STATUS_NO_CONTENT|Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array{}>
	 *
	 * 204: Upload finished successfully
	 * 400: Upload not complete
	 * 401: User is unauthorized
	 * 404: Upload not found
	 * 409: File already exists
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'POST', url: '/upload/{token}/finish')]
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	public function finishUpload(
		string $token,
		string $path,
		int $createdTimestamp,
		int $lastModifiedTimestamp,
		bool $overwrite = false,
	): Response {
		if ($this->userId === null) {
			return new Response(Http::STATUS_UNAUTHORIZED); // @codeCoverageIgnore
		}

		$upload = $this->resumableUploadService->find($this->userId, $token);
		if (!$upload instanceof ResumableUpload) {
			return new Response(Http::STATUS_NOT_FOUND);
		}

		if ($upload->complete !== true) {
			return new Response(Http::STATUS_BAD_REQUEST);
		}

		$userFolder = Server::get(IRootFolder::class)->getUserFolder($this->userId);

		if ($userFolder->nodeExists($path)) {
			if (!$overwrite) {
				return new Response(Http::STATUS_CONFLICT);
			}

			$userFolder->get($path)->delete();
		}

		$tmpFileHandle = fopen($upload->path, 'rb');
		if ($tmpFileHandle === false) {
			return new Response(Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		$outFile = $userFolder->newFile($path);
		$outFile->putContent($tmpFileHandle);

		$userFolder->getStorage()->getCache()->put($outFile->getInternalPath(), [
			'creation_time' => $createdTimestamp,
			'upload_time' => time(),
			'mtime' => $lastModifiedTimestamp,
			// TODO: https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-resumable-upload-05#name-upload-metadata
			'mimetype' => Server::get(IMimeTypeDetector::class)->detectPath($path),
		]);

		$this->resumableUploadService->delete($upload);

		return new Response(Http::STATUS_NO_CONTENT);
	}
}
