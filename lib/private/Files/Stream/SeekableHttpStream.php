<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Files\Stream;

use Icewind\Streams\File;
use Icewind\Streams\Wrapper;
use OCP\Http\Client\IResponse;

/**
 * A stream wrapper that uses http range requests to provide a seekable stream for http reading
 */
class SeekableHttpStream implements File {
	private const string PROTOCOL = 'httpseek';

	/**
	 * Registers the stream wrapper using the `httpseek://` url scheme
	 * $return void
	 */
	private static function registerIfNeeded() {
		if (!in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
			stream_wrapper_register(
				self::PROTOCOL,
				self::class
			);
		}
	}

	/**
	 * Open a readonly-seekable http stream
	 *
	 * The provided callback will be called with byte range and should return an http stream opened by the http:// wrapper
	 * or a streamed response for the requested range
	 *
	 * @param callable $callback
	 * @return false|resource
	 */
	public static function open(callable $callback) {
		$context = stream_context_create([
			SeekableHttpStream::PROTOCOL => [
				'callback' => $callback
			],
		]);

		SeekableHttpStream::registerIfNeeded();
		return fopen(SeekableHttpStream::PROTOCOL . '://', 'r', false, $context);
	}

	/** @var resource */
	public $context;

	/** @var callable */
	private $openCallback;

	/** @var ?resource|closed-resource */
	private $current;
	/** @var int $offset offset of the current chunk */
	private int $offset = 0;
	/** @var ?int $length size of the full stream as the current response reports it, null if unknown */
	private ?int $length = null;
	/** @var ?int $totalSize size of the full stream, null if unknown */
	private ?int $totalSize = 0;
	/** @var ?string $etag strong ETag of the first response that had one, which every later response must have too */
	private ?string $etag = null;

	/**
	 * @psalm-assert-if-true resource $this->current
	 */
	private function reconnect(int $start): bool {
		$range = $start . '-';
		if ($this->hasOpenStream()) {
			fclose($this->current);
		}

		$result = ($this->openCallback)($range);

		if ($result instanceof IResponse) {
			$stream = $result->getBody();
			$content = $result->getHeader('Content-Range');
			$etag = $result->getHeader('ETag');
		} else {
			$stream = $result;
			$headers = is_resource($stream) ? $this->getHeadersFromWrapperData($stream) : [];
			$content = $headers['content-range'] ?? '';
			$etag = $headers['etag'] ?? '';
		}

		if (!is_resource($stream) || $content === '') {
			$this->current = null;
			return false;
		}
		$this->current = $stream;

		$range = trim(explode(' ', $content)[1]);
		$begin = intval(explode('-', $range)[0]);
		$total = explode('/', $range)[1];
		$length = $total === '*' ? null : intval($total);

		if ($begin !== $start) {
			$this->current = null;
			return false;
		}

		// A weak ETag, which starts with W/, doesn't tell whether the bytes are the same
		$etag = str_starts_with($etag, '"') ? $etag : null;
		// A response without the strong ETag of an earlier one or with another size is of a changed file, whose bytes
		// can't be combined with what was read before
		if (($this->etag !== null && $etag !== $this->etag)
			|| ($this->length !== null && $length !== null && $length !== $this->length)) {
			fclose($this->current);
			$this->current = null;
			return false;
		}
		$this->etag ??= $etag;

		$this->offset = $begin;
		$this->length = $length;
		if ($start === 0) {
			$this->totalSize = $length;
		}

		return true;
	}

	/**
	 * Get the headers from the response head of a stream opened by the http:// wrapper.
	 *
	 * @param resource $stream
	 * @return array<string, string> the headers by lower case name
	 */
	private function getHeadersFromWrapperData($stream): array {
		$responseHead = stream_get_meta_data($stream)['wrapper_data'];

		while ($responseHead instanceof Wrapper) {
			$wrapperOptions = stream_context_get_options($responseHead->context);
			foreach ($wrapperOptions as $options) {
				if (isset($options['source']) && is_resource($options['source'])) {
					$responseHead = stream_get_meta_data($options['source'])['wrapper_data'];
					continue 2;
				}
			}
			throw new \Exception('Failed to get source stream from stream wrapper of ' . get_class($responseHead));
		}

		$headers = [];
		foreach ($responseHead ?? [] as $line) {
			$parts = explode(':', $line, 2);
			if (count($parts) === 2) {
				$headers[strtolower(trim($parts[0]))] = trim($parts[1]);
			}
		}
		return $headers;
	}

