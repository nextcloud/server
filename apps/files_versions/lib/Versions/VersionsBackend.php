<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Versions;

use Exception;
use OCA\DAV\Connector\Sabre\Exception\Forbidden;
use OCA\Files_Sharing\External\Storage as ExternalShareStorage;
use OCA\Files_Versions\Db\VersionEntity;
use OCA\Files_Versions\Db\VersionsMapper;
use OCA\Files_Versions\Service\VersionsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\IMimeTypeLoader;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

final readonly class VersionsBackend implements IVersionBackend, IDeletableVersionBackend, INeedSyncVersionBackend, IMetadataVersionBackend, IVersionsImporterBackend {
	public function __construct(
		private IRootFolder $rootFolder,
		private VersionsMapper $versionsMapper,
		private IMimeTypeLoader $mimeTypeLoader,
		private IUserSession $userSession,
		private VersionsService $versionsService,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function useBackendForStorage(IStorage $storage): bool {
		return true;
	}

	#[\Override]
	public function getVersionsForFile(IUser $user, FileInfo $file): array {
		if ($file->getStorage()->instanceOfStorage(ExternalShareStorage::class)) {
			$this->logger->info('Version files not available for external shares');

			return [];
		}

		$versionOwner = $this->versionsService->getVersionOwner($file, $user);
		if ($versionOwner === null) {
			throw new NotFoundException('No owner found for ' . $file->getPath());
		}
		[$user, $file, $relativePath] = $versionOwner;

		$fileId = $file->getId();
		if ($fileId === null) {
			throw new NotFoundException('File not found (' . $file->getPath() . ')');
		}

		$currentVersion = [
			'version' => (string)$file->getMtime(),
			'size' => $file->getSize(),
			'mimetype' => $file->getMimetype(),
		];

		$versionEntities = [];
		foreach ($this->versionsMapper->findAllVersionsForFileId($fileId) as $versionEntity) {
			$versionEntities[$versionEntity->getTimestamp()] = $versionEntity;
		}

		// The version files are the versions, the database only stores their metadata.
		// Versions created before the metadata was stored have no database entry.
		$davVersions = [];
		foreach ([$currentVersion, ...$this->versionsService->getVersions($user->getUID(), $relativePath)] as $version) {
			$timestamp = (int)$version['version'];
			if (isset($davVersions[$timestamp])) {
				continue;
			}
			$davVersions[$timestamp] = $this->buildVersion($user, $file, $relativePath, $timestamp, $version['size'], $version['mimetype'], $versionEntities[$timestamp] ?? null);
		}

		return array_values($davVersions);
	}

	/**
	 * Get the version holding the current content of a file, as stored by {@see self::createVersionEntity()}
	 *
	 * @return Version|null null if the version entity does not belong to the current content
	 */
	public function getCurrentVersion(File $file, VersionEntity $versionEntity): ?Version {
		if ($versionEntity->getTimestamp() !== $file->getMTime()
			|| $file->getStorage()->instanceOfStorage(ExternalShareStorage::class)) {
			return null;
		}
		$versionOwner = $this->versionsService->getVersionOwner($file, $file->getOwner());
		if ($versionOwner === null) {
			return null;
		}
		[$user, $ownerFile, $relativePath] = $versionOwner;
		return $this->buildVersion($user, $ownerFile, $relativePath, $versionEntity->getTimestamp(), $ownerFile->getSize(), $ownerFile->getMimetype(), $versionEntity);
	}

	/**
	 * The size, mimetype and metadata stored in the version entity take precedence over the given ones
	 */
	private function buildVersion(IUser $user, FileInfo $file, string $relativePath, int $timestamp, int|float $size, string $mimetype, ?VersionEntity $versionEntity): Version {
		return new Version(
			$timestamp,
			$timestamp,
			$file->getName(),
			$versionEntity?->getSize() ?? $size,
			($versionEntity instanceof VersionEntity ? $this->mimeTypeLoader->getMimetypeById($versionEntity->getMimetype()) : null) ?? $mimetype,
			$relativePath,
			$file,
			$this,
			$user,
			$versionEntity?->getMetadata() ?? [],
		);
	}

	#[\Override]
	public function createVersion(IUser $user, FileInfo $file): void {
		$userFolder = $this->rootFolder->getUserFolder($user->getUID());
		$relativePath = $userFolder->getRelativePath($file->getPath());
		if ($relativePath === null) {
			return;
		}
		try {
			$versionsFolder = $this->versionsService->getVersionsFolderForFile($user->getUID(), $relativePath);
		} catch (NotPermittedException $notPermittedException) {
			$this->logger->warning('Could not create a version of {path}', ['path' => $file->getPath(), 'exception' => $notPermittedException]);
			return;
		}

		$this->versionsService->scheduleExpire($user->getUID(), $relativePath);

		$this->versionsService->copyOrMoveNode($file, $versionsFolder, $file->getName() . '.v' . $file->getMtime(), false);
	}

	#[\Override]
	public function rollback(IVersion $version): bool {
		if (!$this->currentUserHasPermissions($version->getSourceFile(), Constants::PERMISSION_UPDATE)) {
			throw new Forbidden('You cannot restore this version because you do not have update permissions on the source file.');
		}

		return $this->versionsService->rollback($version->getVersionPath(), (int)$version->getRevisionId(), $version->getUser());
	}

	#[\Override]
	public function read(IVersion $version) {
		return $this->versionsService->getVersionFile($version->getUser()->getUID(), $version->getVersionPath(), $version->getRevisionId())->fopen('r');
	}

	#[\Override]
	public function getVersionFile(IUser $user, FileInfo $sourceFile, $revision): File {
		$versionOwner = $this->versionsService->getVersionOwner($sourceFile, $user);
		if ($versionOwner === null) {
			throw new NotFoundException('No owner found for ' . $sourceFile->getPath());
		}
		[$owner, , $path] = $versionOwner;

		return $this->versionsService->getVersionFile($owner->getUID(), $path, $revision);
	}

	#[\Override]
	public function getRevision(Node $node): int {
		return $node->getMTime();
	}

	#[\Override]
	public function deleteVersion(IVersion $version): void {
		if (!$this->currentUserHasPermissions($version->getSourceFile(), Constants::PERMISSION_DELETE)) {
			throw new Forbidden('You cannot delete this version because you do not have delete permissions on the source file.');
		}

		$this->versionsService->deleteRevision($version->getSourceFile(), (int)$version->getRevisionId());
		$fileId = $version->getSourceFile()->getId();
		if ($fileId === null) {
			return;
		}
		try {
			$versionEntity = $this->versionsMapper->findVersionForFileId($fileId, $version->getTimestamp());
			$this->versionsMapper->delete($versionEntity);
		} catch (DoesNotExistException) {
		}
	}

	#[\Override]
	public function createVersionEntity(File $file): ?VersionEntity {
		$versionEntity = new VersionEntity();
		$versionEntity->setFileId($file->getId());
		$versionEntity->setTimestamp($file->getMTime());
		$versionEntity->setSize($file->getSize());
		$versionEntity->setMimetype($this->mimeTypeLoader->getId($file->getMimetype()));
		$versionEntity->setMetadata([]);

		$tries = 1;
		while ($tries < 5) {
			try {
				$this->versionsMapper->insert($versionEntity);
				return $versionEntity;
			} catch (\OCP\DB\Exception $e) {
				if (!in_array($e->getReason(), [
					\OCP\DB\Exception::REASON_CONSTRAINT_VIOLATION,
					\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION,
				], true)
				) {
					throw $e;
				}
				/* Conflict with another version, increase mtime and try again */
				$versionEntity->setTimestamp($versionEntity->getTimestamp() + 1);
				$tries++;
				$this->logger->warning('Constraint violation while inserting version, retrying with increased timestamp', ['exception' => $e]);
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $properties
	 */
	#[\Override]
	public function updateVersionEntity(File $sourceFile, int $revision, array $properties): void {
		/** @var array{timestamp?: int, size?: int|float, mimetype?: int} $properties */
		$versionEntity = $this->versionsMapper->findVersionForFileId($sourceFile->getId(), $revision);

		if (isset($properties['timestamp'])) {
			$versionEntity->setTimestamp($properties['timestamp']);
		}

		if (isset($properties['size'])) {
			$versionEntity->setSize($properties['size']);
		}

		if (isset($properties['mimetype'])) {
			$versionEntity->setMimetype($properties['mimetype']);
		}

		$this->versionsMapper->update($versionEntity);
	}

	#[\Override]
	public function deleteVersionsEntity(File $file): void {
		$this->versionsMapper->deleteAllVersionsForFileId($file->getId());
	}

	private function currentUserHasPermissions(FileInfo $sourceFile, int $permissions): bool {
		$currentUserId = $this->userSession->getUser()?->getUID();

		if ($currentUserId === null) {
			throw new NotFoundException('No user logged in');
		}

		if ($sourceFile->getOwner()?->getUID() === $currentUserId) {
			return ($sourceFile->getPermissions() & $permissions) === $permissions;
		}

		$fileId = $sourceFile->getId();
		$nodes = $fileId === null ? [] : $this->rootFolder->getUserFolder($currentUserId)->getById($fileId);

		if (count($nodes) === 0) {
			throw new NotFoundException('Version file not accessible by current user');
		}

		foreach ($nodes as $node) {
			if (($node->getPermissions() & $permissions) === $permissions) {
				return true;
			}
		}

		return false;
	}

	#[\Override]
	public function setMetadataValue(Node $node, int $revision, string $key, string $value): void {
		if (!$this->currentUserHasPermissions($node, Constants::PERMISSION_UPDATE)) {
			throw new Forbidden("You cannot update the version's metadata because you do not have update permissions on the source file.");
		}

		try {
			$versionEntity = $this->versionsMapper->findVersionForFileId($node->getId(), $revision);
		} catch (DoesNotExistException) {
			$versionEntity = $this->createVersionEntityForRevision($node, $revision);
		}

		$versionEntity->setMetadataValue($key, $value);
		$this->versionsMapper->update($versionEntity);
	}

	/**
	 * Create the database entry of a version that has none yet
	 *
	 * @throws NotFoundException if the version does not exist
	 */
	private function createVersionEntityForRevision(Node $node, int $revision): VersionEntity {
		if ($revision === $node->getMTime()) {
			$versionFile = $node;
		} else {
			$versionOwner = $this->versionsService->getVersionOwner($node);
			if ($versionOwner === null) {
				throw new NotFoundException('No owner found for ' . $node->getPath());
			}
			$versionFile = $this->versionsService->getVersionFile($versionOwner[0]->getUID(), $versionOwner[2], $revision);
		}

		$versionEntity = new VersionEntity();
		$versionEntity->setFileId($node->getId());
		$versionEntity->setTimestamp($revision);
		$versionEntity->setSize($versionFile->getSize());
		$versionEntity->setMimetype($this->mimeTypeLoader->getId($node->getMimetype()));
		$versionEntity->setMetadata([]);
		return $this->versionsMapper->insert($versionEntity);
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function importVersionsForFile(IUser $user, Node $source, Node $target, array $versions): void {
		$userFolder = $this->rootFolder->getUserFolder($user->getUID());
		$relativePath = $userFolder->getRelativePath($target->getPath());

		if ($relativePath === null) {
			throw new \Exception('Target does not have a relative path' . $target->getPath());
		}

		$versionsFolder = $this->versionsService->getVersionsFolderForFile($user->getUID(), $relativePath);
		$this->versionsService->scheduleExpire($user->getUID(), $relativePath);

		foreach ($versions as $version) {
			// 1. Import the file in its new location.
			// Nothing to do for the current version.
			if ($version->getTimestamp() !== $source->getMTime()) {
				$backend = $version->getBackend();
				$versionFile = $backend->getVersionFile($user, $source, $version->getRevisionId());
				$versionContent = $versionFile->fopen('r');
				if ($versionContent === false) {
					$this->logger->warning('Fail to open version file.', ['source' => $source, 'version' => $version, 'versionFile' => $versionFile]);
					continue;
				}

				try {
					$versionsFolder->newFile($target->getName() . '.v' . $version->getTimestamp(), $versionContent);
				} finally {
					/** @psalm-suppress RedundantConditionGivenDocblockType Some storages close the stream themselves */
					if (is_resource($versionContent)) {
						fclose($versionContent);
					}
				}
			}

			// 2. Create the entity in the database
			$versionEntity = new VersionEntity();
			$versionEntity->setFileId($target->getId());
			$versionEntity->setTimestamp($version->getTimestamp());
			$versionEntity->setSize($version->getSize());
			$versionEntity->setMimetype($this->mimeTypeLoader->getId($version->getMimetype()));
			if ($version instanceof IMetadataVersion) {
				$versionEntity->setMetadata($version->getMetadata());
			}
			$this->versionsMapper->insert($versionEntity);
		}
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function clearVersionsForFile(IUser $user, Node $source, Node $target): void {
		$userId = $user->getUID();
		$userFolder = $this->rootFolder->getUserFolder($userId);

		$relativePath = $userFolder->getRelativePath($source->getPath());
		if ($relativePath === null) {
			throw new Exception('Relative path not found for node with path: ' . $source->getPath());
		}

		$versions = $this->versionsService->getVersions($userId, $relativePath);
		foreach ($versions as $version) {
			$this->versionsService->getVersionFile($userId, $version['path'], $version['version'])->delete();
		}

		$this->versionsMapper->deleteAllVersionsForFileId($target->getId());
	}
}
