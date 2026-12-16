<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\User;

use InvalidArgumentException;
use OC\Accounts\AccountManager;
use OC\Avatar\AvatarManager;
use OCP\Accounts\IAccountManager;
use OCP\Comments\ICommentsManager;
use OCP\Config\IUserConfig;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\FileInfo;
use OCP\Files\IRootFolder;
use OCP\Group\Events\BeforeUserRemovedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\IAvatarManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IImage;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserBackend;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use OCP\Security\ICredentialsManager;
use OCP\Server;
use OCP\Support\Subscription\IAssertion;
use OCP\User\Backend\IGetHomeBackend;
use OCP\User\Backend\IPasswordHashBackend;
use OCP\User\Backend\IPropertyPermissionBackend;
use OCP\User\Backend\IProvideAvatarBackend;
use OCP\User\Backend\IProvideEnabledStateBackend;
use OCP\User\Backend\ISetDisplayNameBackend;
use OCP\User\Backend\ISetPasswordBackend;
use OCP\User\Events\BeforePasswordUpdatedEvent;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\PasswordUpdatedEvent;
use OCP\User\Events\UserChangedEvent;
use OCP\User\Events\UserDeletedEvent;
use OCP\User\GetQuotaEvent;
use OCP\UserInterface;
use OCP\Util;
use Psr\Log\LoggerInterface;

class User implements IUser {
	private const string CONFIG_KEY_MANAGERS = 'manager';

	private IConfig $config;
	private IUserConfig $userConfig;
	private IURLGenerator $urlGenerator;
	private IAssertion $assertion;
	protected ?IAccountManager $accountManager = null;

	/** @var ?non-empty-string $displayName */
	private ?string $displayName = null;
	private ?bool $enabled = null;
	private ?string $home = null;

	private ?int $lastLogin = null;
	private ?int $firstLogin = null;
	private ?IAvatarManager $avatarManager = null;

	public function __construct(
		/** @var non-empty-string $uid */
		private string $uid,
		private ?UserInterface $backend,
		private IEventDispatcher $dispatcher,
		?IConfig $config = null,
		?IUserConfig $userConfig = null,
		?IURLGenerator $urlGenerator = null,
		?IAssertion $assertion = null,
	) {
		$this->config = $config ?? Server::get(IConfig::class);
		$this->userConfig = $userConfig ?? Server::get(IUserConfig::class);
		$this->urlGenerator = $urlGenerator ?? Server::get(IURLGenerator::class);
		$this->assertion = $assertion ?? Server::get(IAssertion::class);
	}

	#[\Override]
	public function getUID(): string {
		return $this->uid;
	}

	/**
	 * Get the display name for the user, if no specific display name is set it will fallback to the user id
	 */
	#[\Override]
	public function getDisplayName(): string {
		if ($this->displayName === null) {
			$displayName = '';
			if ($this->backend && $this->backend->implementsActions(Backend::GET_DISPLAYNAME)) {
				// get display name and strip whitespace from the beginning and end of it
				$backendDisplayName = $this->backend->getDisplayName($this->uid);
				if (is_string($backendDisplayName)) {
					$displayName = trim($backendDisplayName);
				}
			}

			if (!empty($displayName)) {
				$this->displayName = $displayName;
			} else {
				$this->displayName = $this->uid;
			}
		}
		return $this->displayName;
	}

	/**
	 * Set the display name for the user.
	 *
	 * @param string $displayName
	 *
	 * @since 25.0.0 Throw InvalidArgumentException
	 * @throws \InvalidArgumentException
	 */
	#[\Override]
	public function setDisplayName($displayName): bool {
		$displayName = trim($displayName);
		$oldDisplayName = $this->getDisplayName();
		if ($this->backend->implementsActions(Backend::SET_DISPLAYNAME) && !empty($displayName) && $displayName !== $oldDisplayName) {
			/** @var ISetDisplayNameBackend $backend */
			$backend = $this->backend;
			$result = $backend->setDisplayName($this->uid, $displayName);
			if ($result) {
				$this->displayName = $displayName;
				$this->triggerChange('displayName', $displayName, $oldDisplayName);
			}
			return $result !== false;
		}
		return false;
	}

