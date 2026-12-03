<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Files\Node;

use OC\Files\Filesystem;
use OC\Files\Utils\PathHelper;
use OCP\Constants;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use OCP\Files\NotPermittedException;
use OCP\Files\Search\ISearchQuery;
use OCP\Files\Storage\IStorage;
use OCP\IUser;
use Override;

/**
 * Class LazyFolder
 *
 * This is a lazy wrapper around a folder. So only
 * once it is needed this will get initialized.
 *
 * @package OC\Files\Node
 */
class LazyFolder implements Folder {
	protected ?Folder $folder = null;

	/**
	 * @param \Closure(): Folder $folderClosure
	 */
	public function __construct(
		protected IRootFolder $rootFolder,
		private readonly \Closure $folderClosure,
		protected array $data = [],
	) {
	}

	protected function getRootFolder(): IRootFolder {
		return $this->rootFolder;
	}

	protected function getRealFolder(): Folder {
		$this->folder ??= call_user_func($this->folderClosure);

		return $this->folder;
	}

	/**
	 * Magic method to first get the real rootFolder and then
	 * call $method with $args on it
	 *
	 * @param $method
	 * @param $args
	 * @return mixed
	 */
	public function __call(string $method, array $args) {
		return call_user_func_array([$this->getRealFolder(), $method], $args);
	}

	#[\Override]
	public function get($path): Node {
		return $this->getRootFolder()->get($this->getFullPath($path));
	}

	#[Override]
	public function getOrCreateFolder(string $path, int $maxRetries = 5): Folder {
		return $this->getRootFolder()->getOrCreateFolder($this->getFullPath($path), $maxRetries);
	}

	#[\Override]
	public function delete(): void {
		$this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function copy($targetPath): Node {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function touch($mtime = null): void {
		$this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getStorage(): IStorage {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getPath(): string {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['path'] ?? $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getInternalPath(): string {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getId(): int {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['fileid'] ?? $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function stat(): array {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getMTime(): int {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['mtime'] ?? $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getSize($includeMounts = true): int|float {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['size'] ?? $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getEtag(): string {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['etag'] ?? $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getPermissions(): int {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['permissions'] ?? $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function isReadable(): bool {
		if (isset($this->data['permissions'])) {
			return ((int)$this->data['permissions'] & Constants::PERMISSION_READ) === Constants::PERMISSION_READ;
		}

		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function isUpdateable(): bool {
		if (isset($this->data['permissions'])) {
			return ((int)$this->data['permissions'] & Constants::PERMISSION_UPDATE) === Constants::PERMISSION_UPDATE;
		}

		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function isDeletable(): bool {
		if (isset($this->data['permissions'])) {
			return ((int)$this->data['permissions'] & Constants::PERMISSION_DELETE) === Constants::PERMISSION_DELETE;
		}

		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function isShareable(): bool {
		if (isset($this->data['permissions'])) {
			return ((int)$this->data['permissions'] & Constants::PERMISSION_SHARE) === Constants::PERMISSION_SHARE;
		}

		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getParent(): Folder {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getName(): string {
		if (isset($this->data['path'])) {
			return basename((string)$this->data['path']);
		}

		/** @psalm-suppress MixedReturnStatement */
		return $this->data['name'] ?? $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getMimetype(): string {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['mimetype'] ?? $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getMimePart(): string {
		if (isset($this->data['mimetype'])) {
			[$part,] = explode('/', (string)$this->data['mimetype']);
			return $part;
		}

		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function isEncrypted(): bool {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getType(): string {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['type'] ?? $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function isShared(): bool {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function isMounted(): bool {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getMountPoint(): IMountPoint {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getOwner(): ?IUser {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getChecksum(): string {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getExtension(): string {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getFullPath($path): string {
		if (isset($this->data['path'])) {
			$path = Filesystem::normalizePath($path);
			if (!Filesystem::isValidPath($path)) {
				throw new NotPermittedException('Invalid path "' . $path . '"');
			}

			/** @psalm-suppress MixedOperand psalm and rector fight over the cast */
			return $this->data['path'] . $path;
		}

		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function isSubNode(Node $node): bool {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[Override]
	public function getDirectoryListing(?string $mimetypeFilter = null): array {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function nodeExists($path): bool {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function newFolder($path): Folder {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function newFile(string $path, $content = null): File {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function search(string|ISearchQuery $query): array {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function searchByMime(string $mimetype): array {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function searchByTag($tag, $userId): array {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function searchBySystemTag(string $tagName, string $userId, int $limit = 0, int $offset = 0): array {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getById(int $id): array {
		return $this->getRootFolder()->getByIdInPath($id, $this->getPath());
	}

	#[\Override]
	public function getFirstNodeById(int $id): ?Node {
		return $this->getRootFolder()->getFirstNodeByIdInPath($id, $this->getPath());
	}

	#[\Override]
	public function getFreeSpace(): int {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function isCreatable(): bool {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getNonExistingName(string $filename): string {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function move($targetPath): Node {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function lock($type): void {
		$this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function changeLock($targetType): void {
		$this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function unlock($type): void {
		$this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getRecent(int $limit, int $offset = 0): array {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getCreationTime(): int {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getUploadTime(): int {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getLastActivity(): int {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getRelativePath($path): ?string {
		return PathHelper::getRelativePath($this->getPath(), $path);
	}

	#[\Override]
	public function getParentId(): int {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['parent'] ?? $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getMetadata(): array {
		/** @psalm-suppress MixedReturnStatement */
		return $this->data['metadata'] ?? $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function getData(): ICacheEntry {
		/** @psalm-suppress MixedReturnStatement */
		return $this->__call(__FUNCTION__, func_get_args());
	}

	#[\Override]
	public function verifyPath(string $fileName, bool $readonly = false): void {
		$this->__call(__FUNCTION__, func_get_args());
	}
}
