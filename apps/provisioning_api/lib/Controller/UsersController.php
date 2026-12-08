<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Provisioning_API\Controller;

use InvalidArgumentException;
use OC\AppFramework\Http\PaginationTrait;
use OC\Authentication\Token\RemoteWipe;
use OC\Files\Filesystem;
use OC\Group\DisplayNameCache as GroupDisplayNameCache;
use OC\Group\Group;
use OC\KnownUser\KnownUserService;
use OC\User\Backend;
use OCA\Provisioning_API\ResponseDefinitions;
use OCA\Settings\Mailer\NewUserMailHelper;
use OCA\Settings\Settings\Admin\Users;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\IAccountProperty;
use OCP\Accounts\PropertyDoesNotExistException;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoSubAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\Config\IUserConfig;
use OCP\Config\ValueType;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IRootFolder;
use OCP\Group\ISubAdmin;
use OCP\HintException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IPhoneNumberUtil;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\Events\GenerateSecurePasswordEvent;
use OCP\Security\ISecureRandom;
use OCP\User\Backend\ISetDisplayNameBackend;
use OCP\Util;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type Provisioning_APIGroupDetails from ResponseDefinitions
 * @psalm-import-type Provisioning_APIUserDetails from ResponseDefinitions
 * @psalm-import-type Provisioning_APIUserDetailsGroupDisplayname from ResponseDefinitions
 */
class UsersController extends AUserDataOCSController {
	use PaginationTrait;

	/** Account fields whose changes are already audited through UserChangedEvent or PasswordUpdatedEvent */
	private const FIELDS_AUDITED_BY_CORE = [
		self::USER_FIELD_PASSWORD,
		self::USER_FIELD_DISPLAYNAME,
		self::USER_FIELD_QUOTA,
		self::USER_FIELD_MANAGER,
		IAccountManager::PROPERTY_DISPLAYNAME,
		IAccountManager::PROPERTY_EMAIL,
	];

	private IL10N $l10n;

	public function __construct(
		string $appName,
		IRequest $request,
		IUserManager $userManager,
		IConfig $config,
		IGroupManager $groupManager,
		IUserSession $userSession,
		IAccountManager $accountManager,
		ISubAdmin $subAdminManager,
		IFactory $l10nFactory,
		IRootFolder $rootFolder,
		private IURLGenerator $urlGenerator,
		private LoggerInterface $logger,
		private NewUserMailHelper $newUserMailHelper,
		private ISecureRandom $secureRandom,
		private RemoteWipe $remoteWipe,
		private KnownUserService $knownUserService,
		private IEventDispatcher $eventDispatcher,
		private IPhoneNumberUtil $phoneNumberUtil,
		private IAppManager $appManager,
		private IAppConfig $appConfig,
		GroupDisplayNameCache $groupDisplayNameCache,
		private IUserConfig $userConfig,
	) {
		parent::__construct(
			$appName,
			$request,
			$userManager,
			$config,
			$groupManager,
			$userSession,
			$accountManager,
			$subAdminManager,
			$l10nFactory,
			$rootFolder,
			$groupDisplayNameCache,
		);

		$this->l10n = $l10nFactory->get($appName);
	}

	/**
	 * Get the names of all the teams users work in, to suggest them when editing a user
	 *
	 * @return DataResponse<Http::STATUS_OK, array{teams: list<string>}, array{}>
	 *
	 * 200: Team names returned
	 */
	#[NoAdminRequired]
	public function getTeams(): DataResponse {
		// one spelling per name, so suggestions steer towards the existing one
		$teams = [];
		foreach ($this->userConfig->getValuesByUsers('settings', 'teams', ValueType::ARRAY) as $userTeams) {
			foreach (is_array($userTeams) ? $userTeams : [] as $team) {
				if (is_string($team)) {
					$teams[mb_strtolower($team)] ??= $team;
				}
			}
		}
		ksort($teams, SORT_NATURAL);

		return new DataResponse(['teams' => array_values($teams)]);
	}

	/**
	 * Get a list of users
	 *
	 * @param string $search Text to search for
	 * @param int|null $limit Limit the amount of groups returned
	 * @param int $offset Offset for searching for groups
	 * @return DataResponse<Http::STATUS_OK, array{users: list<string>}, array{Link?: string}>
	 *
	 * 200: Users returned
	 */
	#[NoAdminRequired]
	public function getUsers(string $search = '', ?int $limit = null, int $offset = 0): DataResponse {
		$user = $this->userSession->getUser();
		$users = [];

		// Admin? Or SubAdmin?
		$uid = $user->getUID();
		$subAdminManager = $this->groupManager->getSubAdmin();
		$isAdmin = $this->groupManager->isAdmin($uid);
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($uid);
		if ($isAdmin || $isDelegatedAdmin) {
			$users = $this->userManager->search($search, $limit, $offset);
		} elseif ($subAdminManager->isSubAdmin($user)) {
			$subAdminOfGroups = $subAdminManager->getSubAdminsGroups($user);
			foreach ($subAdminOfGroups as $key => $group) {
				$subAdminOfGroups[$key] = $group->getGID();
			}

			$users = [];
			foreach ($subAdminOfGroups as $group) {
				$users = array_merge($users, $this->groupManager->displayNamesInGroup($group, $search, $limit, $offset));
			}
		}

		/** @var list<string> $users */
		$users = array_keys($users);

		$headers = $this->buildOffsetNextPageLinkHeader($users, [
			'search' => $search,
		], $limit, $offset);
		return new DataResponse([
			'users' => $users
		], headers: $headers);
	}

	/**
	 * Get a list of users and their details
	 *
	 * @param string $search Text to search for
	 * @param int|null $limit Limit the amount of groups returned
	 * @param int $offset Offset for searching for groups
	 * @param bool|null $enabled Only return users with this enabled state, or all users if null. Use the `Link` header for the next page offset
	 * @return DataResponse<Http::STATUS_OK, array{users: array<string, Provisioning_APIUserDetails|array{id: string}>, groups: list<Provisioning_APIUserDetailsGroupDisplayname>}, array{Link?: string}>
	 *
	 * 200: Users details returned
	 */
	#[NoAdminRequired]
	public function getUsersDetails(string $search = '', ?int $limit = null, int $offset = 0, ?bool $enabled = null): DataResponse {
		$currentUser = $this->userSession->getUser();
		$users = [];
		$hasMore = null;
		$nextOffset = null;

		// Admin? Or SubAdmin?
		$uid = $currentUser->getUID();
		$subAdminManager = $this->groupManager->getSubAdmin();
		$isAdmin = $this->groupManager->isAdmin($uid);
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($uid);
		if ($isAdmin || $isDelegatedAdmin) {
			$searchUsers = fn (?int $limit, int $offset): array => $this->userManager->search($search, $limit, $offset);
			if ($enabled !== null) {
				[$users, $nextOffset, $hasMore] = $this->searchFilteredUsers(
					$searchUsers,
					$limit,
					$offset,
					enabled: $enabled,
				);
				$users = array_map(fn (IUser $user): string => $user->getUID(), $users);
			} else {
				$users = $searchUsers($limit, $offset);
				$users = array_keys($users);
			}
		} elseif ($subAdminManager->isSubAdmin($currentUser)) {
			if ($enabled !== null) {
				$users = [];
				/* The groups are searched together, so offset and limit are applied to the combined list */
				$tempLimit = ($limit === null ? null : $limit + $offset);
				foreach ($subAdminManager->getSubAdminsGroups($currentUser) as $group) {
					foreach ($group->searchUsers($search) as $user) {
						if ($user->isEnabled() === $enabled) {
							$users[$user->getUID()] = $user->getUID();
						}
					}
					if (($tempLimit !== null) && (count($users) >= $tempLimit)) {
						break;
					}
				}
				$users = array_slice(array_values($users), $offset, $limit);
			} else {
				$subAdminOfGroups = $subAdminManager->getSubAdminsGroups($currentUser);
				foreach ($subAdminOfGroups as $key => $group) {
					$subAdminOfGroups[$key] = $group->getGID();
				}

				$users = [];
				foreach ($subAdminOfGroups as $group) {
					$users[] = array_keys($this->groupManager->displayNamesInGroup($group, $search, $limit, $offset));
				}
				$users = array_merge(...$users);
			}
		}

		$usersDetails = [];
		foreach ($users as $userId) {
			$userId = (string)$userId;
			try {
				$userData = $this->getUserData($userId);
			} catch (OCSNotFoundException $e) {
				// We still want to return all other accounts, but this one was removed from the backends
				// yet they are still in our database. Might be a LDAP remnant.
				$userData = null;
				$this->logger->warning('Found one enabled account that is removed from its backend, but still exists in Nextcloud database', ['accountId' => $userId]);
			}
			// Do not insert empty entry
			if ($userData !== null) {
				$usersDetails[$userId] = $userData;
			} else {
				// Logged user does not have permissions to see this user
				// only showing its id
				$usersDetails[$userId] = ['id' => $userId];
			}
		}

		$params = [
			'search' => $search,
			'enabled' => $enabled
		];
		$headers = $this->buildOffsetNextPageLinkHeader($hasMore ?? $users, $params, $limit, $offset, $nextOffset);
		return new DataResponse([
			'users' => $usersDetails,
			'groups' => $this->findGroupsWithDisplayname($usersDetails),
		], headers: $headers);
	}

