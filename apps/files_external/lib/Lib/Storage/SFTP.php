<?php

/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_External\Lib\Storage;

use Icewind\Streams\CallbackWrapper;
use Icewind\Streams\CountWrapper;
use Icewind\Streams\IteratorDirectory;
use Icewind\Streams\RetryWrapper;
use OC\Files\Storage\Common;
use OC\Files\View;
use OCP\Cache\CappedMemoryCache;
use OCP\Constants;
use OCP\Files\FileInfo;
use OCP\Files\IMimeTypeDetector;
use OCP\IUserSession;
use OCP\Server;
use phpseclib3\Net\SFTP as SFTPClient;
use phpseclib3\Net\SFTP\Stream;
use Psr\Log\LoggerInterface;

/**
 * Uses phpseclib's Net\SFTP class and the Net\SFTP\Stream stream wrapper to
 * provide access to SFTP servers.
 */
class SFTP extends Common {
	private $host;
	private $user;
	private $root;
	private $port = 22;

	private $auth = [];

	/**
	 * @var \phpseclib3\Net\SFTP
	 */
	protected $client;
	private CappedMemoryCache $knownMTimes;

	private IMimeTypeDetector $mimeTypeDetector;

	public const COPY_CHUNK_SIZE = 8 * 1024 * 1024;

	/**
	 * @param string $host protocol://server:port
	 * @return array [$server, $port]
	 */
	private function splitHost(string $host): array {
		$input = $host;
		if (!str_contains($host, '://')) {
			// add a protocol to fix parse_url behavior with ipv6
			$host = 'http://' . $host;
		}

		$parsed = parse_url($host);
		if (is_array($parsed) && isset($parsed['port'])) {
			return [$parsed['host'], $parsed['port']];
		} elseif (is_array($parsed)) {
			return [$parsed['host'], 22];
		} else {
			return [$input, 22];
		}
	}

	public function __construct(array $parameters) {
		if (!isset($parameters['host'])) {
			throw new \InvalidArgumentException('Invalid configuration, no host provided');
		}
		if (!isset($parameters['user'])) {
			throw new \InvalidArgumentException('Invalid configuration, no user provided');
		}

		// Register sftp://
		Stream::register();

		$parsedHost = $this->splitHost($parameters['host']);
		$this->host = $parsedHost[0];

		// Handle empty port parameter to allow host-defined ports
		// and ensure strictly numeric ports
		$parsedPort = $parameters['port'] ?? null;
		$this->port = (int)(is_numeric($parsedPort) ? $parsedPort : $parsedHost[1]);

		if (!isset($parameters['user'])) {
			throw new \UnexpectedValueException('no authentication parameters specified');
		}
		$this->user = $parameters['user'];

		if (isset($parameters['public_key_auth'])) {
			$this->auth[] = $parameters['public_key_auth'];
		}
		if (isset($parameters['password']) && $parameters['password'] !== '') {
			$this->auth[] = $parameters['password'];
		}

		if ($this->auth === []) {
			throw new \UnexpectedValueException('no authentication parameters specified');
		}

		$this->root
			= isset($parameters['root']) ? $this->cleanPath($parameters['root']) : '/';

		$this->root = '/' . ltrim($this->root, '/');
		$this->root = rtrim($this->root, '/') . '/';

		$this->knownMTimes = new CappedMemoryCache();

		$this->mimeTypeDetector = Server::get(IMimeTypeDetector::class);
	}

	/**
	 * Returns the connection.
	 *
	 * @return \phpseclib3\Net\SFTP connected client instance
	 * @throws \Exception when the connection failed
	 */
	public function getConnection(): \phpseclib3\Net\SFTP {
		if ($this->client !== null && $this->client->isConnected() && $this->client->isAuthenticated()) {
			return $this->client;
		}

		$hostKeys = $this->readHostKeys();
		$connection = new \phpseclib3\Net\SFTP($this->host, $this->port);

		// The SSH Host Key MUST be verified before login().
		$currentHostKey = $connection->getServerPublicHostKey();
		if (array_key_exists($this->host, $hostKeys)) {
			if ($hostKeys[$this->host] !== $currentHostKey) {
				throw new \Exception('Host public key does not match known key');
			}
		} else {
			$hostKeys[$this->host] = $currentHostKey;
			$this->writeHostKeys($hostKeys);
		}

		$login = false;
		foreach ($this->auth as $auth) {
			$login = $connection->login($this->user, $auth);
			if ($login === true) {
				break;
			}
		}

		if ($login === false) {
			throw new \Exception('Login failed');
		}
		if ($connection->pwd() === false) {
			throw new \Exception('Failed to initialize the SFTP session');
		}
		return $this->client = $connection;
	}

