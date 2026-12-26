<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\User;

use OC;
use OC\Authentication\Events\LoginFailed;
use OC\Authentication\Exceptions\PasswordlessTokenException;
use OC\Authentication\Exceptions\PasswordLoginForbiddenException;
use OC\Authentication\RememberLogin\RememberLoginToken;
use OC\Authentication\RememberLogin\RememberLoginTokenMapper;
use OC\Authentication\Token\IProvider;
use OC\Authentication\Token\IToken;
use OC\Authentication\Token\PublicKeyToken;
use OC\Authentication\TwoFactorAuth\Manager as TwoFactorAuthManager;
use OC\Hooks\Emitter;
use OC\Hooks\PublicEmitter;
use OC\Http\CookieHelper;
use OC\Security\CSRF\CsrfTokenManager;
use OCA\DAV\Connector\Sabre\Auth;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Authentication\Exceptions\ExpiredTokenException;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\DB\Exception;
use OCP\EventDispatcher\GenericEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lockdown\ILockdownManager;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\ISecureRandom;
use OCP\Server;
use OCP\Session\Exceptions\SessionNotAvailableException;
use OCP\User\Events\BeforeUserLoggedInEvent;
use OCP\User\Events\BeforeUserLoggedInWithCookieEvent;
use OCP\User\Events\BeforeUserLoggedOutEvent;
use OCP\User\Events\PostLoginEvent;
use OCP\User\Events\UserFirstTimeLoggedInEvent;
use OCP\User\Events\UserLoggedInEvent;
use OCP\User\Events\UserLoggedInWithCookieEvent;
use OCP\User\Events\UserLoggedOutEvent;
use OCP\Util;
use Psr\Log\LoggerInterface;

/**
 * Class Session
 *
 * Hooks available in scope \OC\User:
 * - assignedUserId(string $uid)
 * - preUnassignedUserId(string $uid)
 * - postUnassignedUserId(string $uid)
 * - postLogin(\OC\User\User $user, string $loginName, string $password, boolean $isTokenLogin)
 * - logout()
 * - postLogout()
 *
 * @package OC\User
 */
class Session implements IUserSession, Emitter {
	use TTransactional;

	protected ?IUser $activeUser = null;

	// bool, stores if a user want to access a resource anonymously, e.g if they open a public link
	private bool $incognitoMode = false;

	private ?RememberLoginTokenMapper $rememberLoginTokenMapper = null;
	private ?IThrottler $throttler = null;

	/**
	 * The remember-me cookies as this request last set or removed them, null while it keeps the ones it came with
	 *
	 * @var ?array{nc_username: ?string, nc_token: ?string, nc_session_id: ?string}
	 */
	private ?array $rememberMeCookies = null;

	public function __construct(
		private Manager $manager,
		private ISession $session,
		private ITimeFactory $timeFactory,
		private ?IProvider $tokenProvider,
		private IConfig $config,
		private ISecureRandom $random,
		private ILockdownManager $lockdownManager,
		private LoggerInterface $logger,
		private IEventDispatcher $dispatcher,
	) {
	}

	private function getRememberLoginTokenMapper(): RememberLoginTokenMapper {
		if ($this->rememberLoginTokenMapper === null) {
			$this->rememberLoginTokenMapper = Server::get(RememberLoginTokenMapper::class);
		}
		return $this->rememberLoginTokenMapper;
	}

	private function getThrottler(): IThrottler {
		$this->throttler ??= Server::get(IThrottler::class);
		return $this->throttler;
	}

	/**
	 * @param IProvider $provider
	 */
	public function setTokenProvider(IProvider $provider) {
		$this->tokenProvider = $provider;
	}

	/**
	 * @param string $scope
	 * @param string $method
	 * @param callable $callback
	 */
	#[\Override]
	public function listen($scope, $method, callable $callback) {
		$this->manager->listen($scope, $method, $callback);
	}

	/**
	 * @param string $scope optional
	 * @param string $method optional
	 * @param callable $callback optional
	 */
	#[\Override]
	public function removeListener($scope = null, $method = null, ?callable $callback = null) {
		$this->manager->removeListener($scope, $method, $callback);
	}

	/**
	 * get the manager object
	 *
	 * @return Manager|PublicEmitter
	 */
	public function getManager() {
		return $this->manager;
	}

	/**
	 * get the session object
	 *
	 * @return ISession
	 */
	public function getSession() {
		return $this->session;
	}

	/**
	 * set the session object
	 *
	 * @param ISession $session
	 */
	public function setSession(ISession $session) {
		if ($this->session instanceof ISession) {
			$this->session->close();
		}
		$this->session = $session;
		$this->activeUser = null;
	}

	/**
	 * set the currently active user
	 *
	 * @param IUser|null $user
	 */
	#[\Override]
	public function setUser($user): void {
		$previousUserId = $this->session->get('user_id');
		$newUserId = $user?->getUID();
		if ($previousUserId !== null && $previousUserId !== $newUserId && $this->getImpersonatingUserID() === null) {
			$this->session->clear();
		}
		if (is_null($newUserId)) {
			$this->session->remove('user_id');
		} else {
			$this->session->set('user_id', $newUserId);
		}
		$this->activeUser = $user;
	}

	/**
	 * Temporarily set the currently active user without persisting in the session
	 *
	 * @param IUser|null $user
	 */
	#[\Override]
	public function setVolatileActiveUser(?IUser $user): void {
		$this->activeUser = $user;
	}