	/**
	 * @inheritDoc
	 */
	#[\Override]
	public function setEMailAddress($mailAddress): void {
		$this->setSystemEMailAddress($mailAddress);
	}

	/**
	 * @inheritDoc
	 */
	#[\Override]
	public function setSystemEMailAddress(string $mailAddress): void {
		$oldMailAddress = $this->getSystemEMailAddress();
		$mailAddress = mb_strtolower(trim($mailAddress));

		if ($mailAddress === '') {
			$this->userConfig->deleteUserConfig($this->uid, 'settings', 'email');
		} else {
			$this->userConfig->setValueString($this->uid, 'settings', 'email', $mailAddress);
		}

		$primaryAddress = $this->getPrimaryEMailAddress();
		if ($primaryAddress === $mailAddress) {
			// on match no dedicated primary settings is necessary
			$this->setPrimaryEMailAddress('');
		}

		if ($oldMailAddress !== strtolower($mailAddress)) {
			$this->triggerChange('eMailAddress', $mailAddress, $oldMailAddress);
		}
	}

	/**
	 * @inheritDoc
	 */
	#[\Override]
	public function setPrimaryEMailAddress(string $mailAddress): void {
		$mailAddress = mb_strtolower(trim($mailAddress));
		if ($mailAddress === '') {
			$this->userConfig->deleteUserConfig($this->uid, 'settings', 'primary_email');
			return;
		}

		$this->ensureAccountManager();
		$account = $this->accountManager->getAccount($this);
		$property = $account->getPropertyCollection(IAccountManager::COLLECTION_EMAIL)
			->getPropertyByValue($mailAddress);

		if ($property === null || $property->getLocallyVerified() !== IAccountManager::VERIFIED) {
			throw new InvalidArgumentException('Only verified emails can be set as primary');
		}
		$this->userConfig->setValueString($this->uid, 'settings', 'primary_email', $mailAddress);
	}

	private function ensureAccountManager() {
		if (!$this->accountManager instanceof IAccountManager) {
			$this->accountManager = Server::get(IAccountManager::class);
		}
	}

	/**
	 * returns the timestamp of the user's last login or 0 if the user did never
	 * login
	 */
	#[\Override]
	public function getLastLogin(): int {
		if ($this->lastLogin === null) {
			$this->lastLogin = $this->userConfig->getValueInt($this->uid, 'login', 'lastLogin');
		}
		return $this->lastLogin;
	}

	/**
	 * returns the timestamp of the user's last login or 0 if the user did never
	 * login
	 */
	#[\Override]
	public function getFirstLogin(): int {
		if ($this->firstLogin === null) {
			$this->firstLogin = $this->userConfig->getValueInt($this->uid, 'login', 'firstLogin');
		}
		return $this->firstLogin;
	}

	/**
	 * updates the timestamp of the most recent login of this user
	 */
	#[\Override]
	public function updateLastLoginTimestamp(): bool {
		$previousLogin = $this->getLastLogin();
		$firstLogin = $this->getFirstLogin();
		$now = time();
		$firstTimeLogin = $previousLogin === 0;

		if ($now - $previousLogin > 60) {
			$this->lastLogin = $now;
			$this->userConfig->setValueInt($this->uid, 'login', 'lastLogin', $this->lastLogin);
		}

		if ($firstLogin === 0) {
			if ($firstTimeLogin) {
				$this->firstLogin = $now;
			} else {
				/* Unknown first login, most likely was before upgrade to Nextcloud 31 */
				$this->firstLogin = -1;
			}
			$this->userConfig->setValueInt($this->uid, 'login', 'firstLogin', $this->firstLogin);
		}

		return $firstTimeLogin;
	}

