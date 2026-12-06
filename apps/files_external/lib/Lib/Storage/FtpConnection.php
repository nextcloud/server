<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_External\Lib\Storage;

/**
 * Low level wrapper around the ftp functions that smooths over some difference between servers
 */
class FtpConnection {
	private \FTP\Connection $connection;

	public function __construct(bool $secure, string $hostname, int $port, string $username, string $password) {
		if ($secure) {
			if (!function_exists('ftp_ssl_connect')) {
				throw new \RuntimeException('The PHP FTP extension was built without FTPS support');
			}
			$connection = ftp_ssl_connect($hostname, $port);
		} else {
			$connection = ftp_connect($hostname, $port);
		}

		if ($connection === false) {
			throw new \Exception('Failed to connect to ftp');
		}

		if (ftp_login($connection, $username, $password) === false) {
			throw new \Exception('Failed to connect to login to ftp');
		}

		ftp_pasv($connection, true);
		$this->connection = $connection;
	}

	public function __destruct() {
		ftp_close($this->connection);
	}

	public function setUtf8Mode(): bool {
		$response = ftp_raw($this->connection, 'OPTS UTF8 ON');
		return substr($response[0], 0, 3) === '200';
	}

	public function fput(string $path, $handle) {
		return @ftp_fput($this->connection, $path, $handle, FTP_BINARY);
	}

	public function fget($handle, string $path) {
		return @ftp_fget($this->connection, $handle, $path, FTP_BINARY);
	}

	public function mkdir(string $path) {
		return @ftp_mkdir($this->connection, $path);
	}

	public function chdir(string $path) {
		return @ftp_chdir($this->connection, $path);
	}

	public function delete(string $path) {
		return @ftp_delete($this->connection, $path);
	}

	public function rmdir(string $path) {
		return @ftp_rmdir($this->connection, $path);
	}

	public function rename(string $source, string $target) {
		return @ftp_rename($this->connection, $source, $target);
	}

	public function mdtm(string $path): int {
		$result = @ftp_mdtm($this->connection, $path);

		// filezilla doesn't like empty path with mdtm
		if ($result === -1 && $path === '') {
			$result = @ftp_mdtm($this->connection, '/');
		}
		return $result;
	}

	/**
	 * Some FTP servers return modification times for directories only through MLST.
	 * RFC 3659 places the facts before the first space in the indented entry.
	 */
	public function mlstModificationTime(string $path): ?int {
		if (strpbrk($path, "\r\n\0") !== false) {
			return null;
		}
		$lines = @ftp_raw($this->connection, 'MLST ' . ($path === '' ? '/' : $path));
		return $this->parseMlstModificationTime($lines ?: []);
	}

	private function parseMlstModificationTime(array $lines): ?int {
		if (!$lines || !str_starts_with($lines[0], '250-') || preg_match('/^250(?: |$)/', end($lines)) !== 1) {
			return null;
		}
		foreach ($lines as $line) {
			if (str_starts_with($line, ' ')) {
				[$facts] = explode(' ', substr($line, 1), 2);
				if (preg_match('/(?:^|;)modify=([0-9]{14})(?:\.[0-9]+)?;/i', $facts, $match)) {
					$time = \DateTimeImmutable::createFromFormat('!YmdHis', $match[1], new \DateTimeZone('UTC'));
					if ($time !== false && $time->format('YmdHis') === $match[1]) {
						return $time->getTimestamp();
					}
				}
			}
		}
		return null;
	}

	public function size(string $path) {
		return @ftp_size($this->connection, $path);
	}

	public function systype() {
		return @ftp_systype($this->connection);
	}

	public function nlist(string $path): array|false {
		$files = @ftp_nlist($this->connection, $path);
		if ($files === false) {
			return false;
		}
		return array_map(function ($name) {
			if (str_contains($name, '/')) {
				$name = basename($name);
			}
			return $name;
		}, $files);
	}

	public function mlsd(string $path): array|false {
		$files = @ftp_mlsd($this->connection, $path);
		if ($files !== false) {
			$entries = $this->normalizeMlsdListing($files);
			if ($entries !== false) {
				return $entries;
			}
		}

		// Servers without MLSD or the type fact may still provide a complete LIST.
		$rawList = @ftp_rawlist($this->connection, '-aln ' . $path);
		return $rawList === false ? false : $this->parseRawList($rawList);
	}

	private function normalizeMlsdListing(array $files): array|false {
		$entries = [];
		foreach ($files as $file) {
			// RFC 3659 specifies case-insensitive fact labels and type values.
			$file = array_change_key_case($file, CASE_LOWER);
			if (!isset($file['type'], $file['name']) || $file['type'] === '' || $file['name'] === '') {
				return false;
			}
			$file['type'] = strtolower($file['type']);
			if (str_contains($file['name'], '/')) {
				$file['name'] = basename($file['name']);
			}
			$entries[] = $file;
		}
		return $entries;
	}

