<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Stream;

use OC\Files\Stream\SeekableHttpStream;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Test\TestCase;

class SeekableHttpStreamTest extends TestCase {
	private const DATA = 'Lorem ipsum dolor sit amet';

	/** @var ?resource the process of the HTTP server */
	private $server = null;

	#[\Override]
	protected function tearDown(): void {
		if ($this->server !== null) {
			proc_terminate($this->server);
			proc_close($this->server);
		}
		parent::tearDown();
	}

	/**
	 * Start an HTTP server in another process that answers each request with the next of the given raw responses
	 *
	 * @return string the URL of the server
	 */
	private function serve(string ...$responses): string {
		$script = <<<'PHP'
			$server = stream_socket_server('tcp://127.0.0.1:0');
			echo stream_socket_get_name($server, false), "\n";
			foreach (json_decode($argv[1], true) as $response) {
				$connection = stream_socket_accept($server, 10);
				do {
					$line = fgets($connection);
				} while ($line !== false && $line !== "\r\n");
				fwrite($connection, $response);
				fclose($connection);
			}
			PHP;
		$server = proc_open([PHP_BINARY, '-r', $script, '--', json_encode($responses)], [1 => ['pipe', 'w']], $pipes);
		$this->assertIsResource($server);
		$this->server = $server;
		return 'http://' . trim(fgets($pipes[1])) . '/';
	}

	/**
	 * A raw response with the given part of DATA, that sends only the first $sent bytes of it if given
	 */
	private static function partialResponse(int $begin, int $end, string $total, ?int $sent = null, ?string $etag = null): string {
		$content = substr(self::DATA, $begin, $end - $begin + 1);
		return "HTTP/1.1 206 Partial Content\r\n"
			. "Content-Range: bytes $begin-$end/$total\r\n"
			. 'Content-Length: ' . strlen($content) . "\r\n"
			. ($etag === null ? '' : "ETag: $etag\r\n")
			. "Connection: close\r\n\r\n"
			. substr($content, 0, $sent ?? strlen($content));
	}

	/**
	 * @return resource
	 */
	private function open(string $url) {
		$handle = SeekableHttpStream::open(fn (string $range) => fopen($url, 'r', false, stream_context_create([
			'http' => ['header' => 'Range: bytes=' . $range],
		])));
		$this->assertIsResource($handle);
		return $handle;
	}

	/**
	 * Serve a range of DATA as streamed response, like IClient does with the stream option
	 */
	private function respond(string $range, string $etag = ''): IResponse {
		$start = (int)explode('-', $range)[0];
		$body = fopen('php://memory', 'w+');
		fwrite($body, substr(self::DATA, $start));
		rewind($body);

		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn($body);
		$response->method('getHeader')->willReturnMap([
			['Content-Range', 'bytes ' . $start . '-' . (strlen(self::DATA) - 1) . '/' . strlen(self::DATA)],
			['ETag', $etag],
		]);
		return $response;
	}

	public function testReadAndSeekWithResponses(): void {
		$ranges = [];
		$handle = SeekableHttpStream::open(function (string $range) use (&$ranges) {
			$ranges[] = $range;
			return $this->respond($range);
		});

		$this->assertIsResource($handle);
		$this->assertSame('Lorem', fread($handle, 5));

		fseek($handle, 0, SEEK_END);
		$this->assertSame(strlen(self::DATA), ftell($handle));

		fseek($handle, 6);
		$this->assertSame('ipsum', fread($handle, 5));
		$this->assertSame(['0-', '6-'], $ranges);
		fclose($handle);
	}

	public function testFailsWithoutContentRange(): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn(fopen('php://memory', 'r'));
		$response->method('getHeader')->willReturn('');

