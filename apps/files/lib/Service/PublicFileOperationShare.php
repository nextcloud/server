<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Service;

use InvalidArgumentException;
use OCA\DAV\Files\Sharing\PublicFileOperationShareView;
use OCA\Files_External\Config\ExternalMountPoint;
use OCA\Files_External\Lib\Auth\SMB\KerberosApacheAuth;
use OCP\Config\IUserConfig;
use OCP\Constants;
use OCP\Encryption\IManager as EncryptionManager;
use OCP\Files\DavUtil;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;

class PublicFileOperationShare {
	private const BINDING_TTL_SECONDS = 900;

	public function __construct(
		private readonly IManager $shares,
		private readonly IConfig $config,
		private readonly IAppConfig $appConfig,
		private readonly IRootFolder $rootFolder,
		private readonly PublicFileOperationShareView $shareView,
		private readonly EncryptionManager $encryption,
		private readonly IUserManager $users,
		private readonly IUserConfig $userConfig,
		private readonly FileOperationIdentity $identity,
	) {
	}

	/** @return array{shareId: string, seal: string, expiresAt: int} */
	public function bind(IShare $share): array {
		if (!$this->isAllowedLink($share)) {
			throw new InvalidArgumentException('Public file operation share is unavailable');
		}
		if (!$this->hasSafeToken($share)) {
			throw new FileOperationRequiresClientSession();
		}
		$expiresAt = time() + self::BINDING_TTL_SECONDS;
		return [
			'shareId' => $share->getFullId(),
			'seal' => $this->seal($share, $expiresAt),
			'expiresAt' => $expiresAt,
		];
	}

	public function resolve(array $binding): IShare {
		if (!is_string($binding['shareId'] ?? null) || !is_string($binding['seal'] ?? null)
			|| !is_int($binding['expiresAt'] ?? null) || $binding['expiresAt'] <= time()) {
			throw new ShareNotFound();
		}
		$share = $this->shares->getShareById($binding['shareId']);
		if (!$this->matches($share, $binding) || !$this->hasEnabledPrincipals($share)) {
			throw new ShareNotFound();
		}

		// The token lookup applies the current public-link and public-upload policies.
		$share = $this->shares->getShareByToken($share->getToken());
		if (!$this->matches($share, $binding)) {
			throw new ShareNotFound();
		}
		return $share;
	}

	public function validate(IShare $share, string $operation, array $entry, ?array $binding = null): array {
		if (!$this->isAllowedLink($share) || ($binding !== null && !$this->matches($share, $binding))) {
			throw new InvalidArgumentException('Public file operation share is unavailable');
		}
		$entry = $this->normalize($operation, $entry);
		$this->checkPermissions($share, $operation, $entry);
		try {
			$root = $this->getRoot($share);
			$this->checkMounts($root, $entry);
			$source = $root->get(rawurldecode($entry['source']));
			$id = $source->getId();
			if (!$source->isReadable() || $id <= 0 || (isset($entry['fileId']) && $entry['fileId'] !== $id)) {
				throw new InvalidArgumentException('Public file operation source changed or is unavailable');
			}
			$entry['fileId'] = $id;
			$parent = null;
			if (isset($entry['destination'])) {
				$parentPath = self::parentPath(rawurldecode($entry['destination']));
				$parent = $parentPath === '' ? $root : $root->get($parentPath);
				if (!$parent instanceof Folder || $parent->getId() <= 0) {
					throw new InvalidArgumentException('Public file operation destination folder is unavailable');
				}
				$entry['destinationParentId'] = $parent->getId();
			}
			$this->checkNodePermissions($operation, $entry, $source, $parent);
			$sourceIdentity = $this->identity->forNode($source);
			if ($sourceIdentity !== null) {
				$entry['reservations'] = [$sourceIdentity];
			}
			if (isset($entry['destination'])) {
				$targetIdentity = $this->identity->forDestination($root, rawurldecode($entry['destination']));
				if ($targetIdentity !== null) {
					$entry['reservations'][] = $targetIdentity;
				}
			}
		} catch (NotFoundException|NotPermittedException|StorageNotAvailableException $exception) {
			throw new InvalidArgumentException('Public file operation path is unavailable', 0, $exception);
		}
		return $entry;
	}