	#[\Override]
	public function test(): bool {
		if (
			!isset($this->host)
			|| !isset($this->user)
		) {
			return false;
		}
		return $this->getConnection()->nlist() !== false;
	}

	#[\Override]
	public function getId(): string {
		$id = 'sftp::' . $this->user . '@' . $this->host;
		if ($this->port !== 22) {
			$id .= ':' . $this->port;
		}
		// note: this will double the root slash,
		// we should not change it to keep compatible with
		// old storage ids
		$id .= '/' . $this->root;
		return $id;
	}

	public function getHost(): string {
		return $this->host;
	}

	public function getRoot(): string {
		return $this->root;
	}

	public function getUser(): string {
		return $this->user;
	}

	private function absPath(string $path): string {
		return $this->root . trim($this->cleanPath(preg_replace('#/+#', '/', $path)), '/');
	}

	private function hostKeysPath(): string|false {
		try {
			$userId = Server::get(IUserSession::class)->getUser()?->getUID() ?? false;
			;
			if ($userId === false) {
				return false;
			}

			$view = new View('/' . $userId . '/files_external');

			return $view->getLocalFile('ssh_hostKeys');
		} catch (\Exception $e) {
		}
		return false;
	}

	protected function writeHostKeys(array $keys): bool {
		try {
			$keyPath = $this->hostKeysPath();
			if ($keyPath && file_exists($keyPath)) {
				$fp = fopen($keyPath, 'w');
				foreach ($keys as $host => $key) {
					fwrite($fp, $host . '::' . $key . "\n");
				}
				fclose($fp);
				return true;
			}
		} catch (\Exception $e) {
		}
		return false;
	}