		$this->assertFalse(@SeekableHttpStream::open(fn () => $response));
	}

	public function testFailsWhenCallbackFails(): void {
		$this->assertFalse(@SeekableHttpStream::open(fn () => false));
	}

	public function testReadsAResponseOfUnknownSize(): void {
		$handle = $this->open($this->serve(self::partialResponse(0, strlen(self::DATA) - 1, '*')));

		$this->assertSame(self::DATA, stream_get_contents($handle));
		$this->assertTrue(feof($handle));
	}

	public function testReadContinuesWithANewRequestWhenTheConnectionEndsBeforeTheEnd(): void {
		$size = (string)strlen(self::DATA);
		$handle = $this->open($this->serve(
			self::partialResponse(0, strlen(self::DATA) - 1, $size, 10),
			self::partialResponse(10, strlen(self::DATA) - 1, $size),
		));

		$this->assertSame(self::DATA, stream_get_contents($handle));
	}

	#[TestWith(['"v1"', '"v2"', '26'])]
	#[TestWith(['W/"v1"', '"v2"', '50'])]
	public function testReadFailsWhenTheFileChangedBeforeTheNewRequest(string $etag, string $newEtag, string $newSize): void {
		$size = (string)strlen(self::DATA);
		$handle = $this->open($this->serve(
			self::partialResponse(0, strlen(self::DATA) - 1, $size, 10, $etag),
			self::partialResponse(10, strlen(self::DATA) - 1, $newSize, null, $newEtag),
		));

		$this->expectExceptionMessage('Failed to reopen the stream at offset 10');
		stream_get_contents($handle);
	}

	public function testReadFailsWhenTheNewRequestEndsBeforeTheEndToo(): void {
		$size = (string)strlen(self::DATA);
		$handle = $this->open($this->serve(
			self::partialResponse(0, strlen(self::DATA) - 1, $size, 10),
			self::partialResponse(10, strlen(self::DATA) - 1, $size, 0),
		));

		$this->expectExceptionMessage('Failed to read the stream at offset 10');
		stream_get_contents($handle);
	}

	/**
	 * Read DATA, seek back to offset 10 and read on, with one response per request that has the given ETag
	 */
	private function readAfterASeekBack(?string ...$etags): string {
		$size = (string)strlen(self::DATA);
		$responses = [self::partialResponse(0, strlen(self::DATA) - 1, $size, null, array_shift($etags))];
		foreach ($etags as $etag) {
			$responses[] = self::partialResponse(10, strlen(self::DATA) - 1, $size, null, $etag);
		}
		$handle = $this->open($this->serve(...$responses));

		$read = stream_get_contents($handle);
		foreach ($etags as $etag) {
			fseek($handle, 10);
			$read .= stream_get_contents($handle);
		}
		return $read;
	}

	#[TestWith(['"v1"', '"v1"'])]
	#[TestWith([null, '"v2"'])]
	#[TestWith(['W/"v1"', '"v2"'])]
	public function testReadAfterASeekContinuesWithTheSameOrAnUncheckedVersion(?string $first, string $second): void {
		$this->assertSame(self::DATA . substr(self::DATA, 10), $this->readAfterASeekBack($first, $second));
	}

	#[TestWith(['"v1"', '"v2"'])]
	#[TestWith(['"v1"', 'W/"v1"'])]
	#[TestWith(['"v1"', null])]
	public function testReadAfterASeekFailsWhenTheFileChanged(string $first, ?string $second): void {
		$this->expectExceptionMessage('Failed to reopen the stream at offset 10');
		$this->readAfterASeekBack($first, $second);
	}

	public function testReadAfterASeekFailsWhenTheFileChangedAfterTheFirstResponseWithAStrongETag(): void {
		$this->expectExceptionMessage('Failed to reopen the stream at offset 10');
		$this->readAfterASeekBack(null, '"v1"', '"v2"');
	}

	public function testReadAfterASeekFailsWhenTheResponseHasAnotherETag(): void {
		$etags = ['"v1"', '"v2"'];
		$handle = SeekableHttpStream::open(function (string $range) use (&$etags) {
			return $this->respond($range, array_shift($etags));
		});
		$this->assertIsResource($handle);
		stream_get_contents($handle);
		fseek($handle, 6);

		$this->expectExceptionMessage('Failed to reopen the stream at offset 6');
		stream_get_contents($handle);
	}

	public function testReadAfterASeekFailsWhenTheSizeChanged(): void {
		$handle = $this->open($this->serve(
			self::partialResponse(0, strlen(self::DATA) - 1, (string)strlen(self::DATA)),
			self::partialResponse(10, strlen(self::DATA) - 1, '50'),
		));
		stream_get_contents($handle);
		fseek($handle, 10);

		$this->expectExceptionMessage('Failed to reopen the stream at offset 10');
		stream_get_contents($handle);
	}
}