	/**
	 * Delete the user
	 */
	#[\Override]
	public function delete(): bool {
		if ($this->backend === null) {
			Server::get(LoggerInterface::class)->error('Cannot delete user: No backend set');
			return false;
		}

		$this->dispatcher->dispatchTyped(new BeforeUserDeletedEvent($this));

		// Set delete flag on the user - this is needed to ensure that the user data is removed if there happen any exception in the backend
		// because we can not restore the user meaning we could not rollback to any stable state otherwise.
		$this->config->setUserValue($this->uid, 'core', 'deleted', 'true');
		// We also need to backup the home path as this can not be reconstructed later if the original backend uses custom home paths
		$this->userConfig->setValueString($this->uid, 'core', 'deleted.home-path', $this->getHome());

		// Try to delete the user on the backend
		$result = $this->backend->deleteUser($this->uid);
		if ($result === false) {
			// The deletion was aborted or something else happened, we are in a defined state, so remove the delete flag
			$this->userConfig->deleteUserConfig($this->uid, 'core', 'deleted');
			return false;
		}

		// We have to delete the user from all groups
		$groupManager = Server::get(IGroupManager::class);
		foreach ($groupManager->getUserGroupIds($this) as $groupId) {
			$group = $groupManager->get($groupId);
			if ($group) {
				$this->dispatcher->dispatchTyped(new BeforeUserRemovedEvent($group, $this));
				$group->removeUser($this);
				$this->dispatcher->dispatchTyped(new UserRemovedEvent($group, $this));
			}
		}

		$commentsManager = Server::get(ICommentsManager::class);
		$commentsManager->deleteReferencesOfActor('users', $this->uid);
		$commentsManager->deleteReadMarksFromUser($this);

		$avatarManager = Server::get(AvatarManager::class);
		$avatarManager->deleteUserAvatar($this->uid);

		$credentialsManager = Server::get(ICredentialsManager::class);
		$credentialsManager->erase($this->uid);

		$notificationManager = Server::get(INotificationManager::class);
		$notification = $notificationManager->createNotification();
		$notification->setUser($this->uid);
		$notificationManager->markProcessed($notification);

		$accountManager = Server::get(AccountManager::class);
		$accountManager->deleteUser($this);

		$database = Server::get(IDBConnection::class);
		try {
			// We need to create a transaction to make sure we are in a defined state
			// because if all user values are removed also the flag is gone, but if an exception happens (e.g. database lost connection on the set operation)
			// exactly here we are in an undefined state as the data is still present but the user does not exist on the system anymore.
			$database->beginTransaction();
			// Remove all user settings
			$this->userConfig->deleteAllUserConfig($this->uid);
			// But again set flag that this user is about to be deleted
			$this->config->setUserValue($this->uid, 'core', 'deleted', 'true');
			$this->userConfig->setValueString($this->uid, 'core', 'deleted.home-path', $this->getHome());
			// Commit the transaction so we are in a defined state: either the preferences are removed or an exception occurred but the delete flag is still present
			$database->commit();
		} catch (\Throwable $e) {
			$database->rollback();
			throw $e;
		}

		$this->dispatcher->dispatchTyped(new UserDeletedEvent($this));

		// Finally we can unset the delete flag and all other states
		$this->userConfig->deleteAllUserConfig($this->uid);

		return true;
	}

	/**
	 * Set the password of the user
	 *
	 * @param string $password
	 * @param string $recoveryPassword for the encryption app to reset encryption keys
	 */
	#[\Override]
	public function setPassword($password, $recoveryPassword = null): bool {
		$this->dispatcher->dispatchTyped(new BeforePasswordUpdatedEvent($this, $password, $recoveryPassword));
		if ($this->backend->implementsActions(Backend::SET_PASSWORD)) {
			/** @var ISetPasswordBackend $backend */
			$backend = $this->backend;
			$result = $backend->setPassword($this->uid, $password);

			if ($result !== false) {
				$this->dispatcher->dispatchTyped(new PasswordUpdatedEvent($this, $password, $recoveryPassword));
			}

			return !($result === false);
		} else {
			return false;
		}
	}

	#[\Override]
	public function getPasswordHash(): ?string {
		if (!($this->backend instanceof IPasswordHashBackend)) {
			return null;
		}
		return $this->backend->getPasswordHash($this->uid);
	}

	#[\Override]
	public function setPasswordHash(string $passwordHash): bool {
		if (!($this->backend instanceof IPasswordHashBackend)) {
			return false;
		}
		return $this->backend->setPasswordHash($this->uid, $passwordHash);
	}

	/**
	 * Get the users home folder to mount
	 */
	#[\Override]
	public function getHome(): string {
		if (!$this->home) {
			/** @psalm-suppress UndefinedInterfaceMethod Once we get rid of the legacy implementsActions, psalm won't complain anymore */
			if (($this->backend instanceof IGetHomeBackend || $this->backend->implementsActions(Backend::GET_HOME)) && $home = $this->backend->getHome($this->uid)) {
				$this->home = $home;
			} else {
				$this->home = $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data') . '/' . $this->uid;
			}
		}
		return $this->home;
	}