	/**
	 * get the current active user
	 *
	 * @return IUser|null Current user, otherwise null
	 */
	#[\Override]
	public function getUser() {
		if ($this->isIncognitoMode()) {
			return null;
		}
		if (is_null($this->activeUser)) {
			$uid = $this->session->get('user_id');
			if (is_null($uid)) {
				return null;
			}
			$this->activeUser = $this->manager->get($uid);
			if (is_null($this->activeUser)) {
				return null;
			}
			$this->validateSession();
		}
		return $this->activeUser;
	}

	#[\Override]
	public function isIncognitoMode(): bool {
		return $this->incognitoMode;
	}

	#[\Override]
	public function setIncognitoMode(bool $mode): void {
		$this->incognitoMode = $mode;
	}

	/**
	 * Validate whether the current session is valid
	 *
	 * - For token-authenticated clients, the token validity is checked
	 * - For browsers, the session token validity is checked
	 */
	protected function validateSession() {
		$token = null;
		$appPassword = $this->session->get('app_password');

		if (is_null($appPassword)) {
			try {
				$token = $this->session->getId();
			} catch (SessionNotAvailableException $ex) {
				return;
			}
		} else {
			$token = $appPassword;
		}

		if ($this->validateToken($token, checkOwner: true) === null) {
			// Session was invalidated
			$this->logout();
		}

		// Update last seen timestamp
		if ($this->isLoggedIn()) {
			$this->getUser()->updateLastLoginTimestamp();
		}
	}

	/**
	 * Checks whether the user is logged in
	 *
	 * @return bool if logged in
	 */
	#[\Override]
	public function isLoggedIn() {
		$user = $this->getUser();
		if (is_null($user)) {
			return false;
		}

		return $user->isEnabled();
	}

	/**
	 * set the login name
	 *
	 * @param string|null $loginName for the logged in user
	 */
	public function setLoginName($loginName) {
		if (is_null($loginName)) {
			$this->session->remove('loginname');
		} else {
			$this->session->set('loginname', $loginName);
		}
	}

	/**
	 * Get the login name of the current user
	 *
	 * @return ?string
	 */
	public function getLoginName() {
		if ($this->activeUser) {
			return $this->session->get('loginname');
		}

		$uid = $this->session->get('user_id');
		if ($uid) {
			$this->activeUser = $this->manager->get($uid);
			return $this->session->get('loginname');
		}

		return null;
	}

	/**
	 * @return null|string
	 */
	#[\Override]
	public function getImpersonatingUserID(): ?string {
		return $this->session->get('oldUserId');
	}

	#[\Override]
	public function setImpersonatingUserID(bool $useCurrentUser = true): void {
		if ($useCurrentUser === false) {
			$this->session->remove('oldUserId');
			return;
		}

		$currentUser = $this->getUser();

		if ($currentUser === null) {
			throw new NoUserException();
		}
		$this->session->set('oldUserId', $currentUser->getUID());
	}
	/**
	 * set the token id
	 *
	 * @param int|null $token that was used to log in
	 */
	protected function setToken($token) {
		if ($token === null) {
			$this->session->remove('token-id');
		} else {
			$this->session->set('token-id', $token);
		}
	}

	/**
	 * try to log in with the provided credentials
	 *
	 * @param string $uid
	 * @param string $password
	 * @return boolean|null
	 * @throws LoginException
	 */
	#[\Override]
	public function login($uid, $password) {
		$this->dispatcher->dispatchTyped(new BeforeUserLoggedInEvent($uid, $password));
		return $this->loginWithCredentials($uid, $password);
	}

	/**
	 * Log a user in with a login name and either a password or an app token
	 *
	 * Callers dispatch BeforeUserLoggedInEvent themselves.
	 *
	 * @throws LoginException
	 */
	protected function loginWithCredentials(string $uid, string $password): bool {
		$this->session->regenerateId();
		$dbToken = $this->validateToken($password, $uid);
		if ($dbToken !== null) {
			return $this->loginWithToken($dbToken, $this->getTokenLoginPassword($dbToken, $password));
		}
		return $this->loginWithPassword($uid, $password);
	}

	/**
	 * @param IUser $user
	 * @param array{loginName:string,password:string,token?:IToken} $loginDetails
	 * @param bool $regenerateSessionId
	 * @return true returns true if login successful or an exception otherwise
	 * @throws LoginException
	 */
	public function completeLogin(IUser $user, array $loginDetails, $regenerateSessionId = true) {
		if (!$user->isEnabled()) {
			// disabled users can not log in
			// injecting l10n does not work - there is a circular dependency between session and \OCP\L10N\IFactory
			$message = Util::getL10N('lib')->t('Account disabled');
			throw new DisabledUserException($message);
		}

		if ($regenerateSessionId) {
			$this->session->regenerateId();
			$this->session->remove(Auth::DAV_AUTHENTICATED);
		}

		$this->setUser($user);
		$this->setLoginName($loginDetails['loginName']);

		$isToken = isset($loginDetails['token']) && $loginDetails['token'] instanceof IToken;
		if ($isToken) {
			$this->setToken($loginDetails['token']->getId());
			$this->lockdownManager->setToken($loginDetails['token']);
			$user->updateLastLoginTimestamp();
			$firstTimeLogin = false;
		} else {
			$this->setToken(null);
			$firstTimeLogin = $user->updateLastLoginTimestamp();
		}

		$this->dispatcher->dispatchTyped(new PostLoginEvent(
			$user,
			$loginDetails['loginName'],
			$loginDetails['password'],
			$isToken
		));
		$this->dispatcher->dispatchTyped(new UserLoggedInEvent(
			$user,
			$loginDetails['loginName'],
			$loginDetails['password'],
			$isToken
		));
		$this->manager->emit('\OC\User', 'postLogin', [
			$user,
			$loginDetails['loginName'],
			$loginDetails['password'],
			$isToken,
		]);
		if ($this->isLoggedIn()) {
			$this->prepareUserLogin($firstTimeLogin, $regenerateSessionId);
			return true;
		}

		$message = Util::getL10N('lib')->t('Login canceled by app');
		throw new LoginException($message);
	}

