<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Connector\Sabre;

use OCP\AppFramework\PublicShareController;
use OCP\Defaults;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\Bruteforce\MaxDelayReached;
use OCP\Share\Events\ShareLinkAccessFailedEvent;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Auth\Backend\AbstractBasic;
use Sabre\DAV\Exception\NotAuthenticated;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\PreconditionFailed;
use Sabre\DAV\Exception\ServiceUnavailable;
use Sabre\HTTP;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * Class PublicAuth
 *
 * @package OCA\DAV\Connector
 */
class PublicAuth extends AbstractBasic {
	private const string BRUTEFORCE_ACTION = 'public_dav_auth';
	public const DAV_AUTHENTICATED = 'public_link_authenticated';

	private ?IShare $share = null;

	public function __construct(
		private IRequest $request,
		private IManager $shareManager,
		private ISession $session,
		private IThrottler $throttler,
		private LoggerInterface $logger,
		private IURLGenerator $urlGenerator,
		private IUserSession $userSession,
		private IEventDispatcher $eventDispatcher,
	) {
		// setup realm
		$defaults = new Defaults();
		$this->realm = $defaults->getName();
	}

	/**
	 * @throws NotAuthenticated
	 * @throws MaxDelayReached
	 * @throws ServiceUnavailable
	 */
	#[\Override]
	public function check(RequestInterface $request, ResponseInterface $response): array {
		try {
			$this->throttler->sleepDelayOrThrowOnMax($this->request->getRemoteAddress(), self::BRUTEFORCE_ACTION);

			$auth = new HTTP\Auth\Basic(
				$this->realm,
				$request,
				$response
			);

			$userpass = $auth->getCredentials();

			// the check targets ambient session replay, supplied credentials are not ambient
			if ($userpass === null && count($_COOKIE) > 0 && !$this->request->passesStrictCookieCheck() && $this->getShare()->isPasswordProtected()) {
				throw new PreconditionFailed('Strict cookie check failed');
			}

			// If authentication provided, checking its validity
			if ($userpass && !$this->validateUserPass($userpass[0], $userpass[1])) {
				return [false, 'Username or password was incorrect'];
			}

			return $this->checkToken();
		} catch (NotAuthenticated|MaxDelayReached $e) {
			$this->throttler->registerUniqueAttempt(self::BRUTEFORCE_ACTION, $this->request->getRemoteAddress(), $userpass ?? '');
			throw $e;
		} catch (PreconditionFailed $e) {
			$response->setHeader(
				'Location',
				$this->urlGenerator->linkToRoute(
					'files_sharing.share.showShare',
					[ 'token' => $this->getToken() ],
				),
			);
			throw $e;
		} catch (\Exception $e) {
			$class = get_class($e);
			$msg = $e->getMessage();
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new ServiceUnavailable("$class: $msg");
		}
	}

	#[\Override]
	public function challenge(RequestInterface $request, ResponseInterface $response): void {
		if (in_array('XMLHttpRequest', explode(',', $request->getHeader('X-Requested-With') ?? ''), true)) {
			// do not challenge over ajax, use dummy auth name to prevent browser popup
			$response->addHeader('WWW-Authenticate', 'DummyBasic realm="' . $this->realm . '"');
			$response->setStatus(401);
			return;
		}
		parent::challenge($request, $response);
	}

	/**
	 * Extract token from request url
	 * @throws NotFound
	 */
	private function getToken(): string {
		// Normalized the same way as Sabre resolves the requested node
		$path = \Sabre\Uri\normalize($this->request->getRawPathInfo());
		// ['', 'dav', 'files', 'token']
		$splittedPath = explode('/', $path);

		if (count($splittedPath) < 4 || $splittedPath[3] === '') {
			throw new NotFound();
		}

		return rawurldecode($splittedPath[3]);
	}

	/**
	 * Check token validity
	 *
	 * @throws NotFound
	 * @throws NotAuthenticated
	 */
	private function checkToken(): array {
		$token = $this->getToken();

		try {
			/** @var IShare $share */
			$share = $this->shareManager->getShareByToken($token);
		} catch (ShareNotFound $e) {
			$this->throttler->registerUniqueAttempt(self::BRUTEFORCE_ACTION, $this->request->getRemoteAddress(), $token);
			$this->eventDispatcher->dispatchTyped(new ShareLinkAccessFailedEvent($token, null, ShareLinkAccessFailedEvent::REASON_NOT_FOUND));
			throw new NotFound();
		}

		$this->share = $share;
		$this->userSession->setIncognitoMode(true);

		// If already authenticated
		if (self::isShareInSession($this->session, $share)) {
			return [true, $this->principalPrefix . $token];
		}

		// If the share is protected but user is not authenticated
		if ($share->isPasswordProtected()) {
			$this->throttler->registerUniqueAttempt(self::BRUTEFORCE_ACTION, $this->request->getRemoteAddress(), $token);
			// only a returned failure reaches Auth\Plugin::challenge()
			return [false, 'No password supplied for password protected share'];
		}

		return [true, $this->principalPrefix . $token];
	}