	/**
	 * @return resource
	 * @throws \Exception if the stream can't be reopened at the current offset
	 */
	private function getCurrent() {
		if ($this->hasOpenStream() || $this->reconnect($this->offset)) {
			return $this->current;
		}
		throw new \Exception('Failed to reopen the stream at offset ' . $this->offset);
	}

	/**
	 * @param resource $current
	 * @throws \Exception if the read fails
	 */
	private function readFrom($current, int $count): string {
		$ret = fread($current, $count);
		// With a known size, stream_read() stops at the end, before which a blocking read only returns nothing if the
		// connection failed
		if ($ret === false || ($ret === '' && $this->totalSize !== null)) {
			throw new \Exception('Failed to read the stream at offset ' . $this->offset);
		}
		return $ret;
	}

	/**
	 * @return bool
	 * @psalm-assert-if-true resource $this->current
	 */
	private function hasOpenStream(): bool {
		return is_resource($this->current);
	}

	#[\Override]
	public function stream_open($path, $mode, $options, &$opened_path) {
		$options = stream_context_get_options($this->context)[self::PROTOCOL];
		$this->openCallback = $options['callback'];

		return $this->reconnect(0);
	}

	#[\Override]
	public function stream_read($count) {
		if ($this->totalSize !== null && $this->offset >= $this->totalSize) {
			return '';
		}
		$current = $this->getCurrent();
		try {
			$ret = $this->readFrom($current, $count);
		} catch (\Exception) {
			// A server closes a connection that stays idle longer than its send timeout, for example while the reader
			// uploads what it read before, so the read continues with a new request at the offset
			fclose($current);
			$this->current = null;
			$ret = $this->readFrom($this->getCurrent(), $count);
		}
		$this->offset += strlen($ret);
		return $ret;
	}

	#[\Override]
	public function stream_seek($offset, $whence = SEEK_SET) {
		switch ($whence) {
			case SEEK_SET:
				if ($offset === $this->offset) {
					return true;
				} else {
					$this->offset = $offset;
				}
				break;
			case SEEK_CUR:
				if ($offset === 0) {
					return true;
				} else {
					$this->offset += $offset;
				}
				break;
			case SEEK_END:
				if ($this->length === null || $this->length === 0) {
					return false;
				} elseif ($this->length + $offset === $this->offset) {
					return true;
				} else {
					$this->offset = $this->length + $offset;
				}
				break;
		}

		if ($this->hasOpenStream()) {
			fclose($this->current);
		}
		$this->current = null;
		return true;
	}

	#[\Override]
	public function stream_tell() {
		return $this->offset;
	}

	#[\Override]
	public function stream_stat() {
		return $this->totalSize === null ? false : ['size' => $this->totalSize];
	}

	#[\Override]
	public function stream_eof() {
		if ($this->totalSize !== null) {
			return $this->offset >= $this->totalSize;
		}
		return $this->hasOpenStream() && feof($this->current);
	}

	#[\Override]
	public function stream_close() {
		if ($this->hasOpenStream()) {
			fclose($this->current);
		}
		$this->current = null;
	}

	#[\Override]
	public function stream_write($data) {
		return false;
	}

	#[\Override]
	public function stream_set_option($option, $arg1, $arg2) {
		return false;
	}

	#[\Override]
	public function stream_truncate($size) {
		return false;
	}

	#[\Override]
	public function stream_lock($operation) {
		return false;
	}

	#[\Override]
	public function stream_flush() {
		return; //noop because readonly stream
	}
}