	/**
	 * Tries to log in a client
	 *
	 * Checks token auth enforced
	 * Checks 2FA enabled
	 *
	 * @param string $user
	 * @param string $password
	 * @param IRequest $request
	 * @param IThrottler $throttler
	 * @throws LoginException
	 * @throws PasswordLoginForbiddenException
	 * @return boolean
	 */
	public function logClientIn($user,
		$password,
		IRequest $request,
		IThrottler $throttler) {
		$remoteAddress = $request->getRemoteAddress();
		$currentDelay = $throttler->sleepDelayOrThrowOnMax($remoteAddress, 'login');

		$this->dispatcher->dispatchTyped(new BeforeUserLoggedInEvent($user, $password));

		try {
			$dbToken = $this->getTokenFromPassword($password);
			$isTokenPassword = $dbToken !== null;
			if (($dbToken instanceof PublicKeyToken)
				&& !in_array($dbToken->getType(), [IToken::PERMANENT_TOKEN,IToken::ONETIME_TOKEN], true)
			) {
				// Refuse session tokens here, only app tokens and onetime tokens are handled
				return false;
			}
		} catch (ExpiredTokenException) {
			// Just return on an expired token no need to check further or record a failed login
			return false;
		}

		if (!$isTokenPassword && ($this->isTokenAuthEnforced() || $this->isTwoFactorEnforced($user))) {
			$this->handleLoginFailed($throttler, $currentDelay, $remoteAddress, $user, $password);
			throw new PasswordLoginForbiddenException();
		}

		// Try to login with this username and password
		if (!$this->loginWithCredentials($user, $password)) {
			// Failed, maybe the user used their email address
			if (!filter_var($user, FILTER_VALIDATE_EMAIL)) {
				$this->handleLoginFailed($throttler, $currentDelay, $remoteAddress, $user, $password);
				return false;
			}

			if ($isTokenPassword) {
				$dbToken = $this->tokenProvider->getToken($password);
				$userFromToken = $this->manager->get($dbToken->getUID());
				$isValidEmailLogin = $userFromToken->getEMailAddress() === $user
					&& $this->validateTokenLoginName($userFromToken->getEMailAddress(), $dbToken);
			} else {
				$users = $this->manager->getByEmail($user);
				$isValidEmailLogin = (\count($users) === 1 && $this->loginWithCredentials($users[0]->getUID(), $password));
			}

			if (!$isValidEmailLogin) {
				$this->handleLoginFailed($throttler, $currentDelay, $remoteAddress, $user, $password);
				return false;
			}
		}

		if ($isTokenPassword) {
			if ($dbToken instanceof PublicKeyToken && $dbToken->getType() === IToken::ONETIME_TOKEN) {
				if (!$this->tokenProvider->invalidateTokenById($dbToken->getUID(), $dbToken->getId())) {
					// Another request already used the token
					$this->setUser(null);
					return false;
				}
				if ($request->getPathInfo() !== '/core/getapppassword-onetime') {
					return false;
				}

				$this->session->set('one_time_token', $password);
			} else {
				$this->session->set('app_password', $password);
			}
		} else {
			$this->session->set('last-password-confirm', $this->timeFactory->getTime());
			if ($this->supportsCookies($request)) {
				// Password login, but cookies supported -> create (browser) session token
				$this->createSessionToken($request, $this->getUser()->getUID(), $user, $password);
			}
		}

		return true;
	}

	private function handleLoginFailed(IThrottler $throttler, int $currentDelay, string $remoteAddress, string $user, ?string $password) {
		$this->logger->debug("Login failed: '" . $user . "' (Remote IP: '" . $remoteAddress . "')", ['app' => 'core', 'exception' => new \Exception()]);

		$throttler->registerUniqueAttempt('login', $remoteAddress, [$user, $password], ['user' => $user]);
		$this->dispatcher->dispatchTyped(new LoginFailed($user, $password));

		if ($currentDelay === 0) {
			$throttler->sleepDelayOrThrowOnMax($remoteAddress, 'login');
		}
	}

	protected function supportsCookies(IRequest $request) {
		if (!is_null($request->getCookie('cookie_test'))) {
			return true;
		}
		setcookie('cookie_test', 'test', $this->timeFactory->getTime() + 3600);
		return false;
	}

	private function isTokenAuthEnforced(): bool {
		return $this->config->getSystemValueBool('token_auth_enforced', false);
	}

	protected function isTwoFactorEnforced($username) {
		$username = $this->manager->getUserNameFromLoginName($username);
		$user = $this->manager->get($username);
		if (is_null($user)) {
			$users = $this->manager->getByEmail($username);
			if (empty($users)) {
				return false;
			}
			if (count($users) !== 1) {
				return true;
			}
			$user = $users[0];
		}
		// DI not possible due to cyclic dependencies :'-/
		return Server::get(TwoFactorAuthManager::class)->isTwoFactorAuthenticated($user);
	}

	/**
	 * Check if the given 'password' is actually a device token
	 *
	 * @throws ExpiredTokenException
	 */
	private function getTokenFromPassword(string $password): ?\OCP\Authentication\Token\IToken {
		try {
			return $this->tokenProvider->getToken($password);
		} catch (ExpiredTokenException $e) {
			throw $e;
		} catch (InvalidTokenException $ex) {
			$this->logger->debug('Token is not valid: ' . $ex->getMessage(), [
				'exception' => $ex,
			]);
			return null;
		}
	}