	// rawlist parsing logic is based on the ftp implementation from https://github.com/thephpleague/flysystem
	private function parseRawList(array $rawList): array|false {
		$entries = [];
		foreach ($rawList as $item) {
			if (preg_match('/^total[ \t]+[0-9]+[ \t]*$/iD', $item)) {
				continue;
			}
			$entry = $this->parseRawListItem($item);
			if ($entry === false) {
				return false;
			}
			$entries[] = $entry;
		}
		return $entries;
	}

	private function parseRawListItem(string $item): array|false {
		$isWindows = preg_match('/^[0-9]{2,4}-[0-9]{2}-[0-9]{2}/', $item);

		return $isWindows ? $this->parseWindowsItem($item) : $this->parseUnixItem($item);
	}

	private function parseUnixItem(string $item): array|false {
		$item = preg_replace('#\s+#', ' ', $item, 7);

		if (count(explode(' ', $item, 9)) !== 9) {
			return false;
		}

		[$permissions, /* $number */, /* $owner */, /* $group */, $size, $month, $day, $time, $name] = explode(' ', $item, 9);
		if (!preg_match('/^[A-Za-z?-][A-Za-z?-]{9}[.+@]?$/D', $permissions) || $name === '') {
			return false;
		}
		if ($name === '.') {
			$type = 'cdir';
		} elseif ($name === '..') {
			$type = 'pdir';
		} else {
			$type = substr($permissions, 0, 1) === 'd' ? 'dir' : 'file';
		}

		$timestamp = strtotime("$month $day $time");
		if ($timestamp === false) {
			return false;
		}
		$parsedDate = (new \DateTime())->setTimestamp($timestamp);
		$tomorrow = (new \DateTime())->add(new \DateInterval('P1D'));

		// since the provided date doesn't include the year, we either set it to the correct year
		// or when the date would otherwise be in the future (by more than 1 day to account for timezone errors)
		// we use last year
		if ($parsedDate > $tomorrow) {
			$parsedDate = $parsedDate->sub(new \DateInterval('P1Y'));
		}

		$formattedDate = $parsedDate
			->format('YmdHis');

		return [
			'type' => $type,
			'name' => $name,
			'modify' => $formattedDate,
			'perm' => $this->normalizePermissions($permissions),
			'size' => (int)$size,
		];
	}

	private function normalizePermissions(string $permissions) {
		$isDir = substr($permissions, 0, 1) === 'd';
		// remove the type identifier and only use owner permissions
		$permissions = substr($permissions, 1, 4);

		// map the string rights to the ftp counterparts
		$filePermissionsMap = ['r' => 'r', 'w' => 'fadfw'];
		$dirPermissionsMap = ['r' => 'e', 'w' => 'flcdmp'];

		$map = $isDir ? $dirPermissionsMap : $filePermissionsMap;

		return array_reduce(str_split($permissions), function ($ftpPermissions, $permission) use ($map) {
			if (isset($map[$permission])) {
				$ftpPermissions .= $map[$permission];
			}
			return $ftpPermissions;
		}, '');
	}

	private function parseWindowsItem(string $item): array|false {
		$item = preg_replace('#\s+#', ' ', $item, 3);

		if (count(explode(' ', $item, 4)) !== 4) {
			return false;
		}

		[$date, $time, $size, $name] = explode(' ', $item, 4);
		if ((!ctype_digit($size) && strcasecmp($size, '<DIR>') !== 0) || $name === '') {
			return false;
		}

		if (preg_match('/^\d{4}-/', $date)) {
			$dateFormat = 'Y-m-d';
		} else {
			$dateFormat = strlen($date) === 8 ? 'm-d-y' : 'm-d-Y';
		}
		$timeFormat = preg_match('/[AP]M$/i', $time) ? 'h:iA' : 'H:i';
		$parsedDate = \DateTime::createFromFormat('!' . $dateFormat . $timeFormat, $date . strtoupper($time));
		if (!$parsedDate || \DateTime::getLastErrors() !== false) {
			return false;
		}
		$formattedDate = $parsedDate->format('YmdHis');

		if ($name === '.') {
			$type = 'cdir';
		} elseif ($name === '..') {
			$type = 'pdir';
		} else {
			$type = (strcasecmp($size, '<DIR>') === 0) ? 'dir' : 'file';
		}

		return [
			'type' => $type,
			'name' => $name,
			'modify' => $formattedDate,
			'perm' => ($type === 'file') ? 'adfrw' : 'flcdmpe',
			'size' => (int)$size,
		];
	}
}