	/**
	 * Get the list of disabled users and their details
	 *
	 * @param string $search Text to search for
	 * @param ?int $limit Limit the amount of users returned
	 * @param int $offset Offset
	 * @return DataResponse<Http::STATUS_OK, array{users: array<string, Provisioning_APIUserDetails|array{id: string}>}, array{Link?: string}>
	 *
	 * 200: Disabled users details returned
	 */
	#[NoAdminRequired]
	public function getDisabledUsersDetails(string $search = '', ?int $limit = null, int $offset = 0): DataResponse {
		$currentUser = $this->userSession->getUser();
		if ($currentUser === null) {
			return new DataResponse(['users' => []]);
		}
		if ($limit !== null && $limit < 0) {
			throw new InvalidArgumentException("Invalid limit value: $limit");
		}
		if ($offset < 0) {
			throw new InvalidArgumentException("Invalid offset value: $offset");
		}

		$users = [];

		// Admin? Or SubAdmin?
		$uid = $currentUser->getUID();
		$subAdminManager = $this->groupManager->getSubAdmin();
		$isAdmin = $this->groupManager->isAdmin($uid);
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($uid);
		if ($isAdmin || $isDelegatedAdmin) {
			$users = $this->userManager->getDisabledUsers($limit, $offset, $search);
			$users = array_map(fn (IUser $user): string => $user->getUID(), $users);
		} elseif ($subAdminManager->isSubAdmin($currentUser)) {
			$subAdminOfGroups = $subAdminManager->getSubAdminsGroups($currentUser);

			$users = [];
			/* We have to handle offset ourselve for correctness */
			$tempLimit = ($limit === null ? null : $limit + $offset);
			foreach ($subAdminOfGroups as $group) {
				$users = array_unique(array_merge(
					$users,
					array_map(
						fn (IUser $user): string => $user->getUID(),
						array_filter(
							$group->searchUsers($search),
							fn (IUser $user): bool => !$user->isEnabled()
						)
					)
				));
				if (($tempLimit !== null) && (count($users) >= $tempLimit)) {
					break;
				}
			}
			$users = array_slice($users, $offset, $limit);
		}

		$usersDetails = [];
		foreach ($users as $userId) {
			try {
				$userData = $this->getUserData($userId);
			} catch (OCSNotFoundException $e) {
				// We still want to return all other accounts, but this one was removed from the backends
				// yet they are still in our database. Might be a LDAP remnant.
				$userData = null;
				$this->logger->warning('Found one disabled account that was removed from its backend, but still exists in Nextcloud database', ['accountId' => $userId]);
			}
			// Do not insert empty entry
			if ($userData !== null) {
				$usersDetails[$userId] = $userData;
			} else {
				// Currently logged in user does not have permissions to see this user
				// only showing its id
				$usersDetails[$userId] = ['id' => $userId];
			}
		}

		$headers = $this->buildOffsetNextPageLinkHeader($users, [
			'search' => $search,
		], $limit, $offset);
		return new DataResponse([
			'users' => $usersDetails
		], headers: $headers);
	}

	/**
	 * Gets the list of users sorted by lastLogin, from most recent to least recent
	 *
	 * @param string $search Text to search for
	 * @param ?int $limit Limit the amount of users returned
	 * @param int $offset Offset
	 * @param bool|null $enabled Only return users with this enabled state, or all users if null. Use the `Link` header for the next page offset
	 * @return DataResponse<Http::STATUS_OK, array{users: array<string, Provisioning_APIUserDetails|array{id: string}>}, array{Link?: string}>
	 *
	 * 200: Users details returned based on last logged in information
	 */
	#[AuthorizedAdminSetting(settings: Users::class)]
	public function getLastLoggedInUsers(
		string $search = '',
		?int $limit = null,
		int $offset = 0,
		?bool $enabled = null,
	): DataResponse {
		$currentUser = $this->userSession->getUser();
		if ($currentUser === null) {
			return new DataResponse(['users' => []]);
		}
		if ($limit !== null && $limit < 0) {
			throw new InvalidArgumentException("Invalid limit value: $limit");
		}
		if ($offset < 0) {
			throw new InvalidArgumentException("Invalid offset value: $offset");
		}

		$users = [];
		$hasMore = null;
		$nextOffset = null;

		// For Admin alone user sorting based on lastLogin. For sub admin and groups this is not supported
		if ($enabled !== null) {
			[$users, $nextOffset, $hasMore] = $this->searchFilteredUsers(
				fn (?int $limit, int $offset): array => array_map(
					fn (string $userId): ?IUser => $this->userManager->get($userId),
					$this->userManager->getLastLoggedInUsers($limit, $offset, $search),
				),
				$limit,
				$offset,
				enabled: $enabled,
			);
			$users = array_map(fn (IUser $user): string => $user->getUID(), $users);
		} else {
			$users = $this->userManager->getLastLoggedInUsers($limit, $offset, $search);
		}

		$usersDetails = [];
		foreach ($users as $userId) {
			try {
				$userData = $this->getUserData($userId);
			} catch (OCSNotFoundException $e) {
				// We still want to return all other accounts, but this one was removed from the backends
				// yet they are still in our database. Might be a LDAP remnant.
				$userData = null;
				$this->logger->warning('Found one account that was removed from its backend, but still exists in Nextcloud database', ['accountId' => $userId]);
			}
			// Do not insert empty entry
			if ($userData !== null) {
				$usersDetails[$userId] = $userData;
			} else {
				// Currently logged-in user does not have permissions to see this user
				// only showing its id
				$usersDetails[$userId] = ['id' => $userId];
			}
		}

		$params = [
			'search' => $search,
			'enabled' => $enabled
		];
		$headers = $this->buildOffsetNextPageLinkHeader($hasMore ?? $users, $params, $limit, $offset, $nextOffset);
		return new DataResponse([
			'users' => $usersDetails
		], headers: $headers);
	}

	/**
	 * Search users by their phone numbers
	 *
	 * @param string $location Location of the phone number (for country code)
	 * @param array<string, list<string>> $search Phone numbers to search for
	 * @return DataResponse<Http::STATUS_OK, array<string, string>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, list<empty>, array{}>
	 *
	 * 200: Users returned
	 * 400: Invalid location
	 */
	#[NoSubAdminRequired]
	#[NoAdminRequired]
	public function searchByPhoneNumbers(string $location, array $search): DataResponse {
		if ($this->phoneNumberUtil->getCountryCodeForRegion($location) === null) {
			// Not a valid region code
			return new DataResponse([], Http::STATUS_BAD_REQUEST);
		}

		/** @var IUser $user */
		$user = $this->userSession->getUser();
		$knownTo = $user->getUID();
		$defaultPhoneRegion = $this->config->getSystemValueString('default_phone_region');

		$normalizedNumberToKey = [];
		foreach ($search as $key => $phoneNumbers) {
			foreach ($phoneNumbers as $phone) {
				$normalizedNumber = $this->phoneNumberUtil->convertToStandardFormat($phone, $location);
				if ($normalizedNumber !== null) {
					$normalizedNumberToKey[$normalizedNumber] = (string)$key;
				}

				if ($defaultPhoneRegion !== '' && $defaultPhoneRegion !== $location && str_starts_with($phone, '0')) {
					// If the number has a leading zero (no country code),
					// we also check the default phone region of the instance,
					// when it's different to the user's given region.
					$normalizedNumber = $this->phoneNumberUtil->convertToStandardFormat($phone, $defaultPhoneRegion);
					if ($normalizedNumber !== null) {
						$normalizedNumberToKey[$normalizedNumber] = (string)$key;
					}
				}
			}
		}

		$phoneNumbers = array_keys($normalizedNumberToKey);

		if (empty($phoneNumbers)) {
			return new DataResponse();
		}

		// Cleanup all previous entries and only allow new matches
		$this->knownUserService->deleteKnownTo($knownTo);

		$userMatches = $this->accountManager->searchUsers(IAccountManager::PROPERTY_PHONE, $phoneNumbers);

		if (empty($userMatches)) {
			return new DataResponse();
		}

		$cloudUrl = rtrim($this->urlGenerator->getAbsoluteURL('/'), '/');
		if (strpos($cloudUrl, 'http://') === 0) {
			$cloudUrl = substr($cloudUrl, strlen('http://'));
		} elseif (strpos($cloudUrl, 'https://') === 0) {
			$cloudUrl = substr($cloudUrl, strlen('https://'));
		}

		$matches = [];
		foreach ($userMatches as $phone => $userId) {
			// Not using the ICloudIdManager as that would run a search for each contact to find the display name in the address book
			$matches[$normalizedNumberToKey[$phone]] = $userId . '@' . $cloudUrl;
			$this->knownUserService->storeIsKnownToUser($knownTo, $userId);
		}

		return new DataResponse($matches);
	}

	/**
	 * @throws OCSException
	 */
	private function createNewUserId(): string {
		$attempts = 0;
		do {
			$uidCandidate = $this->secureRandom->generate(10, ISecureRandom::CHAR_HUMAN_READABLE);
			if (!$this->userManager->userExists($uidCandidate)) {
				return $uidCandidate;
			}
			$attempts++;
		} while ($attempts < 10);
		throw new OCSException($this->l10n->t('Could not create non-existing user ID'), 111);
	}