	protected function prepareUserLogin($firstTimeLogin, $refreshCsrfToken = true) {
		if ($refreshCsrfToken) {
			// TODO: mock/inject/use non-static
			// Refresh the token
			Server::get(CsrfTokenManager::class)->refreshToken();
		}

		if ($firstTimeLogin) {
			// trigger any other initialization
			$this->dispatcher->dispatch(IUser::class . '::firstLogin', new GenericEvent($this->getUser()));
			$this->dispatcher->dispatchTyped(new UserFirstTimeLoggedInEvent($this->getUser()));
		}
	}

	/**
	 * Tries to login the user with HTTP Basic Authentication
	 *
	 * @todo do not allow basic auth if the user is 2FA enforced
	 * @param IRequest $request
	 * @param IThrottler $throttler
	 * @return boolean if the login was successful
	 */
	public function tryBasicAuthLogin(IRequest $request,
		IThrottler $throttler) {
		if (!empty($request->server['PHP_AUTH_USER']) && !empty($request->server['PHP_AUTH_PW'])) {
			try {
				if ($this->logClientIn($request->server['PHP_AUTH_USER'], $request->server['PHP_AUTH_PW'], $request, $throttler)) {
					/**
					 * Add DAV authenticated. This should in an ideal world not be
					 * necessary but the iOS App reads cookies from anywhere instead
					 * only the DAV endpoint.
					 * This makes sure that the cookies will be valid for the whole scope
					 * @see https://github.com/owncloud/core/issues/22893
					 */
					$this->session->set(
						Auth::DAV_AUTHENTICATED, $this->getUser()->getUID()
					);

					return true;
				}
				// If credentials were provided, they need to be valid, otherwise we do boom
				throw new LoginException();
			} catch (PasswordLoginForbiddenException $ex) {
				// If credentials were provided, they need to be valid, otherwise we do boom
				throw new LoginException(previous: $ex);
			}
		}
		return false;
	}

	/**
	 * Log an user in via login name and password
	 *
	 * @param string $uid
	 * @param string $password
	 * @return boolean
	 * @throws LoginException if an app canceld the login process or the user is not enabled
	 */
	private function loginWithPassword($uid, $password) {
		$user = $this->manager->checkPasswordNoLogging($uid, $password);
		if ($user === false) {
			// Password check failed
			return false;
		}

		return $this->completeLogin($user, ['loginName' => $uid, 'password' => $password], false);
	}

	/**
	 * Decrypt the login password stored in a token
	 *
	 * @return string the password, or an empty string for passwordless tokens
	 */
	private function getTokenLoginPassword(IToken $dbToken, string $token): string {
		try {
			return $this->tokenProvider->getPassword($dbToken, $token);
		} catch (PasswordlessTokenException $ex) {
			return '';
		}
	}

	/**
	 * Log an user in with a given token
	 *
	 * @param string $password the login password decrypted from the token
	 * @return boolean
	 * @throws LoginException if an app canceled the login process or the user is not enabled
	 */
	private function loginWithToken(IToken $dbToken, string $password) {
		$uid = $dbToken->getUID();
		$user = $this->manager->get($uid);
		if (is_null($user)) {
			// user does not exist
			return false;
		}

		return $this->completeLogin(
			$user,
			[
				'loginName' => $dbToken->getLoginName(),
				'password' => $password,
				'token' => $dbToken
			],
			false);
	}

	/**
	 * Create a new session token for the given user credentials
	 */
	public function createSessionToken(
		IRequest $request,
		string $uid,
		string $loginName,
		?string $password = null,
		int $remember = IToken::DO_NOT_REMEMBER,
		?int $expires = null,
	): bool {
		if (is_null($this->manager->get($uid))) {
			// User does not exist
			return false;
		}
		$name = isset($request->server['HTTP_USER_AGENT']) ? mb_convert_encoding($request->server['HTTP_USER_AGENT'], 'UTF-8', 'ISO-8859-1') : 'unknown browser';
		try {
			$sessionId = $this->session->getId();
			$pwd = $this->getPassword($password);
			try {
				// Make sure the current sessionId has no leftover tokens
				$this->atomic(function () use ($sessionId, $uid, $loginName, $pwd, $name, $remember, $expires): void {
					$this->tokenProvider->invalidateToken($sessionId);
					$this->tokenProvider->generateToken($sessionId, $uid, $loginName, $pwd, $name, IToken::TEMPORARY_TOKEN, $remember, expires:$expires);
				}, Server::get(IDBConnection::class));
			} catch (Exception $e) {
				if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
				// It's rare, but if two requests of the same session (e.g. env-based SAML)
				// try to create the session token they might end up here at the same time
				// because we use the session ID as token and a new db token is created
				// with every request.
				//
				// This has to happen after the transaction was rolled back, as PostgreSQL
				// rejects any further query in a transaction that had an error.
				//
				// If the UIDs match, then this should be fine.
				$existing = $this->tokenProvider->getToken($sessionId);
				if ($existing->getUID() !== $uid) {
					throw new \Exception('Token conflict handled, but UIDs do not match. This should not happen', 0, $e);
				}
			}
			return true;
		} catch (SessionNotAvailableException $ex) {
			// This can happen with OCC, where a memory session is used
			// if a memory session is used, we shouldn't create a session token anyway
			return false;
		}
	}

