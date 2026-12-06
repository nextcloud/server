<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_External\Lib\Storage;

use Icewind\Streams\CallbackWrapper;
use Icewind\Streams\CountWrapper;
use Icewind\Streams\IteratorDirectory;
use OC\Files\Storage\Common;
use OC\Files\Storage\PolyFill\CopyDirectory;
use OCP\Constants;
use OCP\Files\FileInfo;
use OCP\Files\GenericFileException;
use OCP\Files\IMimeTypeDetector;
use OCP\Files\StorageNotAvailableException;
use OCP\ITempManager;
use OCP\Server;
use Psr\Log\LoggerInterface;

class FTP extends Common {
	use CopyDirectory;

	private $root;
	private $host;
	private $password;
	private $username;
	private $secure;
	private $port;
	private $utf8Mode;

	/** @var FtpConnection|null */
	private $connection;

	public function __construct(array $parameters) {
		if (isset($parameters['host']) && isset($parameters['user']) && isset($parameters['password'])) {
			$this->host = $parameters['host'];
			$this->username = $parameters['user'];
			$this->password = $parameters['password'];
			if (isset($parameters['secure'])) {
				if (is_string($parameters['secure'])) {
					$this->secure = ($parameters['secure'] === 'true');
				} else {
					$this->secure = (bool)$parameters['secure'];
				}
			} else {
				$this->secure = false;
			}
			$this->root = isset($parameters['root']) ? '/' . ltrim($parameters['root']) : '/';
			$parsedPort = $parameters['port'] ?? null;
			$this->port = is_numeric($parsedPort) ? (int)$parsedPort : 21;
			$this->utf8Mode = isset($parameters['utf8']) && $parameters['utf8'];
		} else {
			throw new \Exception('Creating ' . self::class . ' storage failed, required parameters not set');
		}
	}

	public function __destruct() {
		$this->connection = null;
	}

	protected function getConnection(): FtpConnection {
		if (!$this->connection) {
			try {
				$this->connection = new FtpConnection(
					$this->secure,
					$this->host,
					$this->port,
					$this->username,
					$this->password
				);
			} catch (\Exception $e) {
				throw new StorageNotAvailableException('Failed to create ftp connection', 0, $e);
			}
			if ($this->utf8Mode) {
				if (!$this->connection->setUtf8Mode()) {
					throw new StorageNotAvailableException('Could not set UTF-8 mode');
				}
			}
		}

		return $this->connection;
	}

	#[\Override]
	public function getId(): string {
		return 'ftp::' . $this->username . '@' . $this->host . '/' . $this->root;
	}

	protected function buildPath(string $path): string {
		return rtrim($this->root . '/' . $path, '/');
	}

	public static function checkDependencies(): array|bool {
		if (function_exists('ftp_login')) {
			return true;
		} else {
			return ['ftp'];
		}
	}

	#[\Override]
	public function filemtime(string $path): int|false {
		$remotePath = $this->buildPath($path);
		$result = $this->getConnection()->mdtm($remotePath);

		if ($result === -1) {
			if ($this->is_dir($path)) {
				$time = $this->getConnection()->mlstModificationTime($remotePath);
				if ($time !== null) {
					return $time;
				}
				$list = $this->getConnection()->mlsd($remotePath);
				if (!$list) {
					Server::get(LoggerInterface::class)->warning("Unable to get last modified date for ftp folder ($path), failed to list folder contents");
					return time();
				}
				$currentDir = current(array_filter($list, function ($item) {
					return $item['type'] === 'cdir';
				}));
				if ($currentDir) {
					return $this->modificationTime($currentDir) ?? time();
				} else {
					Server::get(LoggerInterface::class)->warning("Unable to get last modified date for ftp folder ($path), folder contents doesn't include current folder");
					return time();
				}
			} else {
				return false;
			}
		} else {
			return $result;
		}
	}

	#[\Override]
	public function filesize(string $path): false|int|float {
		$result = $this->getConnection()->size($this->buildPath($path));
		if ($result === -1) {
			return false;
		} else {
			return $result;
		}
	}