	private function checkNodePermissions(string $operation, array $entry, Node $source, ?Folder $parent): void {
		$sameFolderMove = $operation === 'move'
			&& self::parentPath($entry['source']) === self::parentPath($entry['destination']);
		if (($operation === 'delete' || ($operation === 'move' && !$sameFolderMove)) && !$source->isDeletable()) {
			throw new InvalidArgumentException('The public file operation cannot delete its source');
		}
		if ($parent !== null && (!$parent->isCreatable()
			|| ($sameFolderMove && (!$parent->isUpdateable() || !DavUtil::canRename($source, $parent))))) {
			throw new InvalidArgumentException('The public file operation cannot write in its destination');
		}
	}

	public function getRoot(IShare $share): Folder {
		$root = $this->shareView->getRoot($share);
		if (!$root instanceof Folder || !$root->isShareable() || $root->getId() !== $share->getNodeId()) {
			throw new NotFoundException();
		}
		return $root;
	}

	public function checkPermissions(IShare $share, string $operation, array $entry): void {
		$required = Constants::PERMISSION_READ | match ($operation) {
			'delete' => Constants::PERMISSION_DELETE,
			'copy' => Constants::PERMISSION_CREATE,
			'move' => Constants::PERMISSION_UPDATE | Constants::PERMISSION_CREATE
				| (self::parentPath($entry['source']) === self::parentPath($entry['destination']) ? 0 : Constants::PERMISSION_DELETE),
		};
		if (($share->getPermissions() & $required) !== $required
			|| ($operation === 'copy' && !$share->canDownload())) {
			throw new InvalidArgumentException('Insufficient public file operation permissions');
		}
	}

	public function checkMounts(Folder $root, array $entry): void {
		if ($this->encryption->isEnabled() && ($this->encryption->getDefaultEncryptionModuleId() !== 'OC_DEFAULT_MODULE'
			|| !$this->appConfig->getValueBool('encryption', 'useMasterKey', true))) {
			throw new FileOperationRequiresClientSession();
		}

		$rootMount = $this->rootFolder->getMount($root->getPath());
		if ($rootMount->getMountType() === 'external-session'
			|| ($rootMount instanceof ExternalMountPoint && $rootMount->getStorageConfig()->getAuthMechanism() instanceof KerberosApacheAuth)) {
			throw new FileOperationRequiresClientSession();
		}

		foreach ([$entry['source'], $entry['destination'] ?? null] as $path) {
			if ($path !== null) {
				$absolute = rtrim($root->getPath(), '/') . '/' . rawurldecode($path);
				if ($this->rootFolder->getMount($absolute)->getMountPoint() !== $rootMount->getMountPoint()
					|| $this->rootFolder->getMountsIn($absolute) !== []) {
					throw new FileOperationRequiresClientSession();
				}
			}
		}
	}

	public function normalize(string $operation, array $entry): array {
		if (!in_array($operation, ['copy', 'move', 'delete'], true)) {
			throw new InvalidArgumentException('Invalid public file operation');
		}
		$normalized = ['source' => $this->normalizePath($entry['source'] ?? null)];
		if ($operation !== 'delete') {
			$dest = $this->normalizePath($entry['destination'] ?? null);
			$source = $normalized['source'];
			if ($source === $dest || str_starts_with($source, $dest . '/') || str_starts_with($dest, $source . '/')) {
				throw new InvalidArgumentException('Public file operation paths overlap');
			}
			$overwrite = $entry['overwrite'] ?? false;
			if (!is_bool($overwrite) || (!$overwrite && isset($entry['destinationEtag']))) {
				throw new InvalidArgumentException('Invalid public file operation overwrite options');
			}
			if ($overwrite) {
				throw new FileOperationRequiresClientSession();
			}
			$normalized['destination'] = $dest;
			$normalized['overwrite'] = false;
		}
		foreach (['fileId', 'destinationParentId'] as $key) {
			if (isset($entry[$key])) {
				if (!is_int($entry[$key]) || $entry[$key] <= 0) {
					throw new InvalidArgumentException('Invalid public file operation identity');
				}
				$normalized[$key] = $entry[$key];
			}
		}
		return $normalized;
	}