	/**
	 * Checks if the given password is a token.
	 * If yes, the password is extracted from the token.
	 * If no, the same password is returned.
	 *
	 * @param string $password either the login password or a device token
	 * @return string|null the password or null if none was set in the token
	 */
	private function getPassword($password) {
		if (is_null($password)) {
			// This is surely no token ;-)
			return null;
		}
		try {
			$token = $this->tokenProvider->getToken($password);
			try {
				return $this->tokenProvider->getPassword($token, $password);
			} catch (PasswordlessTokenException $ex) {
				return null;
			}
		} catch (InvalidTokenException $ex) {
			return $password;
		}
	}

	/**
	 * @param IToken $dbToken
	 * @param string $token
	 * @return boolean
	 */
	private function checkTokenCredentials(IToken $dbToken, $token, array &$reason) {
		// Check whether login credentials are still valid and the user was not disabled
		// This check is performed each 5 minutes
		$lastCheck = $dbToken->getLastCheck() ? : 0;
		$now = $this->timeFactory->getTime();
		if ($lastCheck > ($now - 60 * 5)) {
			// Checked performed recently, nothing to do now
			return true;
		}

		try {
			$pwd = $this->tokenProvider->getPassword($dbToken, $token);
		} catch (InvalidTokenException $ex) {
			$reason = [
				'exception' => $ex,
			];

			// An invalid token password was used -> log user out
			return false;
		} catch (PasswordlessTokenException $ex) {
			// Token has no password
			if (!is_null($this->activeUser) && !$this->activeUser->isEnabled()) {
				$reason = [
					'exception' => $ex,
					'additional_message' => 'Passwordless token exception with no active or disabled user',
				];
				$this->tokenProvider->invalidateToken($token);
				return false;
			}

			return true;
		}

		// Invalidate token if the user is no longer active
		if (!is_null($this->activeUser) && !$this->activeUser->isEnabled()) {
			$this->tokenProvider->invalidateToken($token);
			$reason = [
				'additional_message' => 'Invalidate token as the user is no longer active',
			];
			return false;
		}

		// If the token password is no longer valid mark it as such
		if ($this->manager->checkPassword($dbToken->getLoginName(), $pwd) === false) {
			$this->tokenProvider->markPasswordInvalid($dbToken, $token);
			$reason = [
				'additional_message' => 'The token password is no longer valid and is ' . (empty($pwd) ? 'empty' : 'not empty'),
			];
			// User is logged out
			return false;
		}

		$dbToken->setLastCheck($now);
		if ($dbToken instanceof PublicKeyToken) {
			$dbToken->setLastActivity($now);
		}
		$this->tokenProvider->updateToken($dbToken);
		return true;
	}

	/**
	 * Check if the given token exists and performs password/user-enabled checks
	 *
	 * Invalidates the token if checks fail
	 *
	 * @param ?string $user The login name
	 * @param bool $checkOwner Whether the token must belong to the session user
	 * @return ?\OCP\Authentication\Token\IToken the token if it is valid, null otherwise
	 */
	private function validateToken(string $token, ?string $user = null, bool $checkOwner = false): ?\OCP\Authentication\Token\IToken {
		try {
			$dbToken = $this->tokenProvider->getToken($token);
		} catch (InvalidTokenException $ex) {
			$this->logger->debug('Session token is invalid because it does not exist', [
				'app' => 'core',
				'user' => $user,
				'exception' => $ex,
			]);
			return null;
		}

		if (!is_null($user) && !$this->validateTokenLoginName($user, $dbToken)) {
			return null;
		}

		if ($checkOwner && !$this->validateTokenOwner($dbToken)) {
			return null;
		}

		$reason = [];
		if (!$this->checkTokenCredentials($dbToken, $token, $reason)) {
			$this->logger->warning('Session token credentials are invalid', [
				'app' => 'core',
				'user' => $user,
				'token name' => $dbToken->getName(),
				...$reason,
			]);
			return null;
		}

		// Update token scope
		$this->lockdownManager->setToken($dbToken);

		$this->tokenProvider->updateTokenActivity($dbToken);

		return $dbToken;
	}

	/**
	 * Check if the token that keeps the session alive belongs to the user of
	 * the session, or to the user that impersonates them
	 */
	private function validateTokenOwner(IToken $dbToken): bool {
		$tokenUid = $dbToken->getUID();
		if ($tokenUid === $this->activeUser?->getUID() || $tokenUid === $this->getImpersonatingUserID()) {
			return true;
		}

		$this->logger->warning('Session token belongs to a different user', [
			'app' => 'core',
			'user' => $this->activeUser?->getUID(),
		]);

		return false;
	}

	/**
	 * Check if login names match
	 */
	private function validateTokenLoginName(?string $loginName, IToken $token): bool {
		$tokenLoginName = mb_strtolower($token->getLoginName());
		$givenLoginName = mb_strtolower($loginName ?? '');

		if ($tokenLoginName === $givenLoginName) {
			return true;
		}

		// Some clients percent-encode the login name before putting it into the
		// Authorization header, so an account called "user@example.com" arrives
		// as "user%40example.com" and no longer matches the token it was created
		// with. Decode once and compare again before giving up.
		// rawurldecode and not urldecode: a "+" in a login name is a literal
		// plus sign here, not an encoded space.
		if ($givenLoginName !== '' && mb_strtolower(rawurldecode($givenLoginName)) === $tokenLoginName) {
			$this->logger->debug('App token login name only matched after decoding, the client percent-encodes it', [
				'app' => 'core',
				'user' => $token->getUID(),
			]);

			return true;
		}

		// TODO: this makes it impossible to use different login names on browser and client
		// e.g. login by e-mail 'user@example.com' on browser for generating the token will not
		//      allow to use the client token with the login name 'user'.
		$this->logger->error('App token login name does not match', [
			'tokenLoginName' => $token->getLoginName(),
			'sessionLoginName' => $loginName,
			'app' => 'core',
			'user' => $token->getUID(),
		]);

		return false;
	}