	/**
	 * Create a new user
	 *
	 * @param string $userid ID of the user
	 * @param string $password Password of the user
	 * @param string $displayName Display name of the user
	 * @param string $email Email of the user
	 * @param list<string> $groups Groups of the user
	 * @param list<string> $subadmin Groups where the user is subadmin
	 * @param string $quota Quota of the user
	 * @param string $language Language of the user
	 * @param ?string $manager Manager of the user
	 * @return DataResponse<Http::STATUS_OK, array{id: string}, array{}>
	 * @throws OCSException
	 * @throws OCSForbiddenException Missing permissions to make user subadmin
	 *
	 * 200: User added successfully
	 */
	#[PasswordConfirmationRequired]
	#[NoAdminRequired]
	public function addUser(
		string $userid,
		string $password = '',
		string $displayName = '',
		string $email = '',
		array $groups = [],
		array $subadmin = [],
		string $quota = '',
		string $language = '',
		?string $manager = null,
	): DataResponse {
		$user = $this->userSession->getUser();
		$isAdmin = $this->groupManager->isAdmin($user->getUID());
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($user->getUID());
		$subAdminManager = $this->groupManager->getSubAdmin();

		if (empty($userid) && $this->config->getAppValue('core', 'newUser.generateUserID', 'no') === 'yes') {
			$userid = $this->createNewUserId();
		}

		if ($this->userManager->userExists($userid)) {
			$this->logger->error('Failed addUser attempt: User already exists.', ['app' => 'ocs_api']);
			throw new OCSException($this->l10n->t('User already exists'), 102);
		}

		if ($groups !== []) {
			foreach ($groups as $group) {
				if (!$this->groupManager->groupExists($group)) {
					throw new OCSException($this->l10n->t('Group %1$s does not exist', [$group]), 104);
				}
				if (!$isAdmin && !($isDelegatedAdmin && $group !== 'admin') && !$subAdminManager->isSubAdminOfGroup($user, $this->groupManager->get($group))) {
					throw new OCSException($this->l10n->t('Insufficient privileges for group %1$s', [$group]), 105);
				}
			}
		} else {
			if (!$isAdmin && !$isDelegatedAdmin) {
				throw new OCSException($this->l10n->t('No group specified (required for sub-admins)'), 106);
			}
		}

		$subadminGroups = [];
		if ($subadmin !== []) {
			foreach ($subadmin as $groupid) {
				$group = $this->groupManager->get($groupid);
				// Check if group exists
				if ($group === null) {
					throw new OCSException($this->l10n->t('Sub-admin group does not exist'), 109);
				}
				// Check if trying to make subadmin of admin group
				if ($group->getGID() === 'admin') {
					throw new OCSException($this->l10n->t('Cannot create sub-admins for admin group'), 103);
				}
				// Check if has permission to promote subadmins
				if (!$subAdminManager->isSubAdminOfGroup($user, $group) && !$isAdmin && !$isDelegatedAdmin) {
					throw new OCSForbiddenException($this->l10n->t('No permissions to promote sub-admins'));
				}
				$subadminGroups[] = $group;
			}
		}

		$generatePasswordResetToken = false;
		if (strlen($password) > IUserManager::MAX_PASSWORD_LENGTH) {
			throw new OCSException($this->l10n->t('Invalid password value'), 101);
		}
		if ($password === '') {
			if ($email === '') {
				throw new OCSException($this->l10n->t('An email address is required, to send a password link to the user.'), 108);
			}

			$passwordEvent = new GenerateSecurePasswordEvent();
			$this->eventDispatcher->dispatchTyped($passwordEvent);

			$password = $passwordEvent->getPassword();
			if ($password === null) {
				// Fallback: ensure to pass password_policy in any case
				$password = $this->secureRandom->generate(10)
					. $this->secureRandom->generate(1, ISecureRandom::CHAR_UPPER)
					. $this->secureRandom->generate(1, ISecureRandom::CHAR_LOWER)
					. $this->secureRandom->generate(1, ISecureRandom::CHAR_DIGITS)
					. $this->secureRandom->generate(1, ISecureRandom::CHAR_SYMBOLS);
			}
			$generatePasswordResetToken = true;
		}

		$email = mb_strtolower(trim($email));
		if ($email === '' && $this->config->getAppValue('core', 'newUser.requireEmail', 'no') === 'yes') {
			throw new OCSException($this->l10n->t('Required email address was not provided'), 110);
		}

		// Create the user
		try {
			$newUser = $this->userManager->createUser($userid, $password);
			if (!$newUser instanceof IUser) {
				// If the user is not an instance of IUser, it means the user creation failed
				$this->logger->error('Failed addUser attempt: User creation failed.', ['app' => 'ocs_api']);
				throw new OCSException($this->l10n->t('User creation failed'), 111);
			}

			if ($groups !== []) {
				// Make sure we init the Filesystem for the user, in case we need to init some group shares.
				Filesystem::init($newUser, '');
			}

			$this->logger->info('Successful addUser call with userid: ' . $userid, ['app' => 'ocs_api']);
			foreach ($groups as $group) {
				$this->groupManager->get($group)->addUser($newUser);
				$this->logger->info('Added userid ' . $userid . ' to group ' . $group, ['app' => 'ocs_api']);
			}
			foreach ($subadminGroups as $group) {
				$subAdminManager->createSubAdmin($newUser, $group);
			}

			if ($displayName !== '') {
				try {
					$this->editUser($userid, self::USER_FIELD_DISPLAYNAME, $displayName);
				} catch (OCSException $e) {
					if ($newUser instanceof IUser) {
						$newUser->delete();
					}
					throw $e;
				}
			}

			if ($quota !== '') {
				$this->editUser($userid, self::USER_FIELD_QUOTA, $quota);
			}

			if ($language !== '') {
				$this->editUser($userid, self::USER_FIELD_LANGUAGE, $language);
			}

			/**
			 * null -> nothing sent
			 * '' -> unset manager
			 * else -> set manager
			 */
			if ($manager !== null) {
				$this->editUser($userid, self::USER_FIELD_MANAGER, $manager);
			}

			// Send new user mail only if a mail is set
			if ($email !== '') {
				$newUser->setSystemEMailAddress($email);
				if ($this->appConfig->getValueBool('core', 'newUser.sendEmail', true)) {
					try {
						$emailTemplate = $this->newUserMailHelper->generateTemplate($newUser, $generatePasswordResetToken);
						$this->newUserMailHelper->sendMail($newUser, $emailTemplate);
					} catch (\Exception $e) {
						// Mail could be failing hard or just be plain not configured
						// Logging error as it is the hardest of the two
						$this->logger->error(
							"Unable to send the invitation mail to $email",
							[
								'app' => 'ocs_api',
								'exception' => $e,
							]
						);
					}
				}
			}

			return new DataResponse(['id' => $userid]);
		} catch (HintException $e) {
			$this->logger->warning(
				'Failed addUser attempt with hint exception.',
				[
					'app' => 'ocs_api',
					'exception' => $e,
				]
			);
			throw new OCSException($e->getHint(), 107);
		} catch (OCSException $e) {
			$this->logger->warning(
				'Failed addUser attempt with ocs exception.',
				[
					'app' => 'ocs_api',
					'exception' => $e,
				]
			);
			throw $e;
		} catch (InvalidArgumentException $e) {
			$this->logger->error(
				'Failed addUser attempt with invalid argument exception.',
				[
					'app' => 'ocs_api',
					'exception' => $e,
				]
			);
			throw new OCSException($e->getMessage(), 101);
		} catch (\Exception $e) {
			$this->logger->error(
				'Failed addUser attempt with exception.',
				[
					'app' => 'ocs_api',
					'exception' => $e
				]
			);
			throw new OCSException('Bad request', 101);
		}
	}