	public static function parentPath(string $path): string {
		$lastSlash = strrpos($path, '/');
		return $lastSlash === false ? '' : substr($path, 0, $lastSlash);
	}

	private function normalizePath(mixed $path): string {
		if (!is_string($path) || strlen($path) > 4096 || strpbrk($path, '?#') !== false
			|| preg_match('/%(?![a-fA-F0-9]{2})/', $path) === 1) {
			throw new InvalidArgumentException('Invalid public file operation path');
		}
		$segments = array_map('rawurldecode', explode('/', $path));
		foreach ($segments as $segment) {
			if (in_array($segment, ['', '.', '..'], true) || strpbrk($segment, '/\\') !== false
				|| preg_match('/\A[^\x00-\x1F\x7F]+\z/u', $segment) !== 1) {
				throw new InvalidArgumentException('Invalid public file operation path segment');
			}
		}
		$path = implode('/', array_map('rawurlencode', $segments));
		if (strlen($path) > 4096) {
			throw new InvalidArgumentException('Public file operation path is too long');
		}
		return $path;
	}

	private function matches(IShare $share, array $binding): bool {
		return $binding['expiresAt'] > time()
			&& $share->getFullId() === $binding['shareId']
			&& $this->isAllowedLink($share)
			&& $this->hasSafeToken($share)
			&& hash_equals($this->seal($share, $binding['expiresAt']), $binding['seal']);
	}

	private function isAllowedLink(IShare $share): bool {
		return $this->appConfig->getValueBool('core', 'shareapi_enabled', true)
			&& $this->appConfig->getValueBool('core', 'shareapi_allow_links', true)
			&& $share->getShareType() === IShare::TYPE_LINK
			&& $share->getNodeType() === 'folder'
			&& $share->getNodeId() > 0
			&& !$share->isExpired()
			&& (!$share->isPasswordProtected()
				|| ($share->isPasswordHashed() && ($share->getPasswordExpirationTime()?->getTimestamp() ?? PHP_INT_MAX) > time()));
	}

	private function hasSafeToken(IShare $share): bool {
		$token = $share->getToken();
		return is_string($token) && preg_match('/\A[\p{L}\p{N}\p{M}_-]{1,32}\z/u', $token) === 1;
	}

	private function hasEnabledPrincipals(IShare $share): bool {
		foreach (array_unique([$share->getShareOwner(), $share->getSharedBy()]) as $uid) {
			if (!is_string($uid) || $uid === '') {
				return false;
			}
			$this->userConfig->clearCache($uid);
			$user = $this->users->get($uid);
			if ($user === null || !$user->isEnabled()
				|| !$this->userConfig->getValueBool($uid, 'core', 'enabled', true)
				|| $user->getBackend()?->userExists($uid) === false) {
				return false;
			}
		}
		return true;
	}

	private function seal(IShare $share, int $expiresAt): string {
		$secret = $this->config->getSystemValueString('secret');
		if ($secret === '') {
			throw new InvalidArgumentException('Public file operation signing key is unavailable');
		}
		$principal = json_encode([
			'queued-public-file-operation',
			$share->getFullId(),
			$share->getShareType(),
			$share->getToken(),
			$share->getPassword(),
			$share->getNodeId(),
			$share->getShareOwner(),
			$share->getSharedBy(),
			$expiresAt,
		], JSON_THROW_ON_ERROR);
		return hash_hmac('sha256', $principal, $secret);
	}
}