	/**
	 * Get the name of the backend class the user is connected with
	 */
	#[\Override]
	public function getBackendClassName(): string {
		if ($this->backend instanceof IUserBackend) {
			return $this->backend->getBackendName();
		}
		return get_class($this->backend);
	}

	#[\Override]
	public function getBackend(): ?UserInterface {
		return $this->backend;
	}

	#[\Override]
	public function canChangeAvatar(): bool {
		return $this->canEditProperty(IAccountManager::PROPERTY_AVATAR);
	}

	#[\Override]
	public function canChangePassword(): bool {
		return $this->backend->implementsActions(Backend::SET_PASSWORD);
	}

	#[\Override]
	public function canChangeDisplayName(): bool {
		return $this->canEditProperty(IAccountManager::PROPERTY_DISPLAYNAME);
	}

	#[\Override]
	public function canChangeEmail(): bool {
		return $this->canEditProperty(IAccountManager::PROPERTY_EMAIL);
	}

	/**
	 * @param IAccountManager::PROPERTY_*|IAccountManager::COLLECTION_* $property
	 */
	#[\Override]
	public function canEditProperty(string $property): bool {
		if ($this->backend instanceof IPropertyPermissionBackend) {
			$permission = $this->backend->canEditProperty($this->uid, $property);
			if (!$permission) {
				return false;
			}
		}
		switch ($property) {
			case IAccountManager::PROPERTY_DISPLAYNAME:
				if (!$this->config->getSystemValueBool('allow_user_to_change_display_name', true)) {
					return false;
				}
				return $this->backend->implementsActions(Backend::SET_DISPLAYNAME);
			case IAccountManager::PROPERTY_AVATAR:
				if ($this->backend instanceof IProvideAvatarBackend || $this->backend->implementsActions(Backend::PROVIDE_AVATAR)) {
					/** @var IProvideAvatarBackend $backend */
					$backend = $this->backend;
					return $backend->canChangeAvatar($this->uid);
				}
				return true;
			case IAccountManager::PROPERTY_EMAIL:
				return $this->config->getSystemValueBool('allow_user_to_change_email', $this->config->getSystemValueBool('allow_user_to_change_display_name', true));
			default:
				return true;
		}
	}

	/**
	 * Check if the user is enabled
	 */
	#[\Override]
	public function isEnabled(): bool {
		$queryDatabaseValue = function (): bool {
			if ($this->enabled === null) {
				// FIXME Should we short-circuit userConfig here to avoid loading the whole config of a user to check enabled?
				$this->enabled = $this->userConfig->getValueBool($this->uid, 'core', 'enabled', true);
			}
			return $this->enabled;
		};
		if ($this->backend instanceof IProvideEnabledStateBackend) {
			return $this->backend->isUserEnabled($this->uid, $queryDatabaseValue);
		} else {
			return $queryDatabaseValue();
		}
	}

	/**
	 * set the enabled status for the user
	 */
	#[\Override]
	public function setEnabled(bool $enabled = true): void {
		$oldStatus = $this->isEnabled();
		$setDatabaseValue = function (bool $enabled): void {
			$this->config->setUserValue($this->uid, 'core', 'enabled', $enabled ? 'true' : 'false');
			$this->enabled = $enabled;
		};

		if ($oldStatus === false && $enabled === true) {
			$this->assertion->createUserIsLegit();
		}

		if ($this->backend instanceof IProvideEnabledStateBackend) {
			$queryDatabaseValue = function (): bool {
				if ($this->enabled === null) {
					$this->enabled = $this->userConfig->getValueBool($this->uid, 'core', 'enabled', true);
				}
				return $this->enabled;
			};
			$enabled = $this->backend->setUserEnabled($this->uid, $enabled, $queryDatabaseValue, $setDatabaseValue);
			if ($oldStatus !== $enabled) {
				$this->triggerChange('enabled', $enabled, $oldStatus);
			}
		} elseif ($oldStatus !== $enabled) {
			$setDatabaseValue($enabled);
			$this->triggerChange('enabled', $enabled, $oldStatus);
		}
	}

