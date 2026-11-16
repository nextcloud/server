<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Upload\Resumable;

use OC\AppFramework\Http\Request as NcRequest;
use OC\Files\View;
use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Files\FilesHome;
use OCA\DAV\Files\Sharing\RootCollection as SharingRootCollection;
use OCA\DAV\Upload\Resumable\ResumableUploadMapper;
use OCA\DAV\Upload\Resumable\ResumableUploadPlugin;
use OCA\DAV\Upload\Resumable\ResumableUploadService;
use OCA\DAV\Upload\Resumable\ResumableUploadWriterFactory;
use OCA\DAV\Upload\Resumable\RootCollection;
use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IRequestId;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Security\ISecureRandom;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\Snowflake\ISnowflakeDecoder;
use OCP\Snowflake\Snowflake;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Sabre\DAV\SimpleCollection;
use Sabre\DAV\Tree;
use Sabre\DAVACL\PrincipalBackend\BackendInterface;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Sabre\HTTP\ResponseInterface;
use Sabre\HTTP\Sapi;
use Test\TestCase;
use Test\Traits\UserTrait;

#[Group('DB')]
final class ResumableUploadPluginTest extends TestCase {
	use UserTrait;

	private const string INTEROP = ResumableUploadPlugin::HTTP_HEADER_UPLOAD_DRAFT_INTEROP_VERSION;

	private const string COMPLETE = ResumableUploadPlugin::HTTP_HEADER_UPLOAD_COMPLETE;

	private const string OFFSET = ResumableUploadPlugin::HTTP_HEADER_UPLOAD_OFFSET;

	private const string LENGTH = ResumableUploadPlugin::HTTP_HEADER_UPLOAD_LENGTH;

	private const string LIMIT = ResumableUploadPlugin::HTTP_HEADER_UPLOAD_LIMIT;

	private const string LOCATION = ResumableUploadPlugin::HTTP_HEADER_LOCATION;

	private const string CONTENT_LENGTH = ResumableUploadPlugin::HTTP_HEADER_CONTENT_LENGTH;

	private const string CONTENT_TYPE = ResumableUploadPlugin::HTTP_HEADER_CONTENT_TYPE;

	private const string CONTENT_ENCODING = ResumableUploadPlugin::HTTP_HEADER_CONTENT_ENCODING;

	private const string CACHE_CONTROL = ResumableUploadPlugin::HTTP_HEADER_CACHE_CONTROL;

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

	private const string TRUE = ResumableUploadPlugin::SF_TRUE;

	private const string FALSE = ResumableUploadPlugin::SF_FALSE;

	private const string VERSION = ResumableUploadPlugin::UPLOAD_DRAFT_INTEROP_VERSION;

	private const string PARTIAL_UPLOAD = ResumableUploadPlugin::MEDIA_TYPE_PARTIAL_UPLOAD;

	private const string PROBLEM = ResumableUploadPlugin::MEDIA_TYPE_PROBLEM_JSON;

	/** Creation time of every upload, as decoded from its Snowflake ID */
	private const int CREATED_AT = 1_800_000_000;

	private const string FULL_LIMIT = 'max-age=' . ResumableUploadService::LIFETIME;

	private const string INCONSISTENT_LENGTH_BODY = '{"type":"https://iana.org/assignments/http-problem-types#inconsistent-upload-length","title":"inconsistent length values for upload"}';

	/** Seconds passed since the creation of the uploads */
	private int $elapsed = 0;

	private ResumableUploadService $resumableUploadService;

	private string $user;

	private Folder $userFolder;

	/** Public share the requests are made through, null for requests of the user */
	private ?IShare $share = null;