	/**
	 * Get the details of a user
	 *
	 * @param string $userId ID of the user
	 * @return DataResponse<Http::STATUS_OK, Provisioning_APIUserDetails, array{}>
	 * @throws OCSException
	 *
	 * 200: User returned
	 */
	#[NoAdminRequired]
	#[NoSubAdminRequired]
	public function getUser(string $userId): DataResponse {
		$includeScopes = false;
		$currentUser = $this->userSession->getUser();
		if ($currentUser && $currentUser->getUID() === $userId) {
			$includeScopes = true;
		}

		$data = $this->getUserData($userId, $includeScopes);
		// getUserData returns null if not enough permissions
		if ($data === null) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}
		return new DataResponse($data);
	}

	/**
	 * Get the details of the current user
	 *
	 * @return DataResponse<Http::STATUS_OK, Provisioning_APIUserDetails, array{}>
	 * @throws OCSException
	 *
	 * 200: Current user returned
	 */
	#[NoAdminRequired]
	#[NoSubAdminRequired]
	public function getCurrentUser(): DataResponse {
		$user = $this->userSession->getUser();
		if ($user) {
			/** @var Provisioning_APIUserDetails $data */
			$data = $this->getUserData($user->getUID(), true);
			return new DataResponse($data);
		}

		throw new OCSException('', OCSController::RESPOND_UNAUTHORISED);
	}

	/**
	 * Get a list of fields that are editable for the current user
	 *
	 * @return DataResponse<Http::STATUS_OK, list<string>, array{}>
	 * @throws OCSException
	 *
	 * 200: Editable fields returned
	 */
	#[NoAdminRequired]
	#[NoSubAdminRequired]
	public function getEditableFields(): DataResponse {
		$currentLoggedInUser = $this->userSession->getUser();
		if (!$currentLoggedInUser instanceof IUser) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		return $this->getEditableFieldsForUser($currentLoggedInUser->getUID());
	}

	/**
	 * Get a list of enabled apps for the current user
	 *
	 * @return DataResponse<Http::STATUS_OK, array{apps: list<string>}, array{}>
	 *
	 * 200: Enabled apps returned
	 */
	#[NoAdminRequired]
	public function getEnabledApps(): DataResponse {
		$currentLoggedInUser = $this->userSession->getUser();
		return new DataResponse(['apps' => $this->appManager->getEnabledAppsForUser($currentLoggedInUser)]);
	}

	/**
	 * Get a list of fields that are editable for a user
	 *
	 * @param string $userId ID of the user
	 * @return DataResponse<Http::STATUS_OK, list<string>, array{}>
	 * @throws OCSException
	 *
	 * 200: Editable fields for user returned
	 */
	#[NoAdminRequired]
	#[NoSubAdminRequired]
	public function getEditableFieldsForUser(string $userId): DataResponse {
		$currentLoggedInUser = $this->userSession->getUser();
		if (!$currentLoggedInUser instanceof IUser) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		$permittedFields = [];

		if ($userId !== $currentLoggedInUser->getUID()) {
			$targetUser = $this->userManager->get($userId);
			if (!$targetUser instanceof IUser) {
				throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
			}

			$subAdminManager = $this->groupManager->getSubAdmin();
			$isAdmin = $this->groupManager->isAdmin($currentLoggedInUser->getUID());
			$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($currentLoggedInUser->getUID());
			if (
				!($isAdmin || $isDelegatedAdmin)
				&& !$subAdminManager->isUserAccessible($currentLoggedInUser, $targetUser)
			) {
				throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
			}
		} else {
			$targetUser = $currentLoggedInUser;
		}

		foreach (IAccountManager::ALLOWED_PROPERTIES as $property) {
			if ($property === IAccountManager::PROPERTY_AVATAR) {
				continue;
			}
			if (!$targetUser->canEditProperty($property)) {
				continue;
			}
			$permittedFields[] = $property;
		}

		if ($targetUser->canEditProperty(IAccountManager::COLLECTION_EMAIL)) {
			$permittedFields[] = IAccountManager::COLLECTION_EMAIL;
		}

		return new DataResponse($permittedFields);
	}

	/**
	 * Update multiple values of the user's details
	 *
	 * @param string $userId ID of the user
	 * @param string $collectionName Collection to update
	 * @param string $key Key that will be updated
	 * @param string $value New value for the key
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSException
	 *
	 * 200: User values edited successfully
	 */
	#[PasswordConfirmationRequired]
	#[NoAdminRequired]
	#[NoSubAdminRequired]
	#[UserRateLimit(limit: 5, period: 60)]
	public function editUserMultiValue(
		string $userId,
		string $collectionName,
		string $key,
		string $value,
	): DataResponse {
		$currentLoggedInUser = $this->userSession->getUser();
		if ($currentLoggedInUser === null) {
			throw new OCSException('', OCSController::RESPOND_UNAUTHORISED);
		}

		$targetUser = $this->userManager->get($userId);
		if ($targetUser === null) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		$subAdminManager = $this->groupManager->getSubAdmin();
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($currentLoggedInUser->getUID());
		$isAdminOrSubadmin = $this->groupManager->isAdmin($currentLoggedInUser->getUID())
			|| $subAdminManager->isUserAccessible($currentLoggedInUser, $targetUser);

		$permittedFields = [];
		if ($targetUser->getUID() === $currentLoggedInUser->getUID()) {
			// Editing self (display, email)
			if ($targetUser->canEditProperty(IAccountManager::COLLECTION_EMAIL)) {
				$permittedFields[] = IAccountManager::COLLECTION_EMAIL;
			}
			$permittedFields[] = IAccountManager::COLLECTION_EMAIL . self::SCOPE_SUFFIX;
		} else {
			// Check if admin / subadmin
			if ($isAdminOrSubadmin || $isDelegatedAdmin && !$this->groupManager->isAdmin($targetUser->getUID())) {
				// They have permissions over the user
				$permittedFields[] = IAccountManager::COLLECTION_EMAIL;
			} else {
				// No rights
				throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
			}
		}

		// Check if permitted to edit this field
		if (!in_array($collectionName, $permittedFields, true)) {
			throw new OCSException('', 103);
		}

		switch ($collectionName) {
			case IAccountManager::COLLECTION_EMAIL:
				$userAccount = $this->accountManager->getAccount($targetUser);
				$mailCollection = $userAccount->getPropertyCollection(IAccountManager::COLLECTION_EMAIL);
				if ($value !== '') {
					$value = mb_strtolower(trim($value));
					if ($value !== $key && $mailCollection->getPropertyByValue($value)) {
						throw new OCSException('', 101);
					}
				}
				$mailCollection->removePropertyByValue($key);
				if ($value !== '') {
					$mailCollection->addPropertyWithDefaults($value);
					$property = $mailCollection->getPropertyByValue($value);
					if ($isAdminOrSubadmin && $property && $targetUser->getUID() !== $currentLoggedInUser->getUID()) {
						// mails set by an admin for another user are auto-verified
						$property->setLocallyVerified(IAccountManager::VERIFIED);
					}
				}
				$this->accountManager->updateAccount($userAccount);
				if ($value === '' && $key === $targetUser->getPrimaryEMailAddress()) {
					$targetUser->setPrimaryEMailAddress('');
				}
				break;

			case IAccountManager::COLLECTION_EMAIL . self::SCOPE_SUFFIX:
				$userAccount = $this->accountManager->getAccount($targetUser);
				$mailCollection = $userAccount->getPropertyCollection(IAccountManager::COLLECTION_EMAIL);
				$targetProperty = null;
				foreach ($mailCollection->getProperties() as $property) {
					if ($property->getValue() === $key) {
						$targetProperty = $property;
						break;
					}
				}
				if ($targetProperty instanceof IAccountProperty) {
					try {
						$targetProperty->setScope($value);
						$this->accountManager->updateAccount($userAccount);
					} catch (InvalidArgumentException $e) {
						throw new OCSException('', 102);
					}
				} else {
					throw new OCSException('', 102);
				}
				break;

			default:
				throw new OCSException('', 103);
		}
		$this->auditAccountUpdate($currentLoggedInUser, $targetUser, $collectionName);
		return new DataResponse();
	}

	/**
	 * Update multiple user account fields atomically.
	 * All submitted fields are validated first; if any fail, no changes are applied.
	 *
	 * Unlike editUser (which updates one field at a time via key/value),
	 * this method accepts named fields and applies them all in a single request.
	 *
	 * @param string $userId The user to update
	 * @param string|null $displayName New display name (null = no change)
	 * @param string|null $password New password (null = no change)
	 * @param string|null $email New primary email (null = no change, '' = clear)
	 * @param string|null $quota New quota e.g. "5 GB" (null = no change)
	 * @param string|null $language Language code e.g. "de" (null = no change)
	 * @param string|null $manager Manager user ID (null = no change, '' = clear)
	 * @param list<string>|null $teams Names of the teams the user works in (null = no change, [] = remove all)
	 * @param list<string>|null $reports IDs of the users this user manages (null = no change, [] = remove all)
	 * @param list<string>|null $groups Group IDs to assign (null = no change, [] = remove all)
	 * @param list<string>|null $subadminGroups Subadmin group IDs (null = no change, [] = remove all)
	 * @return DataResponse<Http::STATUS_OK, Provisioning_APIUserDetails, array{}>|DataResponse<Http::STATUS_UNPROCESSABLE_ENTITY, array{errors: array<string, string>}, array{}>
	 * @throws OCSException
	 *
	 * 200: User updated successfully
	 * 422: One or more submitted fields failed validation
	 */
	#[PasswordConfirmationRequired]
	#[NoAdminRequired]
	#[UserRateLimit(limit: 50, period: 600)]
	public function editUserMultiField(
		string $userId,
		?string $displayName = null,
		?string $password = null,
		?string $email = null,
		?string $quota = null,
		?string $language = null,
		?string $manager = null,
		?array $teams = null,
		?array $reports = null,
		?array $groups = null,
		?array $subadminGroups = null,
	): DataResponse {
		$currentLoggedInUser = $this->userSession->getUser();
		if ($currentLoggedInUser === null) {
			throw new OCSException('', OCSController::RESPOND_UNAUTHORISED);
		}

		$targetUser = $this->userManager->get($userId);
		if ($targetUser === null) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		$isSelf = $targetUser->getUID() === $currentLoggedInUser->getUID();
		$isAdmin = $this->groupManager->isAdmin($currentLoggedInUser->getUID());
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($currentLoggedInUser->getUID());
		$subAdminManager = $this->groupManager->getSubAdmin();
		$isSubAdminAccessible = !$isSelf && $subAdminManager->isUserAccessible($currentLoggedInUser, $targetUser);

		$canEditOther = $isAdmin
			|| ($isDelegatedAdmin && !$this->groupManager->isAdmin($targetUser->getUID()))
			|| $isSubAdminAccessible;

		if (!$isSelf && !$canEditOther) {
			// OCSForbiddenException used here (rather than the older OCSException pattern in editUser)
			// because it is semantically correct: the caller is authenticated but lacks permission.
			throw new OCSForbiddenException('Insufficient permissions to edit this user');
		}

		// Sub-admins are limited to the groups they administer, so their group changes are
		// checked against that list instead of the blanket admin one. Both lists are read
		// once here and reused by the validation and the apply phase below.
		$canChangeAllGroups = $isAdmin || $isDelegatedAdmin;
		$currentGroupIds = $groups === null ? [] : $this->groupManager->getUserGroupIds($targetUser);
		$subAdminGids = $groups === null || $canChangeAllGroups
			? []
			: array_map(
				fn (IGroup $group): string => $group->getGID(),
				$subAdminManager->getSubAdminsGroups($currentLoggedInUser),
			);

		// Validate all submitted fields — collect errors before applying anything
		$errors = [];

		if ($displayName !== null) {
			$backend = $targetUser->getBackend();
			if (!$isSelf) {
				$canSetDisplayName = $backend instanceof ISetDisplayNameBackend
					|| ($backend !== null && $backend->implementsActions(Backend::SET_DISPLAYNAME));
			} else {
				$canSetDisplayName = $targetUser->canChangeDisplayName();
			}
			if (!$canSetDisplayName) {
				$errors['displayName'] = $this->l10n->t('Cannot change display name for this user');
			}
		}

		if ($password !== null) {
			if (($error = $this->validatePasswordChange($targetUser, $password)) !== null) {
				$errors['password'] = $error[0];
			}
		}

		if ($email !== null && $email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$errors['email'] = $this->l10n->t('Invalid email address');
		}

		if ($language !== null) {
			$forceLanguage = $this->config->getSystemValue('force_language', false);
			if ($forceLanguage !== false && !$isAdmin && !$isDelegatedAdmin) {
				$errors['language'] = $this->l10n->t('Language change is not allowed on this instance');
			} elseif (!$this->l10nFactory->languageExists(null, $language)) {
				$errors['language'] = $this->l10n->t('Invalid language');
			}
		}

		if ($quota !== null) {
			if (!$canEditOther) {
				$errors['quota'] = $this->l10n->t('Insufficient permissions to change quota');
			} else {
				try {
					$quota = $this->parseAndValidateQuota($quota);
				} catch (\InvalidArgumentException $e) {
					$errors['quota'] = $e->getMessage();
				}
			}
		}

		if ($groups !== null) {
			if (!$canChangeAllGroups && !$isSubAdminAccessible) {
				$errors['groups'] = $this->l10n->t('Insufficient permissions to change groups');
			} else {
				// Only the added groups are checked against the caller's sub-admin groups:
				// the request repeats the memberships it did not touch, and those may well
				// be in groups the caller does not administer.
				$addedGids = $canChangeAllGroups ? [] : array_diff($groups, $currentGroupIds);

				foreach ($groups as $gid) {
					if (!$this->groupManager->groupExists($gid)) {
						$errors['groups'] = $this->l10n->t('Group %s does not exist', [$gid]);
						break;
					}
					if (in_array($gid, $addedGids, true) && !in_array($gid, $subAdminGids, true)) {
						$errors['groups'] = $this->l10n->t('Insufficient privileges for group %1$s', [$gid]);
						break;
					}
				}

				// The account has to stay in at least one group the caller administers,
				// otherwise the sub-admin loses access to it (same rule as removeFromGroup).
				if (!$canChangeAllGroups && !isset($errors['groups']) && array_intersect($groups, $subAdminGids) === []) {
					$errors['groups'] = $this->l10n->t('Not viable to remove user from the last group you are sub-admin of');
				}
			}
		}

		if ($subadminGroups !== null) {
			if (!$isAdmin && !$isDelegatedAdmin) {
				$errors['subadminGroups'] = $this->l10n->t('Insufficient permissions to change sub-admin groups');
			} else {
				foreach ($subadminGroups as $gid) {
					if (!$this->groupManager->groupExists($gid)) {
						$errors['subadminGroups'] = $this->l10n->t('Group %s does not exist', [$gid]);
						break;
					}
				}
			}
		}

		if ($manager !== null && !$canEditOther) {
			$errors['manager'] = $this->l10n->t('Insufficient permissions to change manager');
		}

		if ($teams !== null && !$canEditOther) {
			$errors['teams'] = $this->l10n->t('Insufficient permissions to change teams');
		}

		/** @var list<IUser> $newReports */
		$newReports = [];
		if ($reports !== null) {
			if (!$canEditOther) {
				$errors['reports'] = $this->l10n->t('Insufficient permissions to change who reports to this account');
			} else {
				foreach (array_unique($reports) as $reportUid) {
					$report = is_string($reportUid) ? $this->userManager->get($reportUid) : null;
					if ($report === null || $report->getUID() === $targetUser->getUID() || !$this->canEditOtherUser($currentLoggedInUser, $report)) {
						$errors['reports'] = $this->l10n->t('Account %s cannot report to this account', [$reportUid]);
						break;
					}
					$newReports[] = $report;
				}
			}
		}

		if (!empty($errors)) {
			return new DataResponse(['errors' => $errors], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		// Apply password first — it's the only setter that can fail at runtime
		// (password policy plugins) after pre-flight validation passes.
		// If it throws, no other fields have been touched yet.
		if ($password !== null) {
			try {
				$targetUser->setPassword($password);
			} catch (HintException $e) {
				return new DataResponse(['errors' => ['password' => $e->getHint()]], Http::STATUS_UNPROCESSABLE_ENTITY);
			}
		}

		// Apply remaining changes — all fully validated, setters won't throw
		if ($displayName !== null) {
			// OC\User\User::setDisplayName() rejects empty strings (!empty check),
			// so "clear display name" means "reset to userId" — the default.
			$targetUser->setDisplayName($displayName !== '' ? $displayName : $userId);
		}

		if ($email !== null) {
			$targetUser->setSystemEMailAddress(mb_strtolower(trim($email)));
		}

		if ($quota !== null) {
			$targetUser->setQuota($quota);
		}

		if ($language !== null) {
			$this->config->setUserValue($targetUser->getUID(), 'core', 'lang', $language);
		}

		if ($manager !== null) {
			$targetUser->setManagerUids(array_filter([$manager]));
		}

		if ($teams !== null) {
			$targetUser->setTeams(array_values(array_filter($teams, 'is_string')));
		}

		if ($reports !== null) {
			$currentReportUids = $this->getEditableReportUids($currentLoggedInUser, $targetUser->getUID());
			$newReportUids = array_map(static fn (IUser $report): string => $report->getUID(), $newReports);
			foreach (array_diff($currentReportUids, $newReportUids) as $uid) {
				$this->userManager->get($uid)?->setManagerUids([]);
			}
			foreach ($newReports as $report) {
				if (!in_array($report->getUID(), $currentReportUids, true)) {
					$report->setManagerUids([$targetUser->getUID()]);
				}
			}
		}

		if ($groups !== null) {
			foreach (array_diff($currentGroupIds, $groups) as $gid) {
				// A sub-admin only gets to see part of the group list, so a group missing
				// from their request is not an intent to remove it.
				if (!$canChangeAllGroups && !in_array($gid, $subAdminGids, true)) {
					continue;
				}
				$this->groupManager->get($gid)?->removeUser($targetUser);
			}
			foreach (array_diff($groups, $currentGroupIds) as $gid) {
				// Only full admins can add users to the admin group
				if (!$isAdmin && $gid === 'admin') {
					continue;
				}
				$this->groupManager->get($gid)?->addUser($targetUser);
			}
		}

		if ($subadminGroups !== null) {
			$currentSubAdminGroups = $subAdminManager->getSubAdminsGroups($targetUser);
			$currentSubAdminGroupIds = array_map(fn (IGroup $g) => $g->getGID(), $currentSubAdminGroups);
			foreach (array_diff($currentSubAdminGroupIds, $subadminGroups) as $gid) {
				$group = $this->groupManager->get($gid);
				if ($group !== null) {
					$subAdminManager->deleteSubAdmin($targetUser, $group);
				}
			}
			foreach (array_diff($subadminGroups, $currentSubAdminGroupIds) as $gid) {
				// Cannot create sub-admins for the admin group
				if ($gid === 'admin') {
					continue;
				}
				$group = $this->groupManager->get($gid);
				if ($group !== null && !$subAdminManager->isSubAdminOfGroup($targetUser, $group)) {
					$subAdminManager->createSubAdmin($targetUser, $group);
				}
			}
		}

		$auditedFields = array_keys(array_filter([
			'language' => $language,
			'subadminGroups' => $subadminGroups,
		], fn ($value): bool => $value !== null));
		if ($auditedFields !== []) {
			$this->auditAccountUpdate($currentLoggedInUser, $targetUser, implode(', ', $auditedFields));
		}

		/** @var Provisioning_APIUserDetails $data */
		$data = $this->getUserData($userId);
		return new DataResponse($data);
	}

	private function canEditOtherUser(IUser $currentUser, IUser $targetUser): bool {
		return $this->groupManager->isAdmin($currentUser->getUID())
			|| ($this->groupManager->isDelegatedAdmin($currentUser->getUID()) && !$this->groupManager->isAdmin($targetUser->getUID()))
			|| $this->groupManager->getSubAdmin()->isUserAccessible($currentUser, $targetUser);
	}

	/**
	 * IDs of the users whose manager is $managerUid and that $currentUser can edit
	 *
	 * @return list<string>
	 */
	private function getEditableReportUids(IUser $currentUser, string $managerUid): array {
		$reports = [];
		foreach ($this->userConfig->getValuesByUsers('settings', 'manager', ValueType::ARRAY) as $uid => $managers) {
			$uid = (string)$uid;
			if (!is_array($managers) || reset($managers) !== $managerUid) {
				continue;
			}
			$report = $this->userManager->get($uid);
			if ($report !== null && $this->canEditOtherUser($currentUser, $report)) {
				$reports[] = $uid;
			}
		}
		sort($reports);
		return $reports;
	}

	/**
	 * Validate and parse a quota string into the form expected by IUser::setQuota().
	 *
	 * Accepts: 'none', 'default', a numeric byte count, or a human-readable size like '5 GB'.
	 * Enforces max_quota and allow_unlimited_quota policies.
	 *
	 * @return string Parsed quota: 'none', 'default', or humanFileSize string (e.g. '5 GB')
	 * @throws \InvalidArgumentException With l10n'd user-facing error message
	 */
	private function parseAndValidateQuota(string $value): string {
		if ($value === 'default') {
			return 'default';
		}

		if ($value !== 'none') {
			$bytes = is_numeric($value) ? (float)$value : Util::computerFileSize($value);
			if ($bytes === false) {
				throw new \InvalidArgumentException($this->l10n->t('Invalid quota value: %1$s', [$value]));
			}
			if ($bytes !== -1) {
				$maxQuota = $this->appConfig->getValueInt('files', 'max_quota', -1);
				if ($maxQuota !== -1 && $bytes > $maxQuota) {
					throw new \InvalidArgumentException($this->l10n->t('Invalid quota value. %1$s is exceeding the maximum quota', [$value]));
				}
				return Util::humanFileSize($bytes);
			}
		}

		$allowUnlimitedQuota = $this->appConfig->getValueString('files', 'allow_unlimited_quota', '1') === '1';
		if (!$allowUnlimitedQuota) {
			throw new \InvalidArgumentException($this->l10n->t('Unlimited quota is forbidden on this instance'));
		}
		return 'none';
	}

	/**
	 * Validate that a new password can be set on the target user.
	 *
	 * Does not apply the password — only checks backend support and length.
	 *
	 * @return array{0: string, 1: int}|null Tuple of [error message, OCS code] or null on success.
	 *                                       Code 112: backend not supported. Code 101: invalid value.
	 */
	private function validatePasswordChange(IUser $targetUser, string $password): ?array {
		if (!$targetUser->canChangePassword()) {
			return [$this->l10n->t('Setting the password is not supported by the users backend'), 112];
		}
		if (strlen($password) > IUserManager::MAX_PASSWORD_LENGTH) {
			return [$this->l10n->t('Invalid password value'), 101];
		}
		return null;
	}

	/**
	 * Update a value of the user's details
	 *
	 * @param string $userId ID of the user
	 * @param string $key Key that will be updated
	 * @param string $value New value for the key
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSException
	 *
	 * 200: User value edited successfully
	 */
	#[PasswordConfirmationRequired]
	#[NoAdminRequired]
	#[NoSubAdminRequired]
	#[UserRateLimit(limit: 50, period: 600)]
	public function editUser(string $userId, string $key, string $value): DataResponse {
		$currentLoggedInUser = $this->userSession->getUser();

		$targetUser = $this->userManager->get($userId);
		if ($targetUser === null) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		$permittedFields = [];
		if ($targetUser->getUID() === $currentLoggedInUser->getUID()) {
			if ($targetUser->canChangeDisplayName()) {
				$permittedFields[] = self::USER_FIELD_DISPLAYNAME;
			}

			$permittedFields[] = IAccountManager::COLLECTION_EMAIL;

			$permittedFields[] = self::USER_FIELD_PASSWORD;
			$permittedFields[] = self::USER_FIELD_NOTIFICATION_EMAIL;
			$permittedFields[] = self::USER_FIELD_TIMEZONE;
			if (
				$this->config->getSystemValue('force_language', false) === false
				|| $this->groupManager->isAdmin($currentLoggedInUser->getUID())
				|| $this->groupManager->isDelegatedAdmin($currentLoggedInUser->getUID())
			) {
				$permittedFields[] = self::USER_FIELD_LANGUAGE;
			}

			if (
				$this->config->getSystemValue('force_locale', false) === false
				|| $this->groupManager->isAdmin($currentLoggedInUser->getUID())
				|| $this->groupManager->isDelegatedAdmin($currentLoggedInUser->getUID())
			) {
				$permittedFields[] = self::USER_FIELD_LOCALE;
				$permittedFields[] = self::USER_FIELD_FIRST_DAY_OF_WEEK;
			}

			foreach (IAccountManager::ALLOWED_PROPERTIES as $property) {
				$permittedFields[] = $property . self::SCOPE_SUFFIX;
				if ($property === IAccountManager::PROPERTY_AVATAR) {
					continue;
				}
				if (!$targetUser->canEditProperty($property)) {
					continue;
				}
				$permittedFields[] = $property;
			}

			// If admin they can edit their own quota and manager
			$isAdmin = $this->groupManager->isAdmin($currentLoggedInUser->getUID());
			$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($currentLoggedInUser->getUID());
			if ($isAdmin || $isDelegatedAdmin) {
				$permittedFields[] = self::USER_FIELD_QUOTA;
				$permittedFields[] = self::USER_FIELD_MANAGER;
			}
		} else {
			// Check if admin / subadmin
			$subAdminManager = $this->groupManager->getSubAdmin();
			if (
				$this->groupManager->isAdmin($currentLoggedInUser->getUID())
				|| $this->groupManager->isDelegatedAdmin($currentLoggedInUser->getUID()) && !$this->groupManager->isAdmin($targetUser->getUID())
				|| $subAdminManager->isUserAccessible($currentLoggedInUser, $targetUser)
			) {
				// They have permissions over the user
				if (
					$targetUser->getBackend() instanceof ISetDisplayNameBackend
					|| $targetUser->getBackend()->implementsActions(Backend::SET_DISPLAYNAME)
				) {
					$permittedFields[] = self::USER_FIELD_DISPLAYNAME;
					$permittedFields[] = IAccountManager::PROPERTY_DISPLAYNAME;
				}
				$permittedFields[] = IAccountManager::PROPERTY_EMAIL;
				$permittedFields[] = IAccountManager::COLLECTION_EMAIL;
				$permittedFields[] = self::USER_FIELD_PASSWORD;
				$permittedFields[] = self::USER_FIELD_LANGUAGE;
				$permittedFields[] = self::USER_FIELD_LOCALE;
				$permittedFields[] = self::USER_FIELD_TIMEZONE;
				$permittedFields[] = self::USER_FIELD_FIRST_DAY_OF_WEEK;
				$permittedFields[] = IAccountManager::PROPERTY_PHONE;
				$permittedFields[] = IAccountManager::PROPERTY_ADDRESS;
				$permittedFields[] = IAccountManager::PROPERTY_WEBSITE;
				$permittedFields[] = IAccountManager::PROPERTY_TWITTER;
				$permittedFields[] = IAccountManager::PROPERTY_BLUESKY;
				$permittedFields[] = IAccountManager::PROPERTY_FEDIVERSE;
				$permittedFields[] = IAccountManager::PROPERTY_ORGANISATION;
				$permittedFields[] = IAccountManager::PROPERTY_ROLE;
				$permittedFields[] = IAccountManager::PROPERTY_HEADLINE;
				$permittedFields[] = IAccountManager::PROPERTY_BIOGRAPHY;
				$permittedFields[] = IAccountManager::PROPERTY_PROFILE_ENABLED;
				$permittedFields[] = IAccountManager::PROPERTY_PRONOUNS;
				$permittedFields[] = self::USER_FIELD_QUOTA;
				$permittedFields[] = self::USER_FIELD_NOTIFICATION_EMAIL;
				$permittedFields[] = self::USER_FIELD_MANAGER;
			} else {
				// No rights
				throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
			}
		}
		// Check if permitted to edit this field
		if (!in_array($key, $permittedFields, true)) {
			throw new OCSException('', 113);
		}
		// Process the edit
		switch ($key) {
			case self::USER_FIELD_DISPLAYNAME:
			case IAccountManager::PROPERTY_DISPLAYNAME:
				try {
					$targetUser->setDisplayName($value);
				} catch (InvalidArgumentException $e) {
					throw new OCSException($e->getMessage(), 101);
				}
				break;
			case self::USER_FIELD_QUOTA:
				try {
					$quota = $this->parseAndValidateQuota($value);
				} catch (\InvalidArgumentException $e) {
					throw new OCSException($e->getMessage(), 101);
				}
				$targetUser->setQuota($quota);
				break;
			case self::USER_FIELD_MANAGER:
				$targetUser->setManagerUids([$value]);
				break;
			case self::USER_FIELD_PASSWORD:
				try {
					if (($error = $this->validatePasswordChange($targetUser, $value)) !== null) {
						throw new OCSException($error[0], $error[1]);
					}
					$targetUser->setPassword($value);
				} catch (HintException $e) { // password policy error
					throw new OCSException($e->getHint(), 107);
				}
				break;
			case self::USER_FIELD_LANGUAGE:
				if (!$this->l10nFactory->languageExists(null, $value)) {
					throw new OCSException($this->l10n->t('Invalid language'), 101);
				}
				$this->config->setUserValue($targetUser->getUID(), 'core', 'lang', $value);
				break;
			case self::USER_FIELD_LOCALE:
				if (!$this->l10nFactory->localeExists($value)) {
					throw new OCSException($this->l10n->t('Invalid locale'), 101);
				}
				$this->config->setUserValue($targetUser->getUID(), 'core', 'locale', $value);
				break;
			case self::USER_FIELD_TIMEZONE:
				// Older browsers still report deprecated aliases like Europe/Kiev.
				if (!in_array($value, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
					throw new OCSException($this->l10n->t('Invalid timezone'), 101);
				}
				$this->config->setUserValue($targetUser->getUID(), 'core', 'timezone', $value);
				break;
			case self::USER_FIELD_FIRST_DAY_OF_WEEK:
				$intValue = (int)$value;
				if ($intValue < -1 || $intValue > 6) {
					throw new OCSException($this->l10n->t('Invalid first day of week'), 101);
				}
				if ($intValue === -1) {
					$this->config->deleteUserValue($targetUser->getUID(), 'core', AUserDataOCSController::USER_FIELD_FIRST_DAY_OF_WEEK);
				} else {
					$this->config->setUserValue($targetUser->getUID(), 'core', AUserDataOCSController::USER_FIELD_FIRST_DAY_OF_WEEK, $value);
				}
				break;
			case self::USER_FIELD_NOTIFICATION_EMAIL:
				$success = false;
				if ($value === '' || filter_var($value, FILTER_VALIDATE_EMAIL)) {
					try {
						$targetUser->setPrimaryEMailAddress($value);
						$success = true;
					} catch (InvalidArgumentException $e) {
						$this->logger->info(
							'Cannot set primary email, because provided address is not verified',
							[
								'app' => 'provisioning_api',
								'exception' => $e,
							]
						);
					}
				}
				if (!$success) {
					throw new OCSException('', 101);
				}
				break;
			case IAccountManager::PROPERTY_EMAIL:
				$value = mb_strtolower(trim($value));
				if (filter_var($value, FILTER_VALIDATE_EMAIL) || $value === '') {
					$targetUser->setSystemEMailAddress($value);
				} else {
					throw new OCSException('', 101);
				}
				break;
			case IAccountManager::COLLECTION_EMAIL:
				$value = mb_strtolower(trim($value));
				if (filter_var($value, FILTER_VALIDATE_EMAIL) && $value !== $targetUser->getSystemEMailAddress()) {
					$userAccount = $this->accountManager->getAccount($targetUser);
					$mailCollection = $userAccount->getPropertyCollection(IAccountManager::COLLECTION_EMAIL);

					if ($mailCollection->getPropertyByValue($value)) {
						throw new OCSException('', 101);
					}

					$mailCollection->addPropertyWithDefaults($value);
					$property = $mailCollection->getPropertyByValue($value);
					if ($property && $targetUser->getUID() !== $currentLoggedInUser->getUID()) {
						// mails set by an admin for another user are auto-verified
						$property->setLocallyVerified(IAccountManager::VERIFIED);
					}
					$this->accountManager->updateAccount($userAccount);
				} else {
					throw new OCSException('', 101);
				}
				break;
			case IAccountManager::PROPERTY_PHONE:
			case IAccountManager::PROPERTY_ADDRESS:
			case IAccountManager::PROPERTY_WEBSITE:
			case IAccountManager::PROPERTY_TWITTER:
			case IAccountManager::PROPERTY_BLUESKY:
			case IAccountManager::PROPERTY_FEDIVERSE:
			case IAccountManager::PROPERTY_ORGANISATION:
			case IAccountManager::PROPERTY_ROLE:
			case IAccountManager::PROPERTY_HEADLINE:
			case IAccountManager::PROPERTY_BIOGRAPHY:
			case IAccountManager::PROPERTY_BIRTHDATE:
			case IAccountManager::PROPERTY_PRONOUNS:
				$userAccount = $this->accountManager->getAccount($targetUser);
				try {
					$userProperty = $userAccount->getProperty($key);
					if ($userProperty->getValue() !== $value) {
						try {
							$userProperty->setValue($value);
							if ($userProperty->getName() === IAccountManager::PROPERTY_PHONE) {
								$this->knownUserService->deleteByContactUserId($targetUser->getUID());
							}
						} catch (InvalidArgumentException $e) {
							throw new OCSException('Invalid ' . $e->getMessage(), 101);
						}
					}
				} catch (PropertyDoesNotExistException $e) {
					$userAccount->setProperty($key, $value, IAccountManager::SCOPE_PRIVATE, IAccountManager::NOT_VERIFIED);
				}
				try {
					$this->accountManager->updateAccount($userAccount);
				} catch (InvalidArgumentException $e) {
					throw new OCSException('Invalid ' . $e->getMessage(), 101);
				}
				break;
			case IAccountManager::PROPERTY_PROFILE_ENABLED:
				$userAccount = $this->accountManager->getAccount($targetUser);
				try {
					$userProperty = $userAccount->getProperty($key);
					if ($userProperty->getValue() !== $value) {
						$userProperty->setValue($value);
					}
				} catch (PropertyDoesNotExistException $e) {
					$userAccount->setProperty($key, $value, IAccountManager::SCOPE_LOCAL, IAccountManager::NOT_VERIFIED);
				}
				$this->accountManager->updateAccount($userAccount);
				break;
			case IAccountManager::PROPERTY_DISPLAYNAME . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_EMAIL . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_PHONE . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_ADDRESS . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_WEBSITE . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_TWITTER . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_BLUESKY . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_FEDIVERSE . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_ORGANISATION . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_ROLE . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_HEADLINE . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_BIOGRAPHY . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_PROFILE_ENABLED . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_BIRTHDATE . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_AVATAR . self::SCOPE_SUFFIX:
			case IAccountManager::PROPERTY_PRONOUNS . self::SCOPE_SUFFIX:
				$propertyName = substr($key, 0, strlen($key) - strlen(self::SCOPE_SUFFIX));
				$userAccount = $this->accountManager->getAccount($targetUser);
				$userProperty = $userAccount->getProperty($propertyName);
				if ($userProperty->getScope() !== $value) {
					try {
						$userProperty->setScope($value);
						$this->accountManager->updateAccount($userAccount);
					} catch (InvalidArgumentException $e) {
						throw new OCSException('Invalid ' . $e->getMessage(), 101);
					}
				}
				break;
			default:
				throw new OCSException('', 113);
		}
		if (!in_array($key, self::FIELDS_AUDITED_BY_CORE, true)) {
			$this->auditAccountUpdate($currentLoggedInUser, $targetUser, $key);
		}
		return new DataResponse();
	}

	/**
	 * Audit a change of another user's account. Changes to the own account
	 * are not audited, and the new value is never logged.
	 */
	private function auditAccountUpdate(IUser $currentUser, IUser $targetUser, string $field): void {
		if ($currentUser->getUID() === $targetUser->getUID()) {
			return;
		}
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Account of user "%s" was changed: %s',
			['userId' => $targetUser->getUID(), 'field' => $field],
			false,
			'users.user.account_updated',
		));
	}

	/**
	 * Wipe all devices of a user
	 *
	 * @param string $userId ID of the user
	 *
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 *
	 * @throws OCSException
	 *
	 * 200: Wiped all user devices successfully
	 */
	#[PasswordConfirmationRequired]
	#[NoAdminRequired]
	public function wipeUserDevices(string $userId): DataResponse {
		/** @var IUser $currentLoggedInUser */
		$currentLoggedInUser = $this->userSession->getUser();

		$targetUser = $this->userManager->get($userId);

		if ($targetUser === null) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		if ($targetUser->getUID() === $currentLoggedInUser->getUID()) {
			throw new OCSException('', 101);
		}

		// If not permitted
		$subAdminManager = $this->groupManager->getSubAdmin();
		$isAdmin = $this->groupManager->isAdmin($currentLoggedInUser->getUID());
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($currentLoggedInUser->getUID());
		if (!$isAdmin && !($isDelegatedAdmin && !$this->groupManager->isAdmin($targetUser->getUID())) && !$subAdminManager->isUserAccessible($currentLoggedInUser, $targetUser)) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		if ($this->remoteWipe->markAllTokensForWipe($targetUser)) {
			$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
				'Remote wipe was requested for all devices of user "%s"',
				['userId' => $targetUser->getUID()],
				false,
				'auth.remote_wipe.requested',
			));
		}

		return new DataResponse();
	}

	/**
	 * Delete a user
	 *
	 * @param string $userId ID of the user
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSException
	 *
	 * 200: User deleted successfully
	 */
	#[PasswordConfirmationRequired]
	#[NoAdminRequired]
	public function deleteUser(string $userId): DataResponse {
		$currentLoggedInUser = $this->userSession->getUser();

		$targetUser = $this->userManager->get($userId);

		if ($targetUser === null) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		if ($targetUser->getUID() === $currentLoggedInUser->getUID()) {
			throw new OCSException('', 101);
		}

		// If not permitted
		$subAdminManager = $this->groupManager->getSubAdmin();
		$isAdmin = $this->groupManager->isAdmin($currentLoggedInUser->getUID());
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($currentLoggedInUser->getUID());
		if (!$isAdmin && !($isDelegatedAdmin && !$this->groupManager->isAdmin($targetUser->getUID())) && !$subAdminManager->isUserAccessible($currentLoggedInUser, $targetUser)) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		// Go ahead with the delete
		if ($targetUser->delete()) {
			return new DataResponse();
		} else {
			throw new OCSException('', 101);
		}
	}

	/**
	 * Disable a user
	 *
	 * @param string $userId ID of the user
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSException
	 *
	 * 200: User disabled successfully
	 */
	#[PasswordConfirmationRequired]
	#[NoAdminRequired]
	public function disableUser(string $userId): DataResponse {
		return $this->setEnabled($userId, false);
	}

	/**
	 * Enable a user
	 *
	 * @param string $userId ID of the user
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSException
	 *
	 * 200: User enabled successfully
	 */
	#[PasswordConfirmationRequired]
	#[NoAdminRequired]
	public function enableUser(string $userId): DataResponse {
		return $this->setEnabled($userId, true);
	}

	/**
	 * @param string $userId
	 * @param bool $value
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSException
	 */
	private function setEnabled(string $userId, bool $value): DataResponse {
		$currentLoggedInUser = $this->userSession->getUser();

		$targetUser = $this->userManager->get($userId);
		if ($targetUser === null || $targetUser->getUID() === $currentLoggedInUser->getUID()) {
			throw new OCSException('', 101);
		}

		// If not permitted
		$subAdminManager = $this->groupManager->getSubAdmin();
		$isAdmin = $this->groupManager->isAdmin($currentLoggedInUser->getUID());
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($currentLoggedInUser->getUID());
		if (!$isAdmin && !($isDelegatedAdmin && !$this->groupManager->isAdmin($targetUser->getUID())) && !$subAdminManager->isUserAccessible($currentLoggedInUser, $targetUser)) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		// enable/disable the user now
		$targetUser->setEnabled($value);
		return new DataResponse();
	}

	/**
	 * Get a list of groups the user belongs to
	 *
	 * @param string $userId ID of the user
	 * @return DataResponse<Http::STATUS_OK, array{groups: list<string>}, array{}>
	 * @throws OCSException
	 *
	 * 200: Users groups returned
	 */
	#[NoAdminRequired]
	#[NoSubAdminRequired]
	public function getUsersGroups(string $userId): DataResponse {
		$loggedInUser = $this->userSession->getUser();

		$targetUser = $this->userManager->get($userId);
		if ($targetUser === null) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		$isAdmin = $this->groupManager->isAdmin($loggedInUser->getUID());
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($loggedInUser->getUID());
		if ($targetUser->getUID() === $loggedInUser->getUID() || $isAdmin || $isDelegatedAdmin) {
			// Self lookup or admin lookup
			return new DataResponse([
				'groups' => $this->groupManager->getUserGroupIds($targetUser)
			]);
		} else {
			$subAdminManager = $this->groupManager->getSubAdmin();

			// Looking up someone else
			if ($subAdminManager->isUserAccessible($loggedInUser, $targetUser)) {
				// Return the group that the method caller is subadmin of for the user in question
				$groups = array_values(array_intersect(
					array_map(static fn (IGroup $group) => $group->getGID(), $subAdminManager->getSubAdminsGroups($loggedInUser)),
					$this->groupManager->getUserGroupIds($targetUser)
				));
				return new DataResponse(['groups' => $groups]);
			} else {
				// Not permitted
				throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
			}
		}
	}

	/**
	 * Get a list of groups with details
	 *
	 * @param string $userId ID of the user
	 * @return DataResponse<Http::STATUS_OK, array{groups: list<Provisioning_APIGroupDetails>}, array{}>
	 * @throws OCSException
	 *
	 * 200: Users groups returned
	 */
	#[NoAdminRequired]
	#[NoSubAdminRequired]
	public function getUsersGroupsDetails(string $userId): DataResponse {
		$loggedInUser = $this->userSession->getUser();

		$targetUser = $this->userManager->get($userId);
		if ($targetUser === null) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		$isAdmin = $this->groupManager->isAdmin($loggedInUser->getUID());
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($loggedInUser->getUID());
		if ($targetUser->getUID() === $loggedInUser->getUID() || $isAdmin || $isDelegatedAdmin) {
			// Self lookup or admin lookup
			$groups = array_map(
				function (Group $group) {
					return [
						'id' => $group->getGID(),
						'displayname' => $group->getDisplayName(),
						'usercount' => $group->count(),
						'disabled' => $group->countDisabled(),
						'canAdd' => $group->canAddUser(),
						'canRemove' => $group->canRemoveUser(),
					];
				},
				array_values($this->groupManager->getUserGroups($targetUser)),
			);
			return new DataResponse([
				'groups' => $groups,
			]);
		} else {
			$subAdminManager = $this->groupManager->getSubAdmin();

			// Looking up someone else
			if ($subAdminManager->isUserAccessible($loggedInUser, $targetUser)) {
				// Return the group that the method caller is subadmin of for the user in question
				$gids = array_values(array_intersect(
					array_map(
						static fn (IGroup $group) => $group->getGID(),
						$subAdminManager->getSubAdminsGroups($loggedInUser),
					),
					$this->groupManager->getUserGroupIds($targetUser)
				));
				$groups = array_map(
					function (string $gid) {
						$group = $this->groupManager->get($gid);
						return [
							'id' => $group->getGID(),
							'displayname' => $group->getDisplayName(),
							'usercount' => $group->count(),
							'disabled' => $group->countDisabled(),
							'canAdd' => $group->canAddUser(),
							'canRemove' => $group->canRemoveUser(),
						];
					},
					$gids,
				);
				return new DataResponse([
					'groups' => $groups,
				]);
			} else {
				// Not permitted
				throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
			}
		}
	}

	/**
	 * Get the users who have this user as their manager
	 *
	 * @param string $userId ID of the user
	 * @return DataResponse<Http::STATUS_OK, array{reports: list<array{id: string, displayname: string}>}, array{}>
	 * @throws OCSException
	 *
	 * 200: Users reporting to this user, limited to the ones the current user can edit
	 */
	#[NoAdminRequired]
	public function getUserReports(string $userId): DataResponse {
		$currentLoggedInUser = $this->userSession->getUser();
		$targetUser = $this->userManager->get($userId);
		if ($currentLoggedInUser === null || $targetUser === null || !$this->canEditOtherUser($currentLoggedInUser, $targetUser)) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		$reports = array_map(fn (string $uid): array => [
			'id' => $uid,
			'displayname' => $this->userManager->getDisplayName($uid) ?? $uid,
		], $this->getEditableReportUids($currentLoggedInUser, $targetUser->getUID()));
		return new DataResponse(['reports' => $reports]);
	}

	/**
	 * Get a list of the groups the user is a subadmin of, with details
	 *
	 * @param string $userId ID of the user
	 * @return DataResponse<Http::STATUS_OK, array{groups: list<Provisioning_APIGroupDetails>}, array{}>
	 * @throws OCSException
	 *
	 * 200: Users subadmin groups returned
	 */
	#[NoAdminRequired]
	#[NoSubAdminRequired]
	public function getUserSubAdminGroupsDetails(string $userId): DataResponse {
		$loggedInUser = $this->userSession->getUser();

		$targetUser = $this->userManager->get($userId);
		if ($targetUser === null) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		$isAdmin = $this->groupManager->isAdmin($loggedInUser->getUID());
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($loggedInUser->getUID());
		if ($targetUser->getUID() === $loggedInUser->getUID() || $isAdmin || $isDelegatedAdmin) {
			$subAdminManager = $this->groupManager->getSubAdmin();
			$groups = array_map(
				function (IGroup $group) {
					return [
						'id' => $group->getGID(),
						'displayname' => $group->getDisplayName(),
						'usercount' => $group->count(),
						'disabled' => $group->countDisabled(),
						'canAdd' => $group->canAddUser(),
						'canRemove' => $group->canRemoveUser(),
					];
				},
				array_values($subAdminManager->getSubAdminsGroups($targetUser)),
			);
			return new DataResponse([
				'groups' => $groups,
			]);
		}
		throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
	}

	/**
	 * Add a user to a group
	 *
	 * @param string $userId ID of the user
	 * @param string $groupid ID of the group
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSException
	 *
	 * 200: User added to group successfully
	 */
	#[PasswordConfirmationRequired]
	#[NoAdminRequired]
	public function addToGroup(string $userId, string $groupid = ''): DataResponse {
		if ($groupid === '') {
			throw new OCSException('', 101);
		}

		$group = $this->groupManager->get($groupid);
		$targetUser = $this->userManager->get($userId);
		if ($group === null) {
			throw new OCSException('', 102);
		}
		if ($targetUser === null) {
			throw new OCSException('', 103);
		}

		// If they're not an admin, check they are a subadmin of the group in question
		$loggedInUser = $this->userSession->getUser();
		$subAdminManager = $this->groupManager->getSubAdmin();
		$isAdmin = $this->groupManager->isAdmin($loggedInUser->getUID());
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($loggedInUser->getUID());
		if (
			!$isAdmin
			&& !($isDelegatedAdmin && $groupid !== 'admin')
			// Group admin can add users to its groups only if it can see them
			&& !($subAdminManager->isSubAdminOfGroup($loggedInUser, $group) && $subAdminManager->isUserAccessible($loggedInUser, $targetUser))
		) {
			throw new OCSException('', 104);
		}

		// Add user to group
		$group->addUser($targetUser);
		return new DataResponse();
	}

	/**
	 * Remove a user from a group
	 *
	 * @param string $userId ID of the user
	 * @param string $groupid ID of the group
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSException
	 *
	 * 200: User removed from group successfully
	 */
	#[PasswordConfirmationRequired]
	#[NoAdminRequired]
	public function removeFromGroup(string $userId, string $groupid): DataResponse {
		$loggedInUser = $this->userSession->getUser();

		if ($groupid === null || trim($groupid) === '') {
			throw new OCSException('', 101);
		}

		$group = $this->groupManager->get($groupid);
		if ($group === null) {
			throw new OCSException('', 102);
		}

		$targetUser = $this->userManager->get($userId);
		if ($targetUser === null) {
			throw new OCSException('', 103);
		}

		// If they're not an admin, check they are a subadmin of the group in question
		$subAdminManager = $this->groupManager->getSubAdmin();
		$isAdmin = $this->groupManager->isAdmin($loggedInUser->getUID());
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($loggedInUser->getUID());
		if (!$isAdmin && !($isDelegatedAdmin && $groupid !== 'admin') && !$subAdminManager->isSubAdminOfGroup($loggedInUser, $group)) {
			throw new OCSException('', 104);
		}

		// Check they aren't removing themselves from 'admin' or their 'subadmin; group
		if ($targetUser->getUID() === $loggedInUser->getUID()) {
			if ($isAdmin || $isDelegatedAdmin) {
				if ($group->getGID() === 'admin') {
					throw new OCSException($this->l10n->t('Cannot remove yourself from the admin group'), 105);
				}
			} else {
				// Not an admin, so the user must be a subadmin of this group, but that is not allowed.
				throw new OCSException($this->l10n->t('Cannot remove yourself from this group as you are a sub-admin'), 105);
			}
		} elseif (!($isAdmin || $isDelegatedAdmin)) {
			/** @var IGroup[] $subAdminGroups */
			$subAdminGroups = $subAdminManager->getSubAdminsGroups($loggedInUser);
			$subAdminGroups = array_map(function (IGroup $subAdminGroup) {
				return $subAdminGroup->getGID();
			}, $subAdminGroups);
			$userGroups = $this->groupManager->getUserGroupIds($targetUser);
			$userSubAdminGroups = array_intersect($subAdminGroups, $userGroups);

			if (count($userSubAdminGroups) <= 1) {
				// Subadmin must not be able to remove a user from all their subadmin groups.
				throw new OCSException($this->l10n->t('Not viable to remove user from the last group you are sub-admin of'), 105);
			}
		}

		// Remove user from group
		$group->removeUser($targetUser);
		return new DataResponse();
	}

	/**
	 * Make a user a subadmin of a group
	 *
	 * @param string $userId ID of the user
	 * @param string $groupid ID of the group
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSException
	 *
	 * 200: User added as group subadmin successfully
	 */
	#[AuthorizedAdminSetting(settings: Users::class)]
	#[PasswordConfirmationRequired]
	public function addSubAdmin(string $userId, string $groupid): DataResponse {
		$group = $this->groupManager->get($groupid);
		$user = $this->userManager->get($userId);

		// Check if the user exists
		if ($user === null) {
			throw new OCSException($this->l10n->t('User does not exist'), 101);
		}
		// Check if group exists
		if ($group === null) {
			throw new OCSException($this->l10n->t('Group does not exist'), 102);
		}
		// Check if trying to make subadmin of admin group
		if ($group->getGID() === 'admin') {
			throw new OCSException($this->l10n->t('Cannot create sub-admins for admin group'), 103);
		}

		$subAdminManager = $this->groupManager->getSubAdmin();

		// We cannot be subadmin twice
		if ($subAdminManager->isSubAdminOfGroup($user, $group)) {
			return new DataResponse();
		}
		// Go
		$subAdminManager->createSubAdmin($user, $group);
		return new DataResponse();
	}

	/**
	 * Remove a user from the subadmins of a group
	 *
	 * @param string $userId ID of the user
	 * @param string $groupid ID of the group
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSException
	 *
	 * 200: User removed as group subadmin successfully
	 */
	#[AuthorizedAdminSetting(settings: Users::class)]
	#[PasswordConfirmationRequired]
	public function removeSubAdmin(string $userId, string $groupid): DataResponse {
		$group = $this->groupManager->get($groupid);
		$user = $this->userManager->get($userId);
		$subAdminManager = $this->groupManager->getSubAdmin();

		// Check if the user exists
		if ($user === null) {
			throw new OCSException($this->l10n->t('User does not exist'), 101);
		}
		// Check if the group exists
		if ($group === null) {
			throw new OCSException($this->l10n->t('Group does not exist'), 101);
		}
		// Check if they are a subadmin of this said group
		if (!$subAdminManager->isSubAdminOfGroup($user, $group)) {
			throw new OCSException($this->l10n->t('User is not a sub-admin of this group'), 102);
		}

		// Go
		$subAdminManager->deleteSubAdmin($user, $group);
		return new DataResponse();
	}

	/**
	 * Get the groups a user is a subadmin of
	 *
	 * @param string $userId ID if the user
	 * @return DataResponse<Http::STATUS_OK, list<string>, array{}>
	 * @throws OCSException
	 *
	 * 200: User subadmin groups returned
	 */
	#[AuthorizedAdminSetting(settings: Users::class)]
	public function getUserSubAdminGroups(string $userId): DataResponse {
		$groups = $this->getUserSubAdminGroupsData($userId);
		return new DataResponse($groups);
	}

	/**
	 * Resend the welcome message
	 *
	 * @param string $userId ID if the user
	 * @return DataResponse<Http::STATUS_OK, list<empty>, array{}>
	 * @throws OCSException
	 *
	 * 200: Resent welcome message successfully
	 */
	#[PasswordConfirmationRequired]
	#[NoAdminRequired]
	public function resendWelcomeMessage(string $userId): DataResponse {
		$currentLoggedInUser = $this->userSession->getUser();

		$targetUser = $this->userManager->get($userId);
		if ($targetUser === null) {
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		// Check if admin / subadmin
		$subAdminManager = $this->groupManager->getSubAdmin();
		$isAdmin = $this->groupManager->isAdmin($currentLoggedInUser->getUID());
		$isDelegatedAdmin = $this->groupManager->isDelegatedAdmin($currentLoggedInUser->getUID());
		if (
			!$subAdminManager->isUserAccessible($currentLoggedInUser, $targetUser)
			&& !($isAdmin || $isDelegatedAdmin)
		) {
			// No rights
			throw new OCSException('', OCSController::RESPOND_NOT_FOUND);
		}

		$email = $targetUser->getEMailAddress();
		if ($email === '' || $email === null) {
			throw new OCSException($this->l10n->t('Email address not available'), 101);
		}

		try {
			if ($this->config->getUserValue($targetUser->getUID(), 'core', 'lostpassword')) {
				$emailTemplate = $this->newUserMailHelper->generateTemplate($targetUser, true);
			} else {
				$emailTemplate = $this->newUserMailHelper->generateTemplate($targetUser, false);
			}

			$this->newUserMailHelper->sendMail($targetUser, $emailTemplate);
		} catch (\Exception $e) {
			$this->logger->error(
				"Can't send new user mail to $email",
				[
					'app' => 'settings',
					'exception' => $e,
				]
			);
			throw new OCSException($this->l10n->t('Sending email failed'), 102);
		}

		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Welcome email was sent to user "%s"',
			['userId' => $targetUser->getUID()],
			false,
			'users.user.welcome_email_sent',
		));

		return new DataResponse();
	}
}
