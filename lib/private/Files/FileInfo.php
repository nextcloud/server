<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files;

use OC\Files\Cache\CacheEntry;
use OC\Files\Mount\HomeMountPoint;
use OCP\Constants;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Mount\ISharedMountPoint;
use OCP\Files\Storage\IStorage;
use OCP\IUser;

/**
 * @template-implements \ArrayAccess<string,mixed>
 * @psalm-suppress ClassMustBeFinal Needed for PHPUnit doubling
 */
class FileInfo implements \OCP\Files\FileInfo, \ArrayAccess {
	/**
	 * @var list<string>
	 */
	private array $childEtags = [];

	/**
	 * @var list<IMountPoint>
	 */
	private array $subMounts = [];

	private bool $subMountsUsed = false;

	/**
	 * The size of the file/folder without any sub mount
	 */
	private int|float $rawSize;

	public function __construct(
		private readonly string $path,
		private readonly IStorage $storage,
		private readonly string $internalPath,
		private array|ICacheEntry $data,
		private readonly IMountPoint $mount,
		private readonly ?IUser $owner = null,
	) {
		if ($this->hasPlaintextSize($this->data)) {
			/** @var int|float $unencryptedSize */
			$unencryptedSize = $this->data['unencrypted_size'];
			$this->rawSize = $unencryptedSize;
		} else {
			/** @var null|int|float $size */
			$size = $this->data['size'] ?? null;
			$this->rawSize = $size ?? 0;
		}
	}

	/**
	 * Whether `unencrypted_size` holds the plaintext size of a cache entry.
	 *
	 * Server side encryption only marks files as encrypted, so on a folder the `encrypted`
	 * flag comes from end-to-end encryption, which does not maintain `unencrypted_size`.
	 * There the propagated value is only meaningful once a child entry contributed one.
	 */
	private function hasPlaintextSize(array|ICacheEntry $data): bool {
		if (empty($data['encrypted']) || !isset($data['unencrypted_size'])) {
			return false;
		}

		if (($data['mimetype'] ?? null) === self::MIMETYPE_FOLDER) {
			return $data['unencrypted_size'] > 0;
		}

		return true;
	}

	#[\Override]
	public function offsetSet($offset, $value): void {
		if (is_null($offset)) {
			throw new \TypeError('Null offset not supported');
		}

		$this->data[$offset] = $value;
	}

	#[\Override]
	public function offsetExists($offset): bool {
		return isset($this->data[$offset]);
	}

	#[\Override]
	public function offsetUnset($offset): void {
		unset($this->data[$offset]);
	}

	#[\Override]
	public function offsetGet(mixed $offset): mixed {
		return match ($offset) {
			'path' => $this->path,
			'type' => $this->getType(),
			'etag' => $this->getEtag(),
			'size' => $this->getSize(),
			'mtime' => $this->getMTime(),
			'permissions' => $this->getPermissions(),
			default => $this->data[$offset] ?? null,
		};
	}

	#[\Override]
	public function getPath(): string {
		return $this->path;
	}

	#[\Override]
	public function getStorage(): IStorage {
		return $this->storage;
	}

	#[\Override]
	public function getInternalPath(): string {
		return $this->internalPath;
	}

	#[\Override]
	public function getId(): ?int {
		return isset($this->data['fileid']) ? (int)$this->data['fileid'] : null;
	}

	#[\Override]
	public function getMimetype(): string {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['mimetype'] ?? 'application/octet-stream';
	}

	#[\Override]
	public function getMimePart(): string {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['mimepart'] ?? 'application';
	}

	#[\Override]
	public function getName(): string {
		if (isset($this->data['name'])) {
			return (string)$this->data['name'];
		}

		return basename($this->path);
	}

	#[\Override]
	public function getEtag(): string {
		$this->updateEntryFromSubMounts();
		if (count($this->childEtags) > 0) {
			/** @psalm-suppress MixedOperand psalm and rector fight over the cast */
			$combinedEtag = $this->data['etag'] . '::' . implode('::', $this->childEtags);
			return md5($combinedEtag);
		}

		return (string)$this->data['etag'];
	}

	#[\Override]
	public function getSize(bool $includeMounts = true): int|float {
		if ($includeMounts) {
			$this->updateEntryFromSubMounts();

			if ($this->hasPlaintextSize($this->data)) {
				/** @psalm-suppress MixedReturnStatement */
				return $this->data['unencrypted_size'];
			}

			/** @var int $size */
			$size = $this->data['size'] ?? 0;
			return 0 + $size;
		}

		return $this->rawSize;
	}

	#[\Override]
	public function getMTime(): int {
		$this->updateEntryFromSubMounts();
		return (int)$this->data['mtime'];
	}

	#[\Override]
	public function isEncrypted(): bool {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['encrypted'] ?? false;
	}

	/**
	 * Return the current version used for the HMAC in the encryption app
	 */
	public function getEncryptedVersion(): int {
		return isset($this->data['encryptedVersion']) ? (int)$this->data['encryptedVersion'] : 1;
	}