	/**
	 * Tries to login the user with auth token header
	 *
	 * @param IRequest $request
	 * @param bool $allowOcmAccessToken Whether an OCM access token may log in
	 *                                  from a Bearer header. Only the masked
	 *                                  public share endpoints may set this.
	 * @todo check remember me cookie
	 * @return boolean
	 */
	public function tryTokenLogin(IRequest $request, bool $allowOcmAccessToken = false) {
		$throttler = $this->getThrottler();
		$authHeader = $request->getHeader('Authorization');
		$tokenFromCookie = false;
		if (str_starts_with($authHeader, 'Bearer ')) {
			$token = substr($authHeader, 7);
		} elseif ($request->getCookie($this->config->getSystemValueString('instanceid')) !== null) {
			// No auth header, let's try session id, but only if this is an existing
			// session and the request has a session cookie
			try {
				$token = $this->session->getId();
				$tokenFromCookie = true;
			} catch (SessionNotAvailableException $ex) {
				return false;
			}
		} else {
			return false;
		}

		try {
			$dbToken = $this->tokenProvider->getToken($token);
		} catch (InvalidTokenException $e) {
			return false;
		}

		$remoteAddress = $request->getRemoteAddress();
		$currentDelay = $throttler->sleepDelayOrThrowOnMax($remoteAddress, 'login');

		if ($dbToken instanceof PublicKeyToken
			&& $dbToken->getType() === IToken::TEMPORARY_TOKEN
			&& !$tokenFromCookie
			&& !($allowOcmAccessToken && $dbToken->getName() === IToken::OCM_ACCESS_TOKEN_NAME)) {
			// Session token but from Bearer header, not allowed
			return false;
		}

		if (!$tokenFromCookie
			&& $request->getCookie($this->config->getSystemValueString('instanceid')) !== null
			&& $this->session->get('app_password') !== $token) {
			// The client chose this session, so a header login starts an empty one instead of writing into it
			$this->session->clear();
		}

		$password = $this->getTokenLoginPassword($dbToken, $token);
		$this->dispatcher->dispatchTyped(new BeforeUserLoggedInEvent($dbToken->getLoginName(), $password));
		if (!$this->loginWithToken($dbToken, $password)) {
			$this->handleLoginFailed($throttler, $currentDelay, $remoteAddress, $dbToken->getUID(), $token);
			return false;
		}
		if ($this->validateToken($token) === null) {
			$this->handleLoginFailed($throttler, $currentDelay, $remoteAddress, $dbToken->getUID(), $token);
			return false;
		}

		// Set the session variable so we know this is an app password
		if ($dbToken instanceof PublicKeyToken && $dbToken->getType() === IToken::PERMANENT_TOKEN) {
			$this->session->set('app_password', $token);
		} elseif ($dbToken instanceof PublicKeyToken && $dbToken->getType() === IToken::ONETIME_TOKEN) {
			if (!$this->tokenProvider->invalidateTokenById($dbToken->getUID(), $dbToken->getId())) {
				// Another request already used the token
				$this->setUser(null);
				return false;
			}
			if ($request->getPathInfo() !== '/core/getapppassword-onetime') {
				return false;
			}

			$this->session->set('one_time_token', $token);
		}

		return true;
	}