	#[\Override]
	public function rmdir(string $path): bool {
		if ($this->is_dir($path)) {
			$result = $this->getConnection()->rmdir($this->buildPath($path));
			// recursive rmdir support depends on the ftp server
			if ($result) {
				return $result;
			} else {
				return $this->recursiveRmDir($path);
			}
		} elseif ($this->is_file($path)) {
			return $this->unlink($path);
		} else {
			return false;
		}
	}

	private function recursiveRmDir(string $path): bool {
		$contents = $this->getDirectoryContent($path);
		$result = true;
		foreach ($contents as $content) {
			if ($content['mimetype'] === FileInfo::MIMETYPE_FOLDER) {
				$result = $result && $this->recursiveRmDir($path . '/' . $content['name']);
			} else {
				$result = $result && $this->getConnection()->delete($this->buildPath($path . '/' . $content['name']));
			}
		}
		$result = $result && $this->getConnection()->rmdir($this->buildPath($path));

		return $result;
	}

	#[\Override]
	public function test(): bool {
		try {
			return $this->getConnection()->systype() !== false;
		} catch (\Exception $e) {
			return false;
		}
	}

	#[\Override]
	public function stat(string $path): array|false {
		if (!$this->file_exists($path)) {
			return false;
		}
		return [
			'mtime' => $this->filemtime($path),
			'size' => $this->filesize($path),
		];
	}

	#[\Override]
	public function file_exists(string $path): bool {
		if ($path === '' || $path === '.' || $path === '/') {
			return true;
		}
		return $this->filetype($path) !== false;
	}

	#[\Override]
	public function unlink(string $path): bool {
		switch ($this->filetype($path)) {
			case 'dir':
				return $this->rmdir($path);
			case 'file':
				return $this->getConnection()->delete($this->buildPath($path));
			default:
				return false;
		}
	}

	#[\Override]
	public function opendir(string $path) {
		$remotePath = $this->buildPath($path);
		if (!$this->secure) {
			$names = $this->getConnection()->nlist($remotePath);
			if ($names !== false) {
				return IteratorDirectory::wrap($names);
			}
		}

		$entries = $this->readDirectoryMetadata($remotePath);
		if ($entries === false) {
			if ($this->secure) {
				// Older servers may only offer a usable names-only listing.
				$this->connection = null;
				$names = $this->getConnection()->nlist($remotePath);
				if ($names !== false) {
					return IteratorDirectory::wrap($names);
				}
			}
			throw new StorageNotAvailableException('Could not list FTP directory');
		}
		$names = [];
		foreach ($entries as $entry) {
			if ($entry['type'] !== 'cdir' && $entry['type'] !== 'pdir') {
				$names[] = $entry['name'];
			}
		}
		return IteratorDirectory::wrap($names);
	}

	private function readDirectoryMetadata(string $remotePath): array|false {
		$entries = $this->getConnection()->mlsd($remotePath);
		if ($entries === false && $this->secure) {
			// A failed TLS data transfer can leave unread replies on the control connection.
			$this->connection = null;
			$entries = $this->getConnection()->mlsd($remotePath);
		}
		return $entries;
	}

	private function modificationTime(array $entry): ?int {
		// RFC 3659 makes the Modify fact optional and allows fractional seconds.
		[$modify] = explode('.', $entry['modify'] ?? '', 2);
		$time = \DateTime::createFromFormat('YmdHis', $modify);
		return $time === false ? null : $time->getTimestamp();
	}

	#[\Override]
	public function mkdir(string $path): bool {
		if ($this->is_dir($path)) {
			return false;
		}
		return $this->getConnection()->mkdir($this->buildPath($path)) !== false;
	}

	#[\Override]
	public function is_dir(string $path): bool {
		if ($path === '') {
			return true;
		}
		if ($this->getConnection()->chdir($this->buildPath($path)) === true) {
			$this->getConnection()->chdir('/');
			return true;
		} else {
			return false;
		}
	}