	#[Override]
	protected function setUp(): void {
		parent::setUp();

		$this->user = $this->getUniqueID('resumable-upload-');
		$this->createUser($this->user, '');
		self::loginAsUser($this->user);
		$this->userFolder = Server::get(IRootFolder::class)->getUserFolder($this->user);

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
			Server::get(ResumableUploadWriterFactory::class),
			Server::get(ISecureRandom::class),
			$snowflakeDecoder,
			$timeFactory,
			Server::get(LoggerInterface::class),
		);
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function request(string $method, string $path, array $headers, string $body = ''): Response {
		$principalBackend = $this->createMock(BackendInterface::class);
		$principalBackend
			->method('getPrincipalByPath')
			->willReturnCallback(fn (string $path): array => ['uri' => $path]);

		if ($this->share instanceof IShare) {
			$sharedFolder = $this->share->getNode();
			$this->assertInstanceOf(Folder::class, $sharedFolder);
			/** @psalm-suppress InternalClass,InternalMethod The public DAV server roots the share with a view as well */
			$shareRoot = new Directory(new View($sharedFolder->getPath()), $sharedFolder);
			$root = new SimpleCollection('root', [
				new SharingRootCollection($shareRoot, $principalBackend, 'principals/shares'),
				new RootCollection($principalBackend, 'principals/shares', $this->resumableUploadService, Server::get(IUserSession::class), Server::get(IShareManager::class)),
			]);
		} else {
			$currentUser = Server::get(IUserSession::class)->getUser()?->getUID();
			$this->assertNotNull($currentUser);
			$root = new SimpleCollection('root', [
				new SimpleCollection('files', [new FilesHome(['uri' => 'principals/users/' . $currentUser], Server::get(IRootFolder::class)->getUserFolder($currentUser))]),
				new RootCollection($principalBackend, 'principals/users', $this->resumableUploadService, Server::get(IUserSession::class), Server::get(IShareManager::class)),
			]);
		}

		$server = new \Sabre\DAV\Server(new Tree($root), new class extends Sapi {
			#[Override]
			public static function sendResponse(ResponseInterface $response): void {
			}
		});
		$server->setBaseUri('/');

		$plugin = new ResumableUploadPlugin(
			$this->resumableUploadService,
			Server::get(IUserSession::class),
			Server::get(ILockingProvider::class),
			Server::get(IURLGenerator::class),
			Server::get(IFilenameValidator::class),
			Server::get(IRootFolder::class),
		);
		if ($this->share instanceof IShare) {
			$plugin->setShare($this->share);
		}

		$server->addPlugin($plugin);
		$exceptions = [];
		$server->on('exception', function (\Throwable $exception) use (&$exceptions): void {
			$exceptions[] = $exception;
		});

		$bodyHandle = fopen('php://temp', 'r+');
		$this->assertNotFalse($bodyHandle);
		fwrite($bodyHandle, $body);
		rewind($bodyHandle);
		$server->httpRequest = new Request($method, '/' . $path, $headers, $bodyHandle);
		$server->httpResponse = new Response();

		$serverParams = [];
		foreach ($headers as $name => $value) {
			$serverParams['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
		}

		$this->overwriteService(IRequest::class, new NcRequest(['server' => $serverParams], $this->createMock(IRequestId::class), $this->createMock(IConfig::class)));
		$server->start();
		$this->restoreService(IRequest::class);

		$response = $server->httpResponse;
		$this->assertInstanceOf(Response::class, $response);
		if ($response->getStatus() >= 500 && $exceptions !== []) {
			throw $exceptions[0];
		}

		return $response;
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function create(array $headers, string $body = '', string $name = 'test.txt'): Response {
		return $this->request('PUT', 'files/' . $this->getPrincipalName() . '/' . $name, [self::INTEROP => self::VERSION, ...$headers], $body);
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function append(string $token, array $headers, string $body = ''): Response {
		return $this->request('PATCH', $this->getResourcePath($token), [self::INTEROP => self::VERSION, self::CONTENT_TYPE => self::PARTIAL_UPLOAD, ...$headers], $body);
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function check(string $token, array $headers = [self::INTEROP => self::VERSION]): Response {
		return $this->request('HEAD', $this->getResourcePath($token), $headers);
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function delete(string $token, array $headers = [self::INTEROP => self::VERSION]): Response {
		return $this->request('DELETE', $this->getResourcePath($token), $headers);
	}

	private function getResourcePath(string $token): string {
		return RootCollection::NAME . '/' . $this->getPrincipalName() . '/' . $token;
	}

	private function getPrincipalName(): string {
		return $this->share?->getToken() ?? $this->user;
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

		$parts = explode('/', (string)$response->getHeader(self::LOCATION));
		return end($parts);
	}

	/**
	 * @param array<string, string|true> $expectedHeaders A Location of true only checks that a valid upload resource URL is present
	 */
	private function assertResponse(Response $response, int $expectedStatus, array $expectedHeaders, string $expectedBody = ''): void {
		$headers = [];
		foreach (self::PROTOCOL_HEADERS as $name) {
			$value = $response->getHeader($name);
			if ($value !== null) {
				$headers[$name] = $value;
			}
		}

		if (($expectedHeaders[self::LOCATION] ?? null) === true) {
			$this->assertMatchesRegularExpression('#^http://localhost/resumable-uploads/' . preg_quote($this->getPrincipalName(), '#') . '/[A-Za-z0-9]{32}$#', $headers[self::LOCATION] ?? '');
			unset($expectedHeaders[self::LOCATION], $headers[self::LOCATION]);
		}

		$this->assertEquals($expectedStatus, $response->getStatus());
		$this->assertEquals($expectedHeaders, $headers);
		$this->assertEquals($expectedBody, $response->getBodyAsString());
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
		$this->assertEquals('no-store', $response->getHeader(self::CACHE_CONTROL));
	}

	private function assertNotExists(string $token): void {
		$this->assertEquals(Http::STATUS_NOT_FOUND, $this->check($token)->getStatus());
		$this->assertNull(Server::get(ResumableUploadMapper::class)->findByToken($this->user, $this->share?->getToken(), $token));
	}

	private function assertFile(string $expectedContent, string $name = 'test.txt'): File {
		$file = $this->userFolder->get($name);
		$this->assertInstanceOf(File::class, $file);
		$this->assertEquals($expectedContent, $file->getContent());
		$this->assertEquals(strlen($expectedContent), $file->getSize());
		return $file;
	}

	/**
	 * Part files on the storage, which are not part of the file cache.
	 *
	 * @return list<string>
	 */
	private function getPartFiles(): array {
		$handle = $this->userFolder->getStorage()->opendir($this->userFolder->getInternalPath());
		$this->assertNotFalse($handle);
		$names = [];
		while (($name = readdir($handle)) !== false) {
			if (str_ends_with($name, '.part')) {
				$names[] = $name;
			}
		}

		closedir($handle);
		return $names;
	}

	private function assertNoPartFiles(): void {
		$this->assertEquals([], $this->getPartFiles());
	}

	public function testCreateComplete(): void {
		$response = $this->create([self::COMPLETE => self::TRUE, self::LENGTH => '3', self::CONTENT_LENGTH => '3'], 'abc');
		$this->assertResponse($response, Http::STATUS_CREATED, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::TRUE,
			self::OFFSET => '3',
		]);

		$file = $this->assertFile('abc');
		$this->assertEquals('"' . $file->getEtag() . '"', $response->getHeader('ETag'));
		$this->assertEquals($file->getEtag(), trim((string)$response->getHeader('OC-ETag'), '"'));
		$this->assertNotNull($response->getHeader('OC-FileId'));
	}

	public function testCreateCompleteLengthFromContentLength(): void {
		$response = $this->create([self::COMPLETE => self::TRUE, self::CONTENT_LENGTH => '3'], 'abc');
		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());
		$this->assertFile('abc');
	}

	public function testCreateEmptyComplete(): void {
		$response = $this->create([self::COMPLETE => self::TRUE, self::CONTENT_LENGTH => '0']);
		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());
		$this->assertFile('');
	}

	public function testCreateCompleteOverwrites(): void {
		$this->userFolder->newFile('test.txt', 'old content');

		$response = $this->create([self::COMPLETE => self::TRUE, self::CONTENT_LENGTH => '3'], 'abc');
		$this->assertEquals(Http::STATUS_NO_CONTENT, $response->getStatus());
		$this->assertFile('abc');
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

		$parts = explode('/', (string)$response->getHeader(self::LOCATION));
		$this->assertState(end($parts), [self::COMPLETE => self::FALSE, self::OFFSET => '0']);
		$this->assertCount(1, $this->getPartFiles());
		$this->assertEquals([], $this->userFolder->getDirectoryListing());
	}

	public function testCreateIncompleteRecordsLength(): void {
		$token = $this->createIncomplete('abc', 9);
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::LENGTH => '9']);
		$this->assertFalse($this->userFolder->nodeExists('test.txt'));
	}