	/**
	 * Get the users email address
	 *
	 * @since 9.0.0
	 */
	#[\Override]
	public function getEMailAddress(): ?string {
		return $this->getPrimaryEMailAddress() ?? $this->getSystemEMailAddress();
	}

	#[\Override]
	public function getSystemEMailAddress(): ?string {
		$email = $this->userConfig->getValueString($this->uid, 'settings', 'email', '');
		return $email ? mb_strtolower(trim($email)) : null;
	}

	#[\Override]
	public function getPrimaryEMailAddress(): ?string {
		$email = $this->userConfig->getValueString($this->uid, 'settings', 'primary_email', '');
		return $email ? mb_strtolower(trim($email)) : null;
	}

	/**
	 * get the users' quota
	 *
	 * @since 9.0.0
	 */
	#[\Override]
	public function getQuota(): string {
		// allow apps to modify the user quota by hooking into the event
		$event = new GetQuotaEvent($this);
		$this->dispatcher->dispatchTyped($event);
		$overwriteQuota = $event->getQuota();
		if ($overwriteQuota) {
			$quota = $overwriteQuota;
		} else {
			$quota = $this->userConfig->getValueString($this->uid, 'files', 'quota', 'default');
		}
		if ($quota === 'default') {
			$quota = $this->config->getAppValue('files', 'default_quota', 'none');

			// if unlimited quota is not allowed => avoid getting 'unlimited' as default_quota fallback value
			// use the first preset instead
			$allowUnlimitedQuota = $this->config->getAppValue('files', 'allow_unlimited_quota', '1') === '1';
			if (!$allowUnlimitedQuota) {
				$presets = $this->config->getAppValue('files', 'quota_preset', '1 GB, 5 GB, 10 GB');
				$presets = array_filter(array_map('trim', explode(',', $presets)));
				$quotaPreset = array_values(array_diff($presets, ['default', 'none']));
				if (count($quotaPreset) > 0) {
					$quota = $this->config->getAppValue('files', 'default_quota', $quotaPreset[0]);
				}
			}
		}
		return $quota;
	}

	#[\Override]
	public function getQuotaBytes(): int|float {
		$quota = $this->getQuota();
		if ($quota === 'none') {
			return FileInfo::SPACE_UNLIMITED;
		}

		$bytes = Util::computerFileSize($quota);
		if ($bytes === false) {
			return FileInfo::SPACE_UNKNOWN;
		}
		return $bytes;
	}

	/**
	 * Set the users' quota
	 *
	 * @param string $quota
	 * @throws InvalidArgumentException
	 * @since 9.0.0
	 */
	#[\Override]
	public function setQuota($quota): void {
		$oldQuota = $this->userConfig->getValueString($this->uid, 'files', 'quota', '');
		if ($quota !== 'none' && $quota !== 'default') {
			$bytesQuota = Util::computerFileSize($quota);
			if ($bytesQuota === false) {
				throw new InvalidArgumentException('Failed to set quota to invalid value ' . $quota);
			}
			$quota = Util::humanFileSize($bytesQuota);
		}
		if ($quota !== $oldQuota) {
			$this->userConfig->setValueString($this->uid, 'files', 'quota', $quota);
			$this->triggerChange('quota', $quota, $oldQuota);
		}

		// Refresh the quota cache
		\OC_Helper::clearStorageInfo('/' . $this->uid . '/files');
		$root = Server::get(IRootFolder::class);
		$userFolder = $root->getUserFolder($this->uid);
		$userFolder->getUserQuota(false);
	}

	#[\Override]
	public function getManagerUids(): array {
		// The lead of the user's department wins over a manager set by hand
		$departmentManager = Server::get(DepartmentLeads::class)->getManagerUid($this->uid, $this->getDepartments());
		if ($departmentManager !== null) {
			return [$departmentManager];
		}
		return $this->userConfig->getValueArray(
			$this->uid,
			'settings',
			self::CONFIG_KEY_MANAGERS,
			[]
		);
	}

