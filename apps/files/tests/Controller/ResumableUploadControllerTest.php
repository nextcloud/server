<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Controller;

use OCA\Files\Db\ResumableUploadMapper;
use OCA\Files\Response\AProblemResponse;
use OCA\Files\Service\ResumableUploadService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;
use OCP\Server;
use OCP\Snowflake\ISnowflakeDecoder;
use OCP\Snowflake\Snowflake;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;
use Test\Traits\UserTrait;

#[Group('DB')]
final class ResumableUploadControllerTest extends TestCase {
	use UserTrait;

	private const string username = 'user';

	private const string INTEROP = ResumableUploadController::HTTP_HEADER_UPLOAD_DRAFT_INTEROP_VERSION;

	private const string COMPLETE = ResumableUploadController::HTTP_HEADER_UPLOAD_COMPLETE;

	private const string OFFSET = ResumableUploadController::HTTP_HEADER_UPLOAD_OFFSET;

	private const string LENGTH = ResumableUploadController::HTTP_HEADER_UPLOAD_LENGTH;

	private const string LIMIT = ResumableUploadController::HTTP_HEADER_UPLOAD_LIMIT;

	private const string LOCATION = ResumableUploadController::HTTP_HEADER_LOCATION;

	private const string CONTENT_LENGTH = ResumableUploadController::HTTP_HEADER_CONTENT_LENGTH;

	private const string CONTENT_TYPE = ResumableUploadController::HTTP_HEADER_CONTENT_TYPE;

	private const string CONTENT_ENCODING = ResumableUploadController::HTTP_HEADER_CONTENT_ENCODING;

	private const string CACHE_CONTROL = ResumableUploadController::HTTP_HEADER_CACHE_CONTROL;

	/** Headers that are compared exactly, all others are ignored */
	private const array PROTOCOL_HEADERS = [
		self::INTEROP,
		self::COMPLETE,
		self::OFFSET,
		self::LENGTH,
		self::LIMIT,
		self::LOCATION,
		self::CONTENT_TYPE,
	];

	private const string TRUE = ResumableUploadController::SF_TRUE;

	private const string FALSE = ResumableUploadController::SF_FALSE;

	private const string VERSION = ResumableUploadController::UPLOAD_DRAFT_INTEROP_VERSION;

	private const string PARTIAL_UPLOAD = ResumableUploadController::MEDIA_TYPE_PARTIAL_UPLOAD;

	private const string PROBLEM = AProblemResponse::MEDIA_TYPE_PROBLEM_JSON;

	/** Creation time of every upload, as decoded from its Snowflake ID */
	private const int CREATED_AT = 1_800_000_000;

	private const string INCONSISTENT_LENGTH_BODY = '{"type":"https:\/\/iana.org\/assignments\/http-problem-types#inconsistent-upload-length","title":"inconsistent length values for upload"}';

	private const string FULL_LIMIT = 'max-age=' . ResumableUploadService::LIFETIME;

	/** Seconds passed since the creation of the uploads */
	private int $elapsed = 0;

	private ResumableUploadService $resumableUploadService;

	#[Override]
	public function setUp(): void {
		parent::setUp();

		$snowflakeDecoder = $this->createMock(ISnowflakeDecoder::class);
		$snowflakeDecoder
			->method('decode')
			->willReturn(new Snowflake(0, 0, false, 0, 0, new \DateTimeImmutable('@' . self::CREATED_AT)));
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory
			->method('getTime')
			->willReturnCallback(fn (): int => self::CREATED_AT + $this->elapsed);
		$this->resumableUploadService = new ResumableUploadService(
			Server::get(ResumableUploadMapper::class),
			$snowflakeDecoder,
			$timeFactory,
		);

		$this->createUser(self::username, '');
		self::loginAsUser(self::username);
	}

	/**
	 * @param array<string, string> $requestHeaders
	 * @param callable(ResumableUploadController): Response $method
	 */
	private function request(array $requestHeaders, string $requestBody, callable $method): Response {
		$request = $this->createMock(IRequest::class);
		$request
			->method('getHeader')
			->willReturnCallback(fn (string $name): string => $requestHeaders[$name] ?? '');

		$inputHandle = tmpfile();
		$this->assertNotFalse($inputHandle);
		if ($requestBody !== '') {
			$this->assertEquals(strlen($requestBody), fwrite($inputHandle, $requestBody));
			$this->assertEquals(0, fseek($inputHandle, 0));
		}

		$controller = new ResumableUploadController(
			'files',
			$request,
			self::username,
			Server::get(IURLGenerator::class),
			Server::get(ResumableUploadMapper::class),
			$this->resumableUploadService,
			Server::get(ISecureRandom::class),
			$inputHandle,
		);

		return $method($controller);
	}