	#[\Override]
	public function is_file(string $path): bool {
		return $this->filesize($path) !== false;
	}

	#[\Override]
	public function filetype(string $path): string|false {
		if ($this->is_dir($path)) {
			return 'dir';
		} elseif ($this->is_file($path)) {
			return 'file';
		} else {
			return false;
		}
	}

	#[\Override]
	public function fopen(string $path, string $mode) {
		$useExisting = true;
		switch ($mode) {
			case 'r':
			case 'rb':
				return $this->readStream($path);
			case 'w':
			case 'w+':
			case 'wb':
			case 'wb+':
				$useExisting = false;
				// no break
			case 'a':
			case 'ab':
			case 'r+':
			case 'a+':
			case 'x':
			case 'x+':
			case 'c':
			case 'c+':
				//emulate these
				if ($useExisting && $this->file_exists($path)) {
					if (!$this->isUpdatable($path)) {
						return false;
					}
					$tmpFile = $this->getCachedFile($path);
				} else {
					if (!$this->isCreatable(dirname($path))) {
						return false;
					}
					$tmpFile = Server::get(ITempManager::class)->getTemporaryFile();
				}
				$source = fopen($tmpFile, $mode);
				return CallbackWrapper::wrap($source, null, null, function () use ($tmpFile, $path): void {
					try {
						$this->writeStream($path, fopen($tmpFile, 'r'));
					} finally {
						unlink($tmpFile);
					}
				});
		}
		return false;
	}

	#[\Override]
	public function writeStream(string $path, $stream, ?int $size = null): int {
		$bytes = 0;
		$stream = CountWrapper::wrap($stream, static function (int $written) use (&$bytes): void {
			$bytes = $written;
		});
		try {
			$success = $this->getConnection()->fput($this->buildPath($path), $stream);
		} finally {
			fclose($stream);
		}
		if (!$success || ($size !== null && $bytes !== $size)) {
			throw new GenericFileException('Could not complete the FTP file transfer');
		}
		return $bytes;
	}

	public function readStream(string $path) {
		$stream = fopen('php://temp', 'w+');
		$result = $this->getConnection()->fget($stream, $this->buildPath($path));
		rewind($stream);

		if (!$result) {
			fclose($stream);
			return false;
		}
		return $stream;
	}

	#[\Override]
	public function touch(string $path, ?int $mtime = null): bool {
		if ($this->file_exists($path)) {
			return false;
		} else {
			$this->file_put_contents($path, '');
			return true;
		}
	}

	#[\Override]
	public function rename(string $source, string $target): bool {
		return $this->getConnection()->rename($this->buildPath($source), $this->buildPath($target));
	}

	#[\Override]
	public function getDirectoryContent(string $directory): \Traversable {
		$files = $this->readDirectoryMetadata($this->buildPath($directory));
		if ($files === false) {
			throw new StorageNotAvailableException('Could not list FTP directory');
		}
		$mimeTypeDetector = Server::get(IMimeTypeDetector::class);

		foreach ($files as $file) {
			$name = $file['name'];
			if ($file['type'] === 'cdir' || $file['type'] === 'pdir') {
				continue;
			}
			$permissions = Constants::PERMISSION_ALL - Constants::PERMISSION_CREATE;
			$isDir = $file['type'] === 'dir';
			if ($isDir) {
				$permissions += Constants::PERMISSION_CREATE;
			}

			$data = [];
			$data['mimetype'] = $isDir ? FileInfo::MIMETYPE_FOLDER : $mimeTypeDetector->detectPath($name);

			$data['mtime'] = $this->modificationTime($file) ?? time();
			if ($isDir) {
				$data['size'] = -1; //unknown
			} elseif (isset($file['size'])) {
				$data['size'] = $file['size'];
			} else {
				$data['size'] = $this->filesize($directory . '/' . $name);
			}
			$data['etag'] = uniqid();
			$data['storage_mtime'] = $data['mtime'];
			$data['permissions'] = $permissions;
			$data['name'] = $name;

			yield $data;
		}
	}
}