	protected function readHostKeys(): array {
		try {
			$keyPath = $this->hostKeysPath();
			if (file_exists($keyPath)) {
				$hosts = [];
				$keys = [];
				$lines = file($keyPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
				if ($lines) {
					foreach ($lines as $line) {
						$hostKeyArray = explode('::', $line, 2);
						if (count($hostKeyArray) === 2) {
							$hosts[] = $hostKeyArray[0];
							$keys[] = $hostKeyArray[1];
						}
					}
					return array_combine($hosts, $keys);
				}
			}
		} catch (\Exception $e) {
		}
		return [];
	}

	#[\Override]
	public function mkdir(string $path): bool {
		try {
			return $this->getConnection()->mkdir($this->absPath($path));
		} catch (\Exception $e) {
			return false;
		}
	}

	#[\Override]
	public function rmdir(string $path): bool {
		try {
			$result = $this->getConnection()->delete($this->absPath($path), true);
			// workaround: stray stat cache entry when deleting empty folders
			// see https://github.com/phpseclib/phpseclib/issues/706
			$this->getConnection()->clearStatCache();
			return $result;
		} catch (\Exception $e) {
			return false;
		}
	}

	#[\Override]
	public function opendir(string $path) {
		try {
			$list = $this->getConnection()->nlist($this->absPath($path));
			if ($list === false) {
				return false;
			}

			$id = md5('sftp:' . $path);
			$dirStream = [];
			foreach ($list as $file) {
				if ($file !== '.' && $file !== '..') {
					$dirStream[] = $file;
				}
			}
			return IteratorDirectory::wrap($dirStream);
		} catch (\Exception $e) {
			return false;
		}
	}

	#[\Override]
	public function filetype(string $path): string|false {
		try {
			$stat = $this->getConnection()->stat($this->absPath($path));
			if (!is_array($stat) || !array_key_exists('type', $stat)) {
				return false;
			}
			if ((int)$stat['type'] === NET_SFTP_TYPE_REGULAR) {
				return 'file';
			}

			if ((int)$stat['type'] === NET_SFTP_TYPE_DIRECTORY) {
				return 'dir';
			}
		} catch (\Exception $e) {
		}
		return false;
	}

	#[\Override]
	public function file_exists(string $path): bool {
		try {
			return $this->getConnection()->stat($this->absPath($path)) !== false;
		} catch (\Exception $e) {
			return false;
		}
	}

	#[\Override]
	public function unlink(string $path): bool {
		try {
			return $this->getConnection()->delete($this->absPath($path), true);
		} catch (\Exception $e) {
			return false;
		}
	}

	#[\Override]
	public function fopen(string $path, string $mode) {
		$path = $this->cleanPath($path);
		try {
			$absPath = $this->absPath($path);
			$connection = $this->getConnection();
			switch ($mode) {
				case 'r':
				case 'rb':
					$stat = $this->stat($path);
					if (!$stat) {
						return false;
					}
					SFTPReadStream::register();
					$context = stream_context_create(['sftp' => ['session' => $connection, 'size' => $stat['size']]]);
					$handle = fopen('sftpread://' . trim($absPath, '/'), 'r', false, $context);
					return RetryWrapper::wrap($handle);
				case 'w':
				case 'wb':
					SFTPWriteStream::register();
					// the SFTPWriteStream doesn't go through the "normal" methods so it doesn't clear the stat cache.
					$connection->clearStatCache();
					$context = stream_context_create(['sftp' => ['session' => $connection]]);
					$fh = fopen('sftpwrite://' . trim($absPath, '/'), 'w', false, $context);
					if ($fh) {
						$fh = CallbackWrapper::wrap($fh, null, null, function () use ($path): void {
							$this->touch($path, time());
						});
					}
					return $fh;
				case 'a':
				case 'ab':
				case 'r+':
				case 'w+':
				case 'wb+':
				case 'a+':
				case 'x':
				case 'x+':
				case 'c':
				case 'c+':
					$context = stream_context_create(['sftp' => ['session' => $connection]]);
					$handle = fopen($this->constructUrl($path), $mode, false, $context);
					return RetryWrapper::wrap($handle);
			}
		} catch (\Exception $e) {
		}
		return false;
	}

	#[\Override]
	public function touch(string $path, ?int $mtime = null): bool {

		$result = $this->getConnection()->touch($this->absPath($path), $mtime, $mtime);

		if ($result) {
			$this->getConnection()->clearStatCache();
			if (!is_null($mtime)) {
				$this->knownMTimes->set($path, $mtime);
			}
		}

		return $result;
	}

	/**
	 * @throws \Exception
	 */
	public function getFile(string $path, string $target): void {
		$this->getConnection()->get($path, $target);
	}

	#[\Override]
	public function rename(string $source, string $target): bool {
		$source = $this->absPath($source);
		$target = $this->absPath($target);
		try {
			$connection = $this->getConnection();
			if ($source === $target) {
				return $connection->lstat($source) !== false;
			}
			if ($this->overlappingPaths($source, $target)) {
				return false;
			}
			return $this->publish($connection, $source, $target);
		} catch (\Exception $e) {
			return false;
		}
	}

	private function overlappingPaths(string $source, string $target): bool {
		return str_starts_with($target, rtrim($source, '/') . '/')
			|| str_starts_with($source, rtrim($target, '/') . '/');
	}

	private function makeStagingDirectory(SFTPClient $connection, string $target): string|false {
		$directory = dirname($target) . '/.nc-fileop-' . bin2hex(random_bytes(16)) . '.part';
		return $connection->mkdir($directory, 0700) ? $directory : false;
	}

	/** Publish a complete file or directory without first deleting an existing destination. */
	private function publish(SFTPClient $connection, string $source, string $target, bool $isCopy = false): bool {
		$connection->clearStatCache();
		$targetStat = $connection->lstat($target);
		if ($targetStat === false) {
			return $connection->rename($source, $target);
		}
		$sourceStat = $connection->lstat($source);
		if ($sourceStat === false) {
			return false;
		}

		if ($isCopy && $sourceStat['type'] === NET_SFTP_TYPE_REGULAR && $targetStat['type'] === NET_SFTP_TYPE_REGULAR) {
			// A regular overwrite used to retain the destination inode's access settings.
			// Restore its POSIX ownership and permission bits on the staged replacement.
			if (isset($targetStat['gid']) && $targetStat['gid'] !== ($sourceStat['gid'] ?? null)
				&& !$connection->chgrp($source, $targetStat['gid'])) {
				return false;
			}
			if (isset($targetStat['uid']) && $targetStat['uid'] !== ($sourceStat['uid'] ?? null)
				&& !$connection->chown($source, $targetStat['uid'])) {
				return false;
			}
			if (isset($targetStat['mode']) && ($targetStat['mode'] & 0777) !== (($sourceStat['mode'] ?? 0) & 0777)
				&& $connection->chmod($targetStat['mode'] & 0777, $source) === false) {
				return false;
			}
		}

		if ($targetStat['type'] !== NET_SFTP_TYPE_DIRECTORY && $sourceStat['type'] !== NET_SFTP_TYPE_DIRECTORY
			&& ($connection->getNegotiatedVersion() >= 5 || ($connection->getSupportedExtensions()['posix-rename@openssh.com'] ?? null) === '1')) {
			return $connection->posix_rename($source, $target);
		}

		$staging = $this->makeStagingDirectory($connection, $target);
		if ($staging === false) {
			return false;
		}
		$previous = $staging . '/previous';
		$published = false;
		try {
			if (!$connection->rename($target, $previous)) {
				return false;
			}
			$published = $connection->rename($source, $target);
			return $published;
		} finally {
			if ($published) {
				$this->cleanupStaging($staging);
			} else {
				// A lost acknowledgment can leave either rename completed. Never replace
				// an existing target while reconciling and preserve the previous data.
				try {
					$connection = $this->getConnection();
					$connection->clearStatCache();
					if ($connection->lstat($previous) !== false && $connection->lstat($target) === false) {
						$connection->rename($previous, $target);
					}
				} finally {
					$this->cleanupStaging($staging, false);
				}
			}
		}
	}

	private function cleanupStaging(string $directory, bool $recursive = true): void {
		try {
			$connection = $this->getConnection();
			if ($recursive ? $connection->delete($directory) : $connection->rmdir($directory)) {
				return;
			}
		} catch (\Exception $e) {
			// A cleanup failure does not invalidate a committed operation.
		}
		Server::get(LoggerInterface::class)->warning('SFTP operation left a staging directory at {directory}', ['directory' => $directory]);
	}

	/**
	 * @return array{mtime: int, size: int, ctime: int}|false
	 */
	#[\Override]
	public function stat(string $path): array|false {
		try {
			$path = $this->cleanPath($path);
			$stat = $this->getConnection()->stat($this->absPath($path));

			if ($stat === false) {
				return false;
			}
			$mtime = isset($stat['mtime']) ? (int)$stat['mtime'] : -1;
			$size = isset($stat['size']) ? (int)$stat['size'] : 0;

			// the mtime can't be less than when we last touched it
			if ($knownMTime = $this->knownMTimes->get($path)) {
				$mtime = max($mtime, $knownMTime);
			}

			return [
				'mtime' => $mtime,
				'size' => $size,
				'ctime' => -1
			];
		} catch (\Exception $e) {
			return false;
		}
	}

	public function constructUrl(string $path): string {
		// Do not pass the password here. We want to use the Net_SFTP object
		// supplied via stream context or fail. We only supply username and
		// hostname because this might show up in logs (they are not used).
		$url = 'sftp://' . urlencode($this->user) . '@' . $this->host . ':' . $this->port . $this->root . $path;
		return $url;
	}

	#[\Override]
	public function file_put_contents(string $path, mixed $data): int|float|false {
		/** @psalm-suppress InternalMethod */
		$result = $this->getConnection()->put($this->absPath($path), $data);

		$this->touch($path, time());

		if ($result) {
			return strlen($data);
		} else {
			return false;
		}
	}

	#[\Override]
	public function writeStream(string $path, $stream, ?int $size = null): int {
		if ($size === null) {
			$stream = CountWrapper::wrap($stream, function (int $writtenSize) use (&$size): void {
				$size = $writtenSize;
			});
			if (!$stream) {
				throw new \Exception('Failed to wrap stream');
			}
		}
		/** @psalm-suppress InternalMethod */
		$result = $this->getConnection()->put($this->absPath($path), $stream);
		fclose($stream);

		$this->touch($path, time());

		if ($result) {
			if ($size === null) {
				throw new \Exception('Failed to get written size from sftp storage wrapper');
			}
			return $size;
		} else {
			throw new \Exception('Failed to write steam to sftp storage');
		}
	}

	#[\Override]
	public function copy(string $source, string $target): bool {
		$source = $this->absPath($source);
		$target = $this->absPath($target);
		try {
			$connection = $this->getConnection();
			if ($source === $target) {
				return $connection->lstat($source) !== false;
			}
			if ($this->overlappingPaths($source, $target)) {
				return false;
			}
			$staging = $this->makeStagingDirectory($connection, $target);
			if ($staging === false) {
				return false;
			}
			try {
				return $this->copyToNewPath($connection, $source, $staging . '/new', basename($staging))
					&& $this->publish($connection, $staging . '/new', $target, true);
			} finally {
				$this->cleanupStaging($staging);
			}
		} catch (\Exception $e) {
			return false;
		}
	}

	private function copyToNewPath(SFTPClient $connection, string $source, string $target, string $stagingName): bool {
		$stat = $connection->lstat($source);
		if ($stat === false) {
			return false;
		}
		if ($stat['type'] === NET_SFTP_TYPE_DIRECTORY) {
			$children = $connection->nlist($source);
			if ($children === false || !$connection->mkdir($target)) {
				return false;
			}
			foreach ($children as $child) {
				// Detect a destination inside the source reached through another directory alias.
				if ($child === $stagingName) {
					return false;
				}
				if ($child !== '.' && $child !== '..'
					&& !$this->copyToNewPath($connection, $source . '/' . $child, $target . '/' . $child, $stagingName)) {
					return false;
				}
			}
			return true;
		}
		if ($stat['type'] === NET_SFTP_TYPE_SYMLINK) {
			// A regular file link has the same readable contents as it did in the legacy copy path.
			// Following a directory link recursively can revisit an ancestor.
			$stat = $connection->stat($source);
		}
		if ($stat === false || $stat['type'] !== NET_SFTP_TYPE_REGULAR || !isset($stat['size']) || $stat['size'] < 0) {
			return false;
		}
		$size = $stat['size'];
		if ($size === 0) {
			return $connection->put($target, '');
		}
		for ($offset = 0; $offset < $size; $offset += self::COPY_CHUNK_SIZE) {
			$length = min(self::COPY_CHUNK_SIZE, $size - $offset);
			$chunk = $connection->get($source, false, $offset, $length);
			if ($chunk === false || strlen($chunk) !== $length
				|| !$connection->put($target, $chunk, SFTPClient::SOURCE_STRING, $offset === 0 ? -1 : $offset)) {
				return false;
			}
		}
		return true;
	}

	#[\Override]
	public function getPermissions(string $path): int {
		$stat = $this->getConnection()->stat($this->absPath($path));
		if (!$stat) {
			return 0;
		}
		if ($stat['type'] === NET_SFTP_TYPE_DIRECTORY) {
			return Constants::PERMISSION_ALL;
		} else {
			return Constants::PERMISSION_ALL - Constants::PERMISSION_CREATE;
		}
	}

	#[\Override]
	public function getMetaData(string $path): ?array {
		$stat = $this->getConnection()->stat($this->absPath($path));
		if (!$stat) {
			return null;
		}

		if ($stat['type'] === NET_SFTP_TYPE_DIRECTORY) {
			$stat['permissions'] = Constants::PERMISSION_ALL;
		} else {
			$stat['permissions'] = Constants::PERMISSION_ALL - Constants::PERMISSION_CREATE;
		}

		if ($stat['type'] === NET_SFTP_TYPE_DIRECTORY) {
			$stat['size'] = -1;
			$stat['mimetype'] = FileInfo::MIMETYPE_FOLDER;
		} else {
			$stat['mimetype'] = $this->mimeTypeDetector->detectPath($path);
		}

		$stat['etag'] = $this->getETag($path);
		$stat['storage_mtime'] = $stat['mtime'];
		$stat['name'] = basename($path);

		$keys = ['size', 'mtime', 'mimetype', 'etag', 'storage_mtime', 'permissions', 'name'];
		return array_intersect_key($stat, array_flip($keys));
	}
}