	public function testCreateStructuredFieldParameters(): void {
		$response = $this->create([self::COMPLETE => ' ?1;foo=bar', self::LENGTH => '3;baz', self::CONTENT_LENGTH => '3'], 'abc');
		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());
		$this->assertEquals(self::TRUE, $response->getHeader(self::COMPLETE));
	}

	public function testCreateCompleteWithoutLength(): void {
		$response = $this->create([self::COMPLETE => self::TRUE], 'abc');
		$this->assertResponse($response, Http::STATUS_LENGTH_REQUIRED, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '0',
		]);
		$this->assertNoPartFiles();
	}

	/**
	 * @return array<string, array{array<string, string>}>
	 */
	public static function dataCreateInconsistentLength(): array {
		return [
			'length and content length differ' => [[self::COMPLETE => self::TRUE, self::LENGTH => '4', self::CONTENT_LENGTH => '3']],
			'content length exceeds length' => [[self::COMPLETE => self::FALSE, self::LENGTH => '2', self::CONTENT_LENGTH => '3']],
			'content exceeds length' => [[self::COMPLETE => self::FALSE, self::LENGTH => '2']],
		];
	}

	/**
	 * @param array<string, string> $headers
	 */
	#[DataProvider('dataCreateInconsistentLength')]
	public function testCreateInconsistentLength(array $headers): void {
		$response = $this->create($headers, 'abc');
		$this->assertResponse($response, Http::STATUS_BAD_REQUEST, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '0',
			self::CONTENT_TYPE => self::PROBLEM,
		], self::INCONSISTENT_LENGTH_BODY);
		$this->assertNoPartFiles();
	}

	public function testCreateInterrupted(): void {
		$response = $this->create([self::COMPLETE => self::TRUE, self::CONTENT_LENGTH => '10'], 'abc');
		$this->assertResponse($response, Http::STATUS_BAD_REQUEST, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '3',
		]);
		$this->assertNoPartFiles();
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
		$this->assertFalse($this->userFolder->nodeExists('test.txt'));
	}

	public function testCreateInvalidFilename(): void {
		$response = $this->create([self::COMPLETE => self::FALSE], 'abc', '.htaccess');
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertNoPartFiles();
	}

	public function testCreateMissingParent(): void {
		$response = $this->create([self::COMPLETE => self::FALSE], 'abc', 'missing/test.txt');
		$this->assertEquals(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertNull($response->getHeader(self::LOCATION));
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
	 * Without a supported interop version the request is a regular upload.
	 *
	 * @param array<string, string> $headers
	 */
	#[DataProvider('dataUnsupportedInteropVersion')]
	public function testCreateUnsupportedInteropVersion(array $headers): void {
		$response = $this->request('PUT', 'files/' . $this->user . '/test.txt', [...$headers, self::COMPLETE => self::FALSE], 'abc');
		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());
		$this->assertNull($response->getHeader(self::LOCATION));
		$this->assertFile('abc');
	}

	/**
	 * @param array<string, string> $headers
	 */
	#[DataProvider('dataUnsupportedInteropVersion')]
	public function testUnsupportedInteropVersion(array $headers): void {
		$token = $this->createIncomplete('abc');

		$expectedHeaders = [self::INTEROP => self::VERSION];
		$response = $this->request('PATCH', $this->getResourcePath($token), [...$headers, self::COMPLETE => self::FALSE, self::OFFSET => '3', self::CONTENT_TYPE => self::PARTIAL_UPLOAD], 'def');
		$this->assertResponse($response, Http::STATUS_NOT_IMPLEMENTED, $expectedHeaders);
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
		$this->assertFalse($this->userFolder->nodeExists('test.txt'));

		$this->assertResponse($this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '5', self::CONTENT_LENGTH => '1'], 'f'), Http::STATUS_CREATED, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::TRUE,
			self::OFFSET => '6',
		]);
		$this->assertFile('abcdef');
		$this->assertNotExists($token);
		$this->assertNoPartFiles();
	}

	public function testAppendOverwrites(): void {
		$token = $this->createIncomplete('abc', 6);
		$this->userFolder->newFile('test.txt', 'old content');

		$response = $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '3'], 'def');
		$this->assertEquals(Http::STATUS_NO_CONTENT, $response->getStatus());
		$this->assertFile('abcdef');
	}

	public function testAppendCompleteSetsMetadata(): void {
		$token = $this->createIncomplete('abc', 3);

		$response = $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '0', 'X-OC-MTime' => '1700000000', 'X-OC-CTime' => '1600000000']);
		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());
		$file = $this->assertFile('abc');
		$this->assertEquals(1_700_000_000, $file->getMTime());
		$this->assertEquals(1_600_000_000, $file->getCreationTime());
		$this->assertEquals('text/plain', $file->getMimetype());
	}

	public function testAppendRecordsLength(): void {
		$token = $this->createIncomplete('abc');

		$response = $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::LENGTH => '9'], 'def');
		$this->assertEquals(Http::STATUS_NO_CONTENT, $response->getStatus());
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '6', self::LENGTH => '9']);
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
		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());
		$this->assertFile('abcdefghi');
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
		$this->assertEquals(self::INCONSISTENT_LENGTH_BODY, $response->getBodyAsString());
	}

	public function testAppendCompleteBeforeLength(): void {
		$token = $this->createIncomplete('abc', 9);

		$response = $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '3'], 'def');
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertEquals(self::INCONSISTENT_LENGTH_BODY, $response->getBodyAsString());
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::LENGTH => '9']);
	}

	/**
	 * @return array<string, array{array<string, string>}>
	 */
	public static function dataAppendExceedsLength(): array {
		return [
			'with content length' => [[self::CONTENT_LENGTH => '3']],
			'without content length' => [[]],
		];
	}

	/**
	 * @param array<string, string> $headers
	 */
	#[DataProvider('dataAppendExceedsLength')]
	public function testAppendExceedsLengthDeactivates(array $headers): void {
		$token = $this->createIncomplete('abc', 5);

		$response = $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', ...$headers], 'def');
		$this->assertEquals(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertEquals(self::INCONSISTENT_LENGTH_BODY, $response->getBodyAsString());
		$this->assertNotExists($token);
		$this->assertNoPartFiles();
	}

	public function testAppendMismatchingOffset(): void {
		$token = $this->createIncomplete('abc');

		$response = $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '2'], 'def');
		$this->assertResponse($response, Http::STATUS_CONFLICT, [
			self::INTEROP => self::VERSION,
			self::COMPLETE => self::FALSE,
			self::OFFSET => '3',
			self::CONTENT_TYPE => self::PROBLEM,
		], '{"type":"https://iana.org/assignments/http-problem-types#mismatching-upload-offset","title":"offset from request does not match offset of resource","expected-offset":3,"provided-offset":2}');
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
		$this->assertEquals(self::FALSE, $response->getHeader(self::COMPLETE));
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3']);
	}

	public function testAppendLocked(): void {
		$token = $this->createIncomplete('abc');

		$lockingProvider = Server::get(ILockingProvider::class);
		$lockingProvider->acquireLock('resumable-upload/' . $token, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			$response = $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3'], 'def');
			$this->assertEquals(Http::STATUS_CONFLICT, $response->getStatus());
			$this->assertEquals(Http::STATUS_CONFLICT, $this->delete($token)->getStatus());
		} finally {
			$lockingProvider->releaseLock('resumable-upload/' . $token, ILockingProvider::LOCK_EXCLUSIVE);
		}

		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3']);
	}

	/**
	 * Sets the quota of the user, the filesystem is set up again to apply it.
	 */
	private function setQuota(string $quota): void {
		$user = Server::get(IUserManager::class)->get($this->user);
		$this->assertNotNull($user);
		$user->setQuota($quota);

		Server::get(ISetupManager::class)->tearDown();
		$this->userFolder = Server::get(IRootFolder::class)->getUserFolder($this->user);
	}

	public function testAppendInsufficientStorage(): void {
		$this->setQuota('5 B');

		$token = $this->createIncomplete('abc');
		$response = $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::CONTENT_LENGTH => '3'], 'def');
		$this->assertEquals(Http::STATUS_INSUFFICIENT_STORAGE, $response->getStatus());
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3']);

		$response = $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3'], 'def');
		$this->assertEquals(Http::STATUS_INSUFFICIENT_STORAGE, $response->getStatus());
		$this->assertNotExists($token);
	}

	public function testCreateInsufficientStorage(): void {
		$this->setQuota('5 B');

		$response = $this->create([self::COMPLETE => self::FALSE, self::LENGTH => '6'], 'abc');
		$this->assertEquals(Http::STATUS_INSUFFICIENT_STORAGE, $response->getStatus());
		$this->assertNull($response->getHeader(self::LOCATION));
		$this->assertNoPartFiles();
	}

	public function testAppendNonExistent(): void {
		$response = $this->append('404', [self::COMPLETE => self::FALSE, self::OFFSET => '0'], 'abc');
		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testCheckNonExistent(): void {
		$this->assertNotExists('404');
	}

	public function testDelete(): void {
		$token = $this->createIncomplete('abc');

		$this->assertResponse($this->delete($token), Http::STATUS_NO_CONTENT, [self::INTEROP => self::VERSION]);
		$this->assertNotExists($token);
		$this->assertNoPartFiles();
		$this->assertFalse($this->userFolder->nodeExists('test.txt'));
	}

	public function testDeleteNonExistent(): void {
		$this->assertEquals(Http::STATUS_NOT_FOUND, $this->delete('404')->getStatus());
	}

	public function testRemainingLifetime(): void {
		$token = $this->createIncomplete('abc');

		$this->elapsed = 3600;
		$this->assertEquals('max-age=' . (ResumableUploadService::LIFETIME - 3600), $this->check($token)->getHeader(self::LIMIT));
	}

	/**
	 * @return list<array{callable(self, string): Response}>
	 */
	public static function expiredUploadRequests(): array {
		return [
			[fn (self $test, string $token): Response => $test->check($token)],
			[fn (self $test, string $token): Response => $test->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '0'])],
			[fn (self $test, string $token): Response => $test->delete($token)],
		];
	}

	/**
	 * @param callable(self, string): Response $request
	 */
	#[DataProvider('expiredUploadRequests')]
	public function testExpired(callable $request): void {
		$token = $this->createIncomplete('abc', 3);

		$this->elapsed = ResumableUploadService::LIFETIME;
		$this->assertEquals(Http::STATUS_NOT_FOUND, $request($this, $token)->getStatus());
		$this->assertNull(Server::get(ResumableUploadMapper::class)->findByToken($this->user, $this->share?->getToken(), $token));
		$this->assertFalse($this->userFolder->nodeExists('test.txt'));
		$this->assertNoPartFiles();
	}

	/**
	 * Shares the folder "shared" of the user by public link and makes the following requests through it.
	 */
	private function shareFolder(): Folder {
		$folder = $this->userFolder->newFolder('shared');
		$shareManager = Server::get(IShareManager::class);
		$share = $shareManager->newShare();
		$share->setNode($folder)
			->setShareType(IShare::TYPE_LINK)
			->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->user);
		$this->share = $shareManager->createShare($share);
		return $folder;
	}

	public function testPublicShare(): void {
		$folder = $this->shareFolder();

		$token = $this->createIncomplete('abc', 6);
		$upload = Server::get(ResumableUploadMapper::class)->findByToken($this->user, $this->share?->getToken(), $token);
		$this->assertNotNull($upload);
		$this->assertEquals('files/' . $this->getPrincipalName() . '/test.txt', $upload->davPath);
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3', self::LENGTH => '6']);

		$response = $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '3'], 'def');
		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());
		$file = $folder->get('test.txt');
		$this->assertInstanceOf(File::class, $file);
		$this->assertEquals('abcdef', $file->getContent());
		$this->assertNotExists($token);
	}

	public function testPublicShareUploadIsNotReachableByTheUser(): void {
		$this->shareFolder();
		$token = $this->createIncomplete('abc');

		$share = $this->share;
		$this->share = null;
		$this->assertEquals(Http::STATUS_NOT_FOUND, $this->check($token)->getStatus());
		$this->assertEquals(Http::STATUS_NOT_FOUND, $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3'], 'def')->getStatus());
		$this->assertEquals(Http::STATUS_NOT_FOUND, $this->delete($token)->getStatus());

		$this->share = $share;
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3']);
	}

	public function testUserUploadIsNotReachableThroughShare(): void {
		$token = $this->createIncomplete('abc');

		$this->shareFolder();
		$this->assertEquals(Http::STATUS_NOT_FOUND, $this->check($token)->getStatus());
		$this->assertEquals(Http::STATUS_NOT_FOUND, $this->delete($token)->getStatus());

		$this->share = null;
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3']);
	}

	public function testUploadOfOtherUserIsForbidden(): void {
		$token = $this->createIncomplete('abc');

		$otherUser = $this->getUniqueID('resumable-upload-other-');
		$this->createUser($otherUser, '');
		self::loginAsUser($otherUser);
		$this->assertEquals(Http::STATUS_FORBIDDEN, $this->check($token)->getStatus());
		$this->assertEquals(Http::STATUS_FORBIDDEN, $this->append($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3'], 'def')->getStatus());
		$this->assertEquals(Http::STATUS_FORBIDDEN, $this->delete($token)->getStatus());

		self::loginAsUser($this->user);
		$this->assertState($token, [self::COMPLETE => self::FALSE, self::OFFSET => '3']);
	}

	public function testAppendAfterParentWasDeleted(): void {
		$this->userFolder->newFolder('folder');
		$response = $this->create([self::COMPLETE => self::FALSE, self::LENGTH => '3'], '', 'folder/test.txt');
		$this->assertEquals(Http::STATUS_CREATED, $response->getStatus());
		$parts = explode('/', (string)$response->getHeader(self::LOCATION));
		$token = end($parts);

		$this->userFolder->get('folder')->delete();
		$response = $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '0', self::CONTENT_LENGTH => '3'], 'abc');
		$this->assertEquals(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertFalse($this->userFolder->nodeExists('folder/test.txt'));
		$this->assertNull(Server::get(ResumableUploadMapper::class)->findByToken($this->user, null, $token));
	}

	public function testCompleteAfterTargetBecameAFolder(): void {
		$token = $this->createIncomplete('abc', 3);
		$this->userFolder->newFolder('test.txt');

		$response = $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '0']);
		$this->assertEquals(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertInstanceOf(Folder::class, $this->userFolder->get('test.txt'));
	}

	public function testOverwriteKeepsFileId(): void {
		$fileId = $this->userFolder->newFile('test.txt', 'old content')->getId();

		$token = $this->createIncomplete('abc', 3);
		$this->assertEquals(Http::STATUS_NO_CONTENT, $this->append($token, [self::COMPLETE => self::TRUE, self::OFFSET => '3', self::CONTENT_LENGTH => '0'])->getStatus());
		$this->assertEquals($fileId, $this->assertFile('abc')->getId());
	}
}