	/**
	 * Validates a username and password
	 *
	 * This method should return true or false depending on if login
	 * succeeded.
	 *
	 * @param string $username
	 * @param string $password
	 *
	 * @return bool
	 * @throws NotAuthenticated
	 */
	#[\Override]
	protected function validateUserPass($username, $password) {
		$this->throttler->sleepDelayOrThrowOnMax($this->request->getRemoteAddress(), self::BRUTEFORCE_ACTION);

		try {
			$share = $this->getShare();
		} catch (ShareNotFound $e) {
			$this->throttler->registerUniqueAttempt(self::BRUTEFORCE_ACTION, $this->request->getRemoteAddress(), [$username, $password]);
			$this->eventDispatcher->dispatchTyped(new ShareLinkAccessFailedEvent($this->getToken(), null, ShareLinkAccessFailedEvent::REASON_NOT_FOUND));
			return false;
		}

		$this->userSession->setIncognitoMode(true);

		// check if the share is password protected
		if ($share->isPasswordProtected()) {
			if ($share->getShareType() === IShare::TYPE_LINK
				|| $share->getShareType() === IShare::TYPE_EMAIL
				|| $share->getShareType() === IShare::TYPE_CIRCLE) {
				// Validate password if provided
				if ($this->shareManager->checkPassword($share, $password)) {
					// If not set, set authenticated session cookie
					if (!self::isShareInSession($this->session, $share)) {
						self::addShareToSession($this->session, $share);
					}
					return true;
				}

				// We are already authenticated for this share in the session
				if (self::isShareInSession($this->session, $share)) {
					return true;
				}

				$this->eventDispatcher->dispatchTyped(new ShareLinkAccessFailedEvent($this->getToken(), $share, ShareLinkAccessFailedEvent::REASON_WRONG_PASSWORD));

				if (in_array('XMLHttpRequest', explode(',', $this->request->getHeader('X-Requested-With')), true)) {
					// do not re-authenticate over ajax, use dummy auth name to prevent browser popup
					http_response_code(401);
					header('WWW-Authenticate: DummyBasic realm="' . $this->realm . '"');
					throw new NotAuthenticated('Cannot authenticate over ajax calls');
				}

				$this->throttler->registerUniqueAttempt(self::BRUTEFORCE_ACTION, $this->request->getRemoteAddress(), [$username, $password]);
				return false;
			} elseif ($share->getShareType() === IShare::TYPE_REMOTE) {
				return true;
			}

			$this->throttler->registerUniqueAttempt(self::BRUTEFORCE_ACTION, $this->request->getRemoteAddress(), [$username, $password]);
			return false;
		}

		return true;
	}

	public function getShare(): IShare {
		$token = $this->getToken();

		if ($this->share === null) {
			$share = $this->shareManager->getShareByToken($token);
			$this->share = $share;
		}

		return $this->share;
	}

	/**
	 * Remember in the session that the password of the share was verified.
	 *
	 * The share token is stored together with the current password hash (shared
	 * with the public share page), so changing the share password invalidates it.
	 */
	public static function addShareToSession(ISession $session, IShare $share): void {
		// Never store a plain text password in the session
		if (!$share->isPasswordHashed()) {
			return;
		}

		$allowedTokens = self::getAuthenticatedTokens($session);
		$allowedTokens[$share->getToken()] = $share->getPassword();
		$session->set(PublicShareController::DAV_AUTHENTICATED_FRONTEND, json_encode($allowedTokens));
	}

	/**
	 * Check if the current password of the share was verified in the session
	 */
	public static function isShareInSession(ISession $session, IShare $share): bool {
		$passwordHash = $share->getPassword();
		$sessionHash = self::getAuthenticatedTokens($session)[$share->getToken()] ?? null;
		return is_string($passwordHash)
			&& is_string($sessionHash)
			&& hash_equals($passwordHash, $sessionHash);
	}

	/**
	 * @return array<string, string> share token => password hash
	 */
	private static function getAuthenticatedTokens(ISession $session): array {
		$allowedTokens = json_decode($session->get(PublicShareController::DAV_AUTHENTICATED_FRONTEND) ?? '[]', true);
		return is_array($allowedTokens) ? $allowedTokens : [];
	}
}