	/**
	 * perform login using the magic cookie (remember login)
	 */
	public function loginWithCookie(string $uid, string $currentToken, string $oldSessionId): bool {
		$this->dispatcher->dispatchTyped(new BeforeUserLoggedInWithCookieEvent($uid));
		$user = $this->manager->get($uid);
		if (is_null($user)) {
			// user does not exist
			return false;
		}

		$now = $this->timeFactory->getTime();
		$lifetime = $this->config->getSystemValueInt('remember_login_cookie_lifetime', 60 * 60 * 24 * 15);
		$rememberLoginToken = null;
		try {
			// try to get token from 'remember_login_tokens' table
			$rememberLoginToken = $this->getRememberLoginTokenMapper()->findByToken($currentToken);
			if ($rememberLoginToken->uid !== $uid) {
				$this->logger->warning('Tried to login using remember-me token from a different user', [
					'app' => 'core',
					'user' => $uid,
				]);
				return false;
			}
			$issuedAt = $this->getRememberLoginTokenMapper()->getIssuedAt($rememberLoginToken);
		} catch (DoesNotExistException $ex) {
			// TODO: remove in Nextcloud 37, after adding a repair step to delete legacy 'login_token' entries from the 'preferences' table
			// try to get token from 'preferences' table, among the stored keys first, as a cookie can be too long for a preference key
			$legacyRememberLoginTokens = $this->config->getUserKeys($uid, 'login_token');
			// When the token was issued, moved back for a replaced token so that its lifetime ends with the grace period
			$issuedAt = in_array($currentToken, $legacyRememberLoginTokens, true)
				? (int)$this->config->getUserValue($uid, 'login_token', $currentToken)
				: null;
		}
		if ($issuedAt === null || $issuedAt < $now - $lifetime
			|| ($rememberLoginToken?->supersededAt ?? $now) < $now - IProvider::SUPERSEDED_GRACE_PERIOD) {
			$this->logger->info('Tried to log in but could not verify token', [
				'app' => 'core',
				'user' => $uid,
			]);
			return false;
		}

		try {
			$oldToken = $this->tokenProvider->getToken($oldSessionId);
		} catch (InvalidTokenException $ex) {
			if ($rememberLoginToken !== null) {
				// remove token from 'remember_login_tokens' table
				$this->getRememberLoginTokenMapper()->deleteByToken($currentToken);
			} else {
				// remove token from 'preferences' table
				$this->config->deleteUserValue($uid, 'login_token', $currentToken);
			}
			$this->logger->warning('Could not find the session token to renew', [
				'app' => 'core',
				'user' => $uid,
				'exception' => $ex,
			]);
			return false;
		}

		if ($oldToken->getUID() !== $user->getUID()) {
			$this->logger->warning('Tried to renew a session token belonging to a different user', [
				'app' => 'core',
				'user' => $uid,
			]);
			return false;
		}

		// Only rotate the session once the cookie is known to be valid; failed attempts must not
		// fork the session, as concurrent requests would otherwise lose its data.
		$this->session->regenerateId();

		$newToken = $this->random->generate(32);
		try {
			$sessionId = $this->session->getId();
			// A login that can't be renewed must not leave a remember-me token behind that nobody has
			$token = $this->tokenProvider->renewSessionTokenWithGracePeriod($oldSessionId, $sessionId, function () use ($uid, $newToken): void {
				$this->storeRememberLoginToken($uid, $newToken);
			});
			$this->logger->debug('Session token replaced', [
				'app' => 'core',
				'user' => $uid,
			]);
		} catch (SessionNotAvailableException $ex) {
			$this->logger->critical('Could not renew session token for {uid} because the session is unavailable', [
				'app' => 'core',
				'uid' => $uid,
				'user' => $uid,
			]);
			return false;
		} catch (InvalidTokenException $ex) {
			$this->logger->error('Renewing session token failed: ' . $ex->getMessage(), [
				'app' => 'core',
				'user' => $uid,
				'exception' => $ex,
			]);
			return false;
		}

		$this->setMagicInCookie($user->getUID(), $newToken);

		// Keep the replaced token valid for requests that were sent with it before this response arrives. It is replaced
		// last, so a login that fails halfway can be repeated with it.
		$replacedAt = $this->timeFactory->getTime();
		if ($rememberLoginToken === null) {
			$movedBackIssuedAt = $replacedAt - $lifetime + IProvider::SUPERSEDED_GRACE_PERIOD;
			if ($issuedAt > $movedBackIssuedAt) {
				$this->config->setUserValue($uid, 'login_token', $currentToken, (string)$movedBackIssuedAt);
			}
		} elseif ($rememberLoginToken->supersededAt === null) {
			$this->getRememberLoginTokenMapper()->markSuperseded($rememberLoginToken, $replacedAt);
		}
		$this->logger->debug('Remember-me token replaced', [
			'app' => 'core',
			'user' => $uid,
		]);

		//login
		$this->setUser($user);
		$this->setLoginName($token->getLoginName());
		$this->setToken($token->getId());
		$this->lockdownManager->setToken($token);
		$user->updateLastLoginTimestamp();
		$password = null;
		try {
			$password = $this->tokenProvider->getPassword($token, $sessionId);
		} catch (PasswordlessTokenException $ex) {
			// Ignore
		}
		$this->dispatcher->dispatchTyped(new UserLoggedInWithCookieEvent($user, $password));
		return true;
	}

	/**
	 * @param IUser $user
	 */
	public function createRememberMeToken(IUser $user) {
		if ($this->config->getSystemValueBool('auto_logout', false)) {
			return;
		}

		$token = $this->random->generate(32);
		$this->storeRememberLoginToken($user->getUID(), $token);
		$this->setMagicInCookie($user->getUID(), $token);
	}

	private function storeRememberLoginToken(
		string $uid,
		#[\SensitiveParameter]
		string $token,
	): void {
		$rememberLoginToken = new RememberLoginToken();
		$rememberLoginToken->uid = $uid;
		$rememberLoginToken->token = $token;
		$this->getRememberLoginTokenMapper()->insert($rememberLoginToken);
	}

	/**
	 * logout the user from the session
	 */
	#[\Override]
	public function logout() {
		$user = $this->getUser();
		$this->dispatcher->dispatchTyped(new BeforeUserLoggedOutEvent($user));
		if ($user !== null) {
			try {
				$token = $this->session->getId();
				$this->tokenProvider->invalidateToken($token);
				$this->logger->debug('Session token invalidated before logout', [
					'user' => $user->getUID(),
				]);
			} catch (SessionNotAvailableException $ex) {
			}
		}
		$this->logger->debug('Logging out', [
			'user' => $user === null ? null : $user->getUID(),
		]);
		$this->setUser(null);
		$this->setLoginName(null);
		$this->setToken(null);
		$this->unsetMagicInCookie();
		$this->session->clear();
		$this->dispatcher->dispatchTyped(new UserLoggedOutEvent($user));
	}

	/**
	 * End a session inactive for longer than session_lifetime. With remember-me cookies, only the session data is
	 * dropped, so the remember-me login signs the user in again.
	 */
	public function endInactiveSession(): void {
		if ($this->getRememberMeCookies() === null) {
			$this->logout();
			return;
		}
		$this->setVolatileActiveUser(null);
		$this->session->clear();
	}