	#[\Override]
	public function getPermissions(): int {
		/** @var int-mask-of<Constants::PERMISSION_*> $permissions */
		$permissions = (int)$this->data['permissions'];
		return $permissions;
	}

	#[\Override]
	public function getType(): string {
		$this->data['type'] ??= ($this->getMimetype() === self::MIMETYPE_FOLDER) ? self::TYPE_FOLDER : self::TYPE_FILE;

		/** @psalm-suppress MixedReturnStatement */
		return $this->data['type'];
	}

	#[\Override]
	public function getData(): ICacheEntry {
		if ($this->data instanceof ICacheEntry) {
			return $this->data;
		}

		return new CacheEntry($this->data);
	}

	/**
	 * @param Constants::PERMISSION_* $permissions
	 */
	private function checkPermissions(int $permissions): bool {
		return ($this->getPermissions() & $permissions) === $permissions;
	}

	#[\Override]
	public function isReadable(): bool {
		return $this->checkPermissions(Constants::PERMISSION_READ);
	}

	#[\Override]
	public function isUpdateable(): bool {
		return $this->checkPermissions(Constants::PERMISSION_UPDATE);
	}

	#[\Override]
	public function isCreatable(): bool {
		return $this->checkPermissions(Constants::PERMISSION_CREATE);
	}

	#[\Override]
	public function isDeletable(): bool {
		return $this->checkPermissions(Constants::PERMISSION_DELETE);
	}

	#[\Override]
	public function isShareable(): bool {
		return $this->checkPermissions(Constants::PERMISSION_SHARE);
	}

	#[\Override]
	public function isShared(): bool {
		return $this->mount instanceof ISharedMountPoint;
	}

	#[\Override]
	public function isMounted(): bool {
		$isHome = $this->mount instanceof HomeMountPoint;
		return !$isHome && !$this->isShared();
	}

	#[\Override]
	public function getMountPoint(): IMountPoint {
		return $this->mount;
	}

	#[\Override]
	public function getOwner(): ?IUser {
		return $this->owner;
	}

	/**
	 * @param list<IMountPoint> $mounts
	 */
	public function setSubMounts(array $mounts): void {
		$this->subMounts = $mounts;
	}

	private function updateEntryFromSubMounts(): void {
		if ($this->subMountsUsed) {
			return;
		}

		$this->subMountsUsed = true;
		foreach ($this->subMounts as $mount) {
			$subStorage = $mount->getStorage();
			if ($subStorage) {
				$subCache = $subStorage->getCache('');
				$rootEntry = $subCache->get('');
				if ($rootEntry === false) {
					throw new \RuntimeException('The root entry returned from the cache is null.');
				}

				$this->addSubEntry($rootEntry, $mount->getMountPoint());
			}
		}
	}

	/**
	 * Add a cache entry which is the child of this folder
	 *
	 * Sets the size, etag and size to for cross-storage childs
	 *
	 * @param array|ICacheEntry $data cache entry for the child
	 * @param string $entryPath full path of the child entry
	 */
	public function addSubEntry(array|ICacheEntry $data, string $entryPath): void {
		if ($data === []) {
			return;
		}

		$hasUnencryptedSize = $this->hasPlaintextSize($data);
		if ($hasUnencryptedSize) {
			/** @var int|float $subSize */
			$subSize = $data['unencrypted_size'];
		} else {
			/** @var int|float $subSize */
			$subSize = $data['size'] ?: 0;
		}

		/** @psalm-suppress MixedOperand */
		$this->data['size'] += $subSize;
		if ($hasUnencryptedSize) {
			/** @psalm-suppress MixedOperand */
			$this->data['unencrypted_size'] += $subSize;
		}

		if (isset($data['mtime'])) {
			$this->data['mtime'] = max($this->data['mtime'], $data['mtime']);
		}

		if (isset($data['etag'])) {
			// prefix the etag with the relative path of the subentry to propagate etag on mount moves
			$relativeEntryPath = substr($entryPath, strlen($this->path));
			// attach the permissions to propagate etag on permission changes of submounts
			$permissions = isset($data['permissions']) ? (int)$data['permissions'] : 0;
			/** @psalm-suppress MixedOperand psalm and rector fight over the cast */
			$this->childEtags[] = $relativeEntryPath . '/' . $data['etag'] . $permissions;
		}
	}

	#[\Override]
	public function getChecksum(): string {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['checksum'] ?? '';
	}

	#[\Override]
	public function getExtension(): string {
		return pathinfo($this->getName(), PATHINFO_EXTENSION);
	}

	#[\Override]
	public function getCreationTime(): int {
		return (int)$this->data['creation_time'];
	}

	#[\Override]
	public function getUploadTime(): int {
		return (int)$this->data['upload_time'];
	}

	#[\Override]
	public function getLastActivity(): int {
		return max($this->getUploadTime(), $this->getMTime());
	}

	#[\Override]
	public function getParentId(): int {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['parent'] ?? -1;
	}

	#[\Override]
	public function getMetadata(): array {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['metadata'] ?? [];
	}
}