	/**
	 * @param array<string, string|true> $expectedHeaders A Location of true only checks that a valid upload resource URL is present
	 */
	private function assertResponse(Response $response, int $expectedStatus, array $expectedHeaders, string $expectedBody = ''): void {
		/** @var array<string, string> $headers */
		$headers = array_intersect_key($response->getHeaders(), array_flip(self::PROTOCOL_HEADERS));

		if (($expectedHeaders[self::LOCATION] ?? null) === true) {
			$this->assertMatchesRegularExpression('#^http://localhost/index\.php/apps/files/upload/[A-Za-z0-9]{32}$#', $headers[self::LOCATION] ?? '');
			unset($expectedHeaders[self::LOCATION], $headers[self::LOCATION]);
		}

		$this->assertEquals($expectedStatus, $response->getStatus());
		$this->assertEquals($expectedHeaders, $headers);
		$this->assertEquals($expectedBody, $response->render());
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function create(array $headers, string $body = ''): Response {
		return $this->request([self::INTEROP => self::VERSION, ...$headers], $body, fn (ResumableUploadController $controller): Response => $controller->createResource());
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function append(string $token, array $headers, string $body = ''): Response {
		return $this->request([self::INTEROP => self::VERSION, self::CONTENT_TYPE => self::PARTIAL_UPLOAD, ...$headers], $body, fn (ResumableUploadController $controller): Response => $controller->appendResource($token));
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function check(string $token, array $headers = [self::INTEROP => self::VERSION]): Response {
		return $this->request($headers, '', fn (ResumableUploadController $controller): Response => $controller->checkResource($token));
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function delete(string $token, array $headers = [self::INTEROP => self::VERSION]): Response {
		return $this->request($headers, '', fn (ResumableUploadController $controller): Response => $controller->deleteResource($token));
	}

	/**
	 * Creates an incomplete upload with the given content and length.
	 */
	private function createIncomplete(string $body, ?int $length = null): string {
		$headers = [self::COMPLETE => self::FALSE, self::CONTENT_LENGTH => (string)strlen($body)];
		if ($length !== null) {
			$headers[self::LENGTH] = (string)$length;
		}

		$response = $this->create($headers, $body);
		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());

		$parts = explode('/', (string)$response->getHeaders()[self::LOCATION]);
		return end($parts);
	}

	/**
	 * @param array<string, string> $expectedHeaders
	 */
	private function assertState(string $token, array $expectedHeaders): void {
		$response = $this->check($token);
		$this->assertResponse($response, Http::STATUS_NO_CONTENT, [
			self::INTEROP => self::VERSION,
			self::LIMIT => 'max-age=' . (ResumableUploadService::LIFETIME - $this->elapsed),
			...$expectedHeaders,
		]);
		$this->assertEquals('no-store', $response->getHeaders()[self::CACHE_CONTROL]);
	}

	private function assertNotExists(string $token): void {
		$this->assertResponse($this->check($token), Http::STATUS_NOT_FOUND, [self::INTEROP => self::VERSION]);
	}

	public function testCreateComplete(): void {
		$response = $this->create([self::COMPLETE => self::TRUE, self::LENGTH => '3', self::CONTENT_LENGTH => '3'], 'abc');
		$this->assertResponse($response, Http::STATUS_CREATED, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::TRUE,
			self::OFFSET => '3',
			self::LIMIT => self::FULL_LIMIT,
			self::LOCATION => true,
		]);

		$parts = explode('/', (string)$response->getHeaders()[self::LOCATION]);
		$this->assertState(end($parts), [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::LENGTH => '3']);
	}

	public function testCreateCompleteLengthFromContentLength(): void {
		$response = $this->create([self::COMPLETE => self::TRUE, self::CONTENT_LENGTH => '3'], 'abc');
		$this->assertResponse($response, Http::STATUS_CREATED, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::TRUE,
			self::OFFSET => '3',
			self::LIMIT => self::FULL_LIMIT,
			self::LOCATION => true,
		]);
	}

	public function testCreateEmptyComplete(): void {
		$response = $this->create([self::COMPLETE => self::TRUE, self::CONTENT_LENGTH => '0']);
		$this->assertResponse($response, Http::STATUS_CREATED, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::TRUE,
			self::OFFSET => '0',
			self::LIMIT => self::FULL_LIMIT,
			self::LOCATION => true,
		]);
	}