	#[\Override]
	public function setManagerUids(array $uids): void {
		$oldUids = $this->getManagerUids();
		$this->userConfig->setValueArray(
			$this->uid,
			'settings',
			self::CONFIG_KEY_MANAGERS,
			$uids,
		);
		$this->triggerManagersChange($oldUids);
	}

	#[\Override]
	public function getDepartments(): array {
		return DepartmentLeads::normalize($this->userConfig->getValueArray($this->uid, 'settings', DepartmentLeads::CONFIG_KEY_DEPARTMENTS, []));
	}

	#[\Override]
	public function setDepartments(array $departments): void {
		$departments = DepartmentLeads::normalize($departments);
		$oldDepartments = $this->getDepartments();
		if ($departments === $oldDepartments) {
			return;
		}

		$oldManagers = $this->getManagerUids();
		$this->storePaths(DepartmentLeads::CONFIG_KEY_DEPARTMENTS, $departments);
		$this->triggerChange('departments', $departments, $oldDepartments);
		$this->triggerManagersChange($oldManagers);
	}

	#[\Override]
	public function getManagedDepartments(): array {
		return DepartmentLeads::normalize($this->userConfig->getValueArray($this->uid, 'settings', DepartmentLeads::CONFIG_KEY_MANAGED, []));
	}

	#[\Override]
	public function setManagedDepartments(array $departments): void {
		$departments = DepartmentLeads::normalize($departments);
		$oldDepartments = $this->getManagedDepartments();
		if ($departments === $oldDepartments) {
			return;
		}

		// The manager of everyone working below these departments may change
		$leads = Server::get(DepartmentLeads::class);
		$userManager = Server::get(IUserManager::class);
		$members = $leads->getMembersBelow([...$departments, ...$oldDepartments]);
		$oldManagers = [];
		foreach ($members as $uid) {
			$oldManagers[$uid] = $userManager->get($uid)?->getManagerUids() ?? [];
		}

		$this->storePaths(DepartmentLeads::CONFIG_KEY_MANAGED, $departments);
		$leads->reset();
		$this->triggerChange('managedDepartments', $departments, $oldDepartments);

		foreach ($oldManagers as $uid => $managers) {
			$member = $userManager->get((string)$uid);
			if ($member !== null && $member->getManagerUids() !== $managers) {
				$this->dispatcher->dispatchTyped(new UserChangedEvent($member, 'managers', $member->getManagerUids(), $managers));
			}
		}
	}

	/**
	 * @param list<list<string>> $paths
	 */
	private function storePaths(string $key, array $paths): void {
		if ($paths === []) {
			$this->userConfig->deleteUserConfig($this->uid, 'settings', $key);
		} else {
			$this->userConfig->setValueArray($this->uid, 'settings', $key, $paths);
		}
	}

	/**
	 * @param string[] $oldManagers
	 */
	private function triggerManagersChange(array $oldManagers): void {
		$managers = $this->getManagerUids();
		if ($managers !== $oldManagers) {
			$this->triggerChange('managers', $managers, $oldManagers);
		}
	}

	/**
	 * get the avatar image if it exists
	 *
	 * @param int $size
	 * @since 9.0.0
	 */
	#[\Override]
	public function getAvatarImage($size): ?IImage {
		// delay the initialization
		if (is_null($this->avatarManager)) {
			$this->avatarManager = Server::get(IAvatarManager::class);
		}

		$avatar = $this->avatarManager->getAvatar($this->uid);
		$image = $avatar->get($size);
		if ($image) {
			return $image;
		}

		return null;
	}

	/**
	 * get the federation cloud id
	 *
	 * @since 9.0.0
	 */
	#[\Override]
	public function getCloudId(): string {
		$uid = $this->getUID();
		$server = rtrim($this->urlGenerator->getAbsoluteURL('/'), '/');
		if (str_ends_with($server, '/index.php')) {
			$server = substr($server, 0, -10);
		}
		$server = $this->removeProtocolFromUrl($server);
		return $uid . '@' . $server;
	}

	private function removeProtocolFromUrl(string $url): string {
		if (str_starts_with($url, 'https://')) {
			return substr($url, strlen('https://'));
		}

		return $url;
	}

	public function triggerChange($feature, $value = null, $oldValue = null): void {
		$this->dispatcher->dispatchTyped(new UserChangedEvent($this, $feature, $value, $oldValue));
	}
}
