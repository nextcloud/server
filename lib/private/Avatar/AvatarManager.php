<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Avatar;

use OC\KnownUser\KnownUserService;
use OC\User\Manager;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\PropertyDoesNotExistException;
use OCP\Config\IUserConfig;
use OCP\Federation\ICloudIdManager;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IAvatar;
use OCP\IAvatarManager;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use OCP\User\Exceptions\UserNotFoundException;
use Psr\Log\LoggerInterface;

/**
 * This class implements methods to access Avatar functionality
 */
class AvatarManager implements IAvatarManager {
	public function __construct(
		private IUserSession $userSession,
		private Manager $userManager,
		private IAppData $appData,
		private IL10N $l,
		private LoggerInterface $logger,
		private IConfig $config,
		private IAccountManager $accountManager,
		private KnownUserService $knownUserService,
		private ICloudIdManager $cloudIdManager,
		private IUserConfig $userConfig,
	) {
	}

	/**
	 * return a user specific instance of \OCP\IAvatar
	 *
	 * If the user is disabled a guest avatar will be returned
	 *
	 * @see \OCP\IAvatar
	 * @param string $userId the user id
	 * @throws \Exception In case the username is potentially dangerous
	 * @throws NotFoundException In case there is no user folder yet
	 */
	#[\Override]
	public function getAvatar(string $userId): IAvatar {
		$user = $this->userManager->get($userId);
		if ($user === null) {
			// Remote avatars are only fetched for logged-in users, e.g. to show the owner of a federated share
			if ($this->cloudIdManager->isValidCloudId($userId)) {
				if ($this->userSession->getUser() !== null) {
					return $this->getRemoteAvatar($userId);
				}
				throw new \Exception('user does not exist');
			}

			// Return generic avatar if local user not found
			$fakeUserId = $userId[0] . '%fake';
			return $this->getGuestAvatar($fakeUserId);
		}

		if (!$user->isEnabled()) {
			return $this->getGuestAvatar($userId);
		}

		// sanitize userID - fixes casing issue (needed for the filesystem stuff that is done below)
		$userId = $user->getUID();

		$requestingUser = $this->userSession->getUser();

		try {
			$folder = $this->appData->getFolder($userId);
		} catch (NotFoundException $e) {
			$folder = $this->appData->newFolder($userId);
		}

		$avatarScope = $this->getAvatarScope($user);

		switch ($avatarScope) {
			// v2-private scope hides the avatar from public access and from unknown users
			case IAccountManager::SCOPE_PRIVATE:
				if ($requestingUser !== null && $this->knownUserService->isKnownToUser($requestingUser->getUID(), $userId)) {
					return new UserAvatar($folder, $this->l, $user, $this->logger, $this->config, $this->userConfig);
				}
				break;
			case IAccountManager::SCOPE_LOCAL:
			case IAccountManager::SCOPE_FEDERATED:
			case IAccountManager::SCOPE_PUBLISHED:
				return new UserAvatar($folder, $this->l, $user, $this->logger, $this->config, $this->userConfig);
			default:
				// use a placeholder avatar which caches the generated images
				return new PlaceholderAvatar($folder, $user, $this->config, $this->logger, $this->userConfig);
		}

		return new PlaceholderAvatar($folder, $user, $this->config, $this->logger, $this->userConfig);
	}

	private function getAvatarScope(IUser $user): string {
		try {
			return $this->accountManager->getAccount($user)
				->getProperty(IAccountManager::PROPERTY_AVATAR)
				->getScope();
		} catch (PropertyDoesNotExistException $e) {
			return '';
		}
	}

	/**
	 * `SCOPE_PRIVATE` resolves through `isKnownToUser()` in {@see getAvatar()}, so
	 * one URL gives two viewers different bytes and no per-user version tracks that.
	 */
	public function canCacheAvatarLongTerm(string $userId): bool {
		$user = $this->userManager->get($userId);
		if ($user === null) {
			// Federated avatar fetched from another instance, or nothing at all.
			return false;
		}

		if (!$user->isEnabled()) {
			// Serves a guest avatar, and those went out with the short window.
			return false;
		}

		return $this->getAvatarScope($user) !== IAccountManager::SCOPE_PRIVATE;
	}

	/**
	 * Clear generated avatars
	 */
	public function clearCachedAvatars(): void {
		$users = $this->config->getUsersForUserValue('avatar', 'generated', 'true');
		foreach ($users as $userId) {
			// This also bumps the avatar version leading to cache invalidation in browsers
			$this->getAvatar($userId)->remove();
		}
	}

	public function deleteUserAvatar(string $userId): void {
		try {
			$folder = $this->appData->getFolder($userId);
			$folder->delete();
		} catch (NotFoundException $e) {
			$this->logger->debug("No cache for the user $userId. Ignoring avatar deletion");
		} catch (NotPermittedException|StorageNotAvailableException $e) {
			$this->logger->error("Unable to delete user avatars for $userId. gnoring avatar deletion");
		} catch (UserNotFoundException $e) {
			$this->logger->debug("Account $userId not found. Ignoring avatar deletion");
		}
		$this->config->deleteUserValue($userId, 'avatar', 'generated');
	}

	/**
	 * Returns a GuestAvatar.
	 *
	 * @param string $name The guest name, e.g. "Albert".
	 */
	#[\Override]
	public function getGuestAvatar(string $name): IAvatar {
		return new GuestAvatar($name, $this->config, $this->logger);
	}

	/**
	 * Returns a RemoteAvatar
	 *
	 * @param string $userId The \OCP\Federation\ICloudId of the remote account, e.g. account@example.com
	 */
	private function getRemoteAvatar(string $userId): IAvatar {
		try {
			$remoteAvatarFolder = $this->appData->getFolder('__remote');
		} catch (NotFoundException $e) {
			$remoteAvatarFolder = $this->appData->newFolder('__remote');
		}

		$folder = $remoteAvatarFolder->getOrCreateFolder($userId);
		return new RemoteAvatar($folder, $userId, $this->config, $this->logger);
	}
}