	/**
	 * Set cookie value to use in next page load
	 *
	 * @param string $username username to be set
	 * @param string $token
	 */
	public function setMagicInCookie($username, $token) {
		$secureCookie = Server::get(IRequest::class)->getServerProtocol() === 'https';
		$webRoot = \OC::$WEBROOT;
		if ($webRoot === '') {
			$webRoot = '/';
		}
		$domain = $this->config->getSystemValueString('cookie_domain');

		$maxAge = $this->config->getSystemValueInt('remember_login_cookie_lifetime', 60 * 60 * 24 * 15);
		CookieHelper::setCookie(
			'nc_username',
			$username,
			$maxAge,
			$webRoot,
			$domain,
			$secureCookie,
			true,
			CookieHelper::SAMESITE_LAX
		);
		CookieHelper::setCookie(
			'nc_token',
			$token,
			$maxAge,
			$webRoot,
			$domain,
			$secureCookie,
			true,
			CookieHelper::SAMESITE_LAX
		);
		$sessionId = null;
		try {
			$sessionId = $this->session->getId();
			CookieHelper::setCookie(
				'nc_session_id',
				$sessionId,
				$maxAge,
				$webRoot,
				$domain,
				$secureCookie,
				true,
				CookieHelper::SAMESITE_LAX
			);
		} catch (SessionNotAvailableException $ex) {
			// ignore
		}
		$this->rememberMeCookies = ['nc_username' => $username, 'nc_token' => $token, 'nc_session_id' => $sessionId];
	}

	/**
	 * The remember-me cookies as this request last set them, otherwise as it came with them. Null once it removed
	 * them, or when one is missing or not a string, as clients can send arrays.
	 *
	 * @return ?array{nc_username: string, nc_token: string, nc_session_id: string}
	 */
	public function getRememberMeCookies(): ?array {
		$cookies = $this->rememberMeCookies;
		if ($cookies === null) {
			$request = Server::get(IRequest::class);
			$cookies = [
				'nc_username' => $request->getCookie('nc_username'),
				'nc_token' => $request->getCookie('nc_token'),
				'nc_session_id' => $request->getCookie('nc_session_id'),
			];
		}
		if (!is_string($cookies['nc_username']) || !is_string($cookies['nc_token']) || !is_string($cookies['nc_session_id'])) {
			return null;
		}
		return ['nc_username' => $cookies['nc_username'], 'nc_token' => $cookies['nc_token'], 'nc_session_id' => $cookies['nc_session_id']];
	}

	/**
	 * Point the remember-me cookie at the regenerated session id, so cookie
	 * login can still find the token that was renewed along with it.
	 */
	private function renewMagicSessionId(string $oldSessionId): void {
		$cookies = $this->getRememberMeCookies();
		if ($cookies === null || $cookies['nc_session_id'] !== $oldSessionId) {
			return;
		}
		$this->setMagicInCookie($cookies['nc_username'], $cookies['nc_token']);
	}

	/**
	 * Move the session token of the regenerated session $oldSessionId to its new id $sessionId, and point the
	 * remember-me cookie at it
	 *
	 * When another request moved or ended the session token meanwhile, the session loses its login instead. Without a
	 * session token, its next request would log out and remove the remember-me cookies, which may still be valid.
	 * Sessions of app passwords don't depend on a session token.
	 */
	public function followRegeneratedSessionId(
		#[\SensitiveParameter]
		string $oldSessionId,
		#[\SensitiveParameter]
		string $sessionId,
	): void {
		assert($this->tokenProvider !== null);
		try {
			$this->tokenProvider->renewSessionToken($oldSessionId, $sessionId);
		} catch (InvalidTokenException) {
			if (!$this->session->exists('app_password')) {
				$this->setUser(null);
			}
			return;
		}
		$this->renewMagicSessionId($oldSessionId);
	}

	/**
	 * Remove cookie for "remember username"
	 */
	public function unsetMagicInCookie() {
		//TODO: DI for cookies and IRequest
		$secureCookie = Server::get(IRequest::class)->getServerProtocol() === 'https';
		$domain = $this->config->getSystemValueString('cookie_domain');

		$this->rememberMeCookies = ['nc_username' => null, 'nc_token' => null, 'nc_session_id' => null];
		setcookie('nc_username', '', $this->timeFactory->getTime() - 3600, OC::$WEBROOT, $domain, $secureCookie, true);
		setcookie('nc_token', '', $this->timeFactory->getTime() - 3600, OC::$WEBROOT, $domain, $secureCookie, true);
		setcookie('nc_session_id', '', $this->timeFactory->getTime() - 3600, OC::$WEBROOT, $domain, $secureCookie, true);
		// old cookies might be stored under /webroot/ instead of /webroot
		// and Firefox doesn't like it!
		setcookie('nc_username', '', $this->timeFactory->getTime() - 3600, OC::$WEBROOT . '/', $domain, $secureCookie, true);
		setcookie('nc_token', '', $this->timeFactory->getTime() - 3600, OC::$WEBROOT . '/', $domain, $secureCookie, true);
		setcookie('nc_session_id', '', $this->timeFactory->getTime() - 3600, OC::$WEBROOT . '/', $domain, $secureCookie, true);
	}

	/**
	 * Update password of the browser session token if there is one
	 *
	 * @param string $password
	 */
	public function updateSessionTokenPassword($password) {
		try {
			$sessionId = $this->session->getId();
			$token = $this->tokenProvider->getToken($sessionId);
			$this->tokenProvider->setPassword($token, $sessionId, $password);
		} catch (SessionNotAvailableException $ex) {
			// Nothing to do
		} catch (InvalidTokenException $ex) {
			// Nothing to do
		}
	}

	public function updateTokens(string $uid, string $password) {
		$this->tokenProvider->updatePasswords($uid, $password);
	}
}