	public function testCreateEmptyIncomplete(): void {
		$response = $this->create([self::COMPLETE => self::FALSE]);
		$this->assertResponse($response, Http::STATUS_CREATED, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '0',
			self::LIMIT => self::FULL_LIMIT,
			self::LOCATION => true,
		]);

		$parts = explode('/', (string)$response->getHeaders()[self::LOCATION]);
		$this->assertState(end($parts), [self::COMPLETE => self::FALSE, self::OFFSET => '0']);
	}

	public function testCreateIncompleteRecordsLength(): void {
		$token = $this->createIncomplete('abc', 9);
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::LENGTH => '9']);
	}

	public function testCreateStructuredFieldParameters(): void {
		$response = $this->create([self::COMPLETE => ' ?1;foo=bar', self::LENGTH => '3;baz', self::CONTENT_LENGTH => '3'], 'abc');
		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());
		$this->assertEquals(self::TRUE, $response->getHeaders()[self::COMPLETE]);
	}

	public function testCreateCompleteWithoutLength(): void {
		$response = $this->create([self::COMPLETE => self::TRUE], 'abc');
		$this->assertResponse($response, Http::STATUS_LENGTH_REQUIRED, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '0',
		]);
	}

	public function testCreateInconsistentLength(): void {
		$response = $this->create([self::COMPLETE => self::TRUE, self::LENGTH => '4', self::CONTENT_LENGTH => '3'], 'abc');
		$this->assertResponse($response, Http::STATUS_BAD_REQUEST, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '0',
			self::CONTENT_TYPE => self::PROBLEM,
		], self::INCONSISTENT_LENGTH_BODY);
	}

	public function testCreateContentLengthExceedsLength(): void {
		$response = $this->create([self::COMPLETE => self::FALSE, self::LENGTH => '2', self::CONTENT_LENGTH => '3'], 'abc');
		$this->assertResponse($response, Http::STATUS_BAD_REQUEST, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '0',
			self::CONTENT_TYPE => self::PROBLEM,
		], self::INCONSISTENT_LENGTH_BODY);
	}

	public function testCreateContentExceedsLengthWithoutContentLength(): void {
		$response = $this->create([self::COMPLETE => self::FALSE, self::LENGTH => '2'], 'abc');
		$this->assertResponse($response, Http::STATUS_BAD_REQUEST, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '0',
			self::CONTENT_TYPE => self::PROBLEM,
		], self::INCONSISTENT_LENGTH_BODY);
	}

	public function testCreateInterrupted(): void {
		$response = $this->create([self::COMPLETE => self::TRUE, self::CONTENT_LENGTH => '10'], 'abc');
		$this->assertResponse($response, Http::STATUS_BAD_REQUEST, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '3',
		]);
	}

	/**
	 * @return array<string, array{?string}>
	 */
	public static function dataInvalidUploadComplete(): array {
		return [
			'missing' => [null],
			'draft-05 syntax' => ['1'],
			'not a boolean' => ['true'],
		];
	}

	#[DataProvider('dataInvalidUploadComplete')]
	public function testCreateInvalidUploadComplete(?string $value): void {
		$response = $this->create($value === null ? [] : [self::COMPLETE => $value], 'abc');
		$this->assertResponse($response, Http::STATUS_BAD_REQUEST, [self::INTEROP => self::VERSION]);
	}

	/**
	 * @return array<string, array{array<string, string>}>
	 */
	public static function dataUnsupportedInteropVersion(): array {
		return [
			'missing' => [[]],
			'draft-05' => [[self::INTEROP => '6']],
		];
	}

	/**
	 * @param array<string, string> $headers
	 */
	#[DataProvider('dataUnsupportedInteropVersion')]
	public function testUnsupportedInteropVersion(array $headers): void {
		$token = $this->createIncomplete('abc');

		$expectedHeaders = [self::INTEROP => self::VERSION];
		$create = fn (ResumableUploadController $controller): Response => $controller->createResource();
		$append = fn (ResumableUploadController $controller): Response => $controller->appendResource($token);
		foreach ([$create, $append] as $method) {
			$response = $this->request([...$headers, self::COMPLETE => self::FALSE, self::OFFSET => '3', self::CONTENT_TYPE => self::PARTIAL_UPLOAD], 'def', $method);
			$this->assertResponse($response, Http::STATUS_NOT_IMPLEMENTED, $expectedHeaders);
		}

		$this->assertResponse($this->check($token, $headers), Http::STATUS_NOT_IMPLEMENTED, $expectedHeaders);
		$this->assertResponse($this->delete($token, $headers), Http::STATUS_NOT_IMPLEMENTED, $expectedHeaders);
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3']);
	}

	public function testAppend(): void {
		$token = $this->createIncomplete('abc', 6);

		$this->assertResponse($this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::CONTENT_LENGTH => '2'], 'de'), Http::STATUS_NO_CONTENT, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '5',
		]);
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '5', self::LENGTH => '6']);

		$this->assertResponse($this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '5', self::CONTENT_LENGTH => '1'], 'f'), Http::STATUS_NO_CONTENT, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::TRUE,
			self::OFFSET => '6',
		]);
		$this->assertState($token, [self::COMPLETE => self::TRUE, self::OFFSET => '6', self::LENGTH => '6']);
	}

	public function testAppendRecordsLength(): void {
		$token = $this->createIncomplete('abc');

		$response = $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::LENGTH => '9'], 'def');
		$this->assertEquals(Http::STATUS_NO_CONTENT, $response->getStatus());
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '6', self::LENGTH => '9']);
	}

	public function testAppendEmptyComplete(): void {
		$token = $this->createIncomplete('abc', 3);

		$response = $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '0']);
		$this->assertResponse($response, Http::STATUS_NO_CONTENT, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::TRUE,
			self::OFFSET => '3',
		]);
	}

	public function testAppendCompleteWithoutLength(): void {
		$token = $this->createIncomplete('abc');

		$response = $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3'], 'def');
		$this->assertResponse($response, Http::STATUS_LENGTH_REQUIRED, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '3',
		]);
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3']);
	}

	public function testAppendInterrupted(): void {
		$token = $this->createIncomplete('abc', 9);

		$response = $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '6'], 'de');
		$this->assertResponse($response, Http::STATUS_BAD_REQUEST, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '5',
		]);
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '5', self::LENGTH => '9']);

		$response = $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '5', self::CONTENT_LENGTH => '4'], 'fghi');
		$this->assertEquals(Http::STATUS_NO_CONTENT, $response->getStatus());
		$this->assertState($token, [self::COMPLETE => self::TRUE, self::OFFSET => '9', self::LENGTH => '9']);
	}

	public function testAppendInconsistentLength(): void {
		$token = $this->createIncomplete('abc', 6);

		$response = $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::LENGTH => '7'], 'def');
		$this->assertResponse($response, Http::STATUS_BAD_REQUEST, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '3',
			self::CONTENT_TYPE => self::PROBLEM,
		], self::INCONSISTENT_LENGTH_BODY);
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::LENGTH => '6']);
	}

	public function testAppendLengthBelowOffset(): void {
		$token = $this->createIncomplete('abc');

		$response = $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::LENGTH => '2'], 'def');
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertEquals(self::INCONSISTENT_LENGTH_BODY, $response->render());
	}

	public function testAppendCompleteBeforeLength(): void {
		$token = $this->createIncomplete('abc', 9);

		$response = $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '3'], 'def');
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertEquals(self::INCONSISTENT_LENGTH_BODY, $response->render());
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::LENGTH => '9']);
	}

	public function testAppendExceedsLengthDeactivates(): void {
		$token = $this->createIncomplete('abc', 5);

		$response = $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::CONTENT_LENGTH => '3'], 'def');
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertEquals(self::INCONSISTENT_LENGTH_BODY, $response->render());
		$this->assertNotExists($token);
	}

	public function testAppendExceedsLengthWithoutContentLengthDeactivates(): void {
		$token = $this->createIncomplete('abc', 5);

		$response = $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3'], 'def');
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertEquals(self::INCONSISTENT_LENGTH_BODY, $response->render());
		$this->assertNotExists($token);
	}

	public function testAppendMismatchingOffset(): void {
		$token = $this->createIncomplete('abc');

		$response = $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '2'], 'def');
		$this->assertResponse($response, Http::STATUS_CONFLICT, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '3',
			self::CONTENT_TYPE => self::PROBLEM,
		], '{"type":"https:\/\/iana.org\/assignments\/http-problem-types#mismatching-upload-offset","title":"offset from request does not match offset of resource","expected-offset":3,"provided-offset":2}');
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3']);
	}

	/**
	 * @return array<string, array{array<string, string>, int}>
	 */
	public static function dataInvalidAppendHeaders(): array {
		return [
			'missing offset' => [[self::COMPLETE => self::FALSE], Http::STATUS_BAD_REQUEST],
			'negative offset' => [[self::COMPLETE => self::FALSE, self::OFFSET => '-3'], Http::STATUS_BAD_REQUEST],
			'missing complete' => [[self::OFFSET => '3'], Http::STATUS_BAD_REQUEST],
			'draft-05 complete' => [[self::COMPLETE => '0', self::OFFSET => '3'], Http::STATUS_BAD_REQUEST],
			'wrong content type' => [[self::COMPLETE => self::FALSE, self::OFFSET => '3', self::CONTENT_TYPE => 'application/octet-stream'], Http::STATUS_BAD_REQUEST],
			'missing content type' => [[self::COMPLETE => self::FALSE, self::OFFSET => '3', self::CONTENT_TYPE => ''], Http::STATUS_BAD_REQUEST],
			'content encoding' => [[self::COMPLETE => self::FALSE, self::OFFSET => '3', self::CONTENT_ENCODING => 'gzip'], Http::STATUS_UNSUPPORTED_MEDIA_TYPE],
		];
	}

	/**
	 * @param array<string, string> $headers
	 */
	#[DataProvider('dataInvalidAppendHeaders')]
	public function testAppendInvalidHeaders(array $headers, int $expectedStatus): void {
		$token = $this->createIncomplete('abc');

		$response = $this->append($token, $headers, 'def');
		$this->assertEquals($expectedStatus, $response->getStatus());
		$this->assertEquals(self::FALSE, $response->getHeaders()[self::COMPLETE]);
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3']);
	}

	public function testAppendAlreadyCompleted(): void {
		$token = $this->createIncomplete('abc', 3);
		$this->assertEquals(Http::STATUS_NO_CONTENT, $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '0'])->getStatus());

		$response = $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3'], 'def');
		$this->assertResponse($response, Http::STATUS_BAD_REQUEST, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '3',
		]);
		$this->assertState($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::LENGTH => '3']);
	}

	public function testAppendNonExistent(): void {
		$response = $this->append('404', [self::COMPLETE => self::FALSE, self::OFFSET => '0'], 'abc');
		$this->assertResponse($response, Http::STATUS_NOT_FOUND, [self::INTEROP => self::VERSION, self::COMPLETE => self::FALSE]);
	}

	public function testCheckNonExistent(): void {
		$this->assertNotExists('404');
	}

	public function testDelete(): void {
		$token = $this->createIncomplete('abc');

		$this->assertResponse($this->delete($token), Http::STATUS_NO_CONTENT, [self::INTEROP => self::VERSION]);
		$this->assertNotExists($token);
	}

	public function testDeleteNonExistent(): void {
		$this->assertResponse($this->delete('404'), Http::STATUS_NOT_FOUND, [self::INTEROP => self::VERSION]);
	}

	public function testRemainingLifetime(): void {
		$token = $this->createIncomplete('abc');

		$this->elapsed = 3600;
		$this->assertEquals('max-age=' . (ResumableUploadService::LIFETIME - 3600), $this->check($token)->getHeaders()[self::LIMIT]);
	}

	/**
	 * @return list<array{callable(self, string): Response}>
	 */
	public static function expiredUploadRequests(): array {
		return [
			[fn (self $test, string $token): Response => $test->check($token)],
			[fn (self $test, string $token): Response => $test->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::CONTENT_LENGTH => '0'])],
			[fn (self $test, string $token): Response => $test->delete($token)],
		];
	}

	/**
	 * @param callable(self, string): Response $request
	 */
	#[DataProvider('expiredUploadRequests')]
	public function testExpired(callable $request): void {
		$token = $this->createIncomplete('abc');
		$upload = Server::get(ResumableUploadMapper::class)->findByToken(self::username, $token);
		$this->assertNotNull($upload);
		$this->assertFileExists($upload->path);

		$this->elapsed = ResumableUploadService::LIFETIME;
		$this->assertEquals(Http::STATUS_NOT_FOUND, $request($this, $token)->getStatus());
		$this->assertNull(Server::get(ResumableUploadMapper::class)->findByToken(self::username, $token));
		$this->assertFileDoesNotExist($upload->path);
	}

	private function finish(string $token, bool $overwrite = false): Response {
		return $this->request([], '', fn (ResumableUploadController $controller): Response => $controller->finishUpload($token, '/test.txt', 123, 456, $overwrite));
	}

	private function assertFinishedFile(string $expectedContent, int $start, int $end): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::username);

		/** @var File $file */
		$file = $userFolder->get('test.txt');
		$this->assertEquals($expectedContent, $file->getContent());
		$cacheEntry = $userFolder->getStorage()->getCache()->get($file->getInternalPath());
		$this->assertNotFalse($cacheEntry);
		$this->assertEquals('files/test.txt', $cacheEntry->getPath());
		$this->assertEquals(strlen($expectedContent), $cacheEntry->getSize());
		$this->assertEquals(123, $cacheEntry->getCreationTime());
		$this->assertEquals(456, $cacheEntry->getMTime());
		$this->assertGreaterThanOrEqual($start, $cacheEntry->getUploadTime());
		$this->assertLessThanOrEqual($end, $cacheEntry->getUploadTime());
		$this->assertEquals('text/plain', $cacheEntry->getMimetype());
	}

	public function testFinish(): void {
		$token = $this->createIncomplete('abc', 9);
		$this->assertEquals(Http::STATUS_NO_CONTENT, $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3'], 'def')->getStatus());
		$this->assertEquals(Http::STATUS_NO_CONTENT, $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '6', self::CONTENT_LENGTH => '3'], 'ghi')->getStatus());

		$start = time();
		$this->assertResponse($this->finish($token), Http::STATUS_NO_CONTENT, []);
		$end = time();

		$this->assertFinishedFile('abcdefghi', $start, $end);
		$this->assertNotExists($token);
	}

	public function testFinishIncomplete(): void {
		$token = $this->createIncomplete('abc', 9);

		$this->assertResponse($this->finish($token), Http::STATUS_BAD_REQUEST, []);
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::LENGTH => '9']);
	}

	public function testFinishExistingFile(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::username);
		$this->assertEquals(1, $userFolder->newFile('test.txt', 'z')->getSize());

		$token = $this->createIncomplete('abc', 3);
		$this->assertEquals(Http::STATUS_NO_CONTENT, $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '0'])->getStatus());

		$this->assertResponse($this->finish($token), Http::STATUS_CONFLICT, []);
		/** @var File $file */
		$file = $userFolder->get('test.txt');
		$this->assertEquals('z', $file->getContent());
	}

	public function testFinishExistingFileOverwrite(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::username);
		$this->assertEquals(1, $userFolder->newFile('test.txt', 'z')->getSize());

		$token = $this->createIncomplete('abc', 3);
		$this->assertEquals(Http::STATUS_NO_CONTENT, $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '0'])->getStatus());

		$start = time();
		$this->assertResponse($this->finish($token, true), Http::STATUS_NO_CONTENT, []);
		$end = time();

		$this->assertFinishedFile('abc', $start, $end);
	}

	public function testFinishExpired(): void {
		$token = $this->createIncomplete('abc', 3);
		$this->assertEquals(Http::STATUS_NO_CONTENT, $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '0'])->getStatus());

		$this->elapsed = ResumableUploadService::LIFETIME;
		$this->assertResponse($this->finish($token), Http::STATUS_NOT_FOUND, []);
		$this->assertNull(Server::get(ResumableUploadMapper::class)->findByToken(self::username, $token));
	}

	public function testFinishNonExistent(): void {
		$this->assertResponse($this->finish('404'), Http::STATUS_NOT_FOUND, []);
	}
}
