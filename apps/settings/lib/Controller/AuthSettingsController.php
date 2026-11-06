<?php

/**
 * SPDX-FileCopyrightText: 2019-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Settings\Controller;

use BadMethodCallException;
use OC\Authentication\Exceptions\PasswordlessTokenException;
use OC\Authentication\Token\GrantableApps;
use OC\Authentication\Token\INamedToken;
use OC\Authentication\Token\IProvider;
use OC\Authentication\Token\RemoteWipe;
use OC\Authentication\Token\TokenScopes;
use OCA\Settings\Activity\Provider;
use OCA\Settings\ConfigLexicon;
use OCP\Activity\IManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoSubAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Token\IToken;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ISecureRandom;
use OCP\Session\Exceptions\SessionNotAvailableException;
use Psr\Log\LoggerInterface;

class AuthSettingsController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private IProvider $tokenProvider,
		private ISession $session,
		private ISecureRandom $random,
		private ?string $userId,
		private IUserSession $userSession,
		private IManager $activityManager,
		private IAppConfig $appConfig,
		private RemoteWipe $remoteWipe,
		private LoggerInterface $logger,
		private IConfig $serverConfig,
		private IL10N $l,
		private TokenScopes $tokenScopes,
		private IEventDispatcher $eventDispatcher,
		private GrantableApps $grantableApps,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @param bool $qrcodeLogin If set to true, the returned token could be (depending on server settings) a onetime password, that can only be used to get the actual app password a single time
	 * @param list<string>|null $scopes Scopes the app password is limited to, null for all access. Ignored for QR code logins
	 */
	#[NoSubAdminRequired]
	#[NoAdminRequired]
	#[PasswordConfirmationRequired(strict: true)]
	public function create(string $name = '', bool $qrcodeLogin = false, ?array $scopes = null): JSONResponse {
		if ($this->checkAppToken()) {
			return $this->getServiceNotAvailableResponse();
		}

		try {
			$sessionId = $this->session->getId();
		} catch (SessionNotAvailableException) {
			return $this->getServiceNotAvailableResponse();
		}
		if ($this->userSession->getImpersonatingUserID() !== null) {
			return $this->getServiceNotAvailableResponse();
		}

		if (!$this->serverConfig->getSystemValueBool('auth_can_create_app_token', true)) {
			return $this->getServiceNotAvailableResponse();
		}

		try {
			$sessionToken = $this->tokenProvider->getToken($sessionId);
			$loginName = $sessionToken->getLoginName();
			try {
				$password = $this->tokenProvider->getPassword($sessionToken, $sessionId);
			} catch (PasswordlessTokenException) {
				$password = null;
			}
		} catch (InvalidTokenException) {
			return $this->getServiceNotAvailableResponse();
		}

		$name = trim($name);
		if ($qrcodeLogin) {
			if ($this->appConfig->getAppValueBool(ConfigLexicon::LOGIN_QRCODE_ONETIME)) {
				// TRANSLATORS Fallback name for the temporary app password when using the QR code login
				$name = $this->l->t('One time login');
				$type = IToken::ONETIME_TOKEN;
				$scope = [];
			} else {
				// TRANSLATORS Fallback name for the app password when using the QR code login
				$name = $this->l->t('QR Code login');
				$type = IToken::PERMANENT_TOKEN;
				$scope = null;
			}
		} elseif ($name === '') {
			// No name is only allowed for one time logins
			return $this->getServiceNotAvailableResponse();
		} else {
			$type = IToken::PERMANENT_TOKEN;
			try {
				$scope = $scopes === null ? null : $this->tokenScopes->updateScope([], [TokenScopes::KEY => $scopes], $this->grantableApps->getAppIds());
			} catch (\InvalidArgumentException $e) {
				return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
			}
		}

		if (mb_strlen($name) > 128) {
			$name = mb_substr($name, 0, 120) . '…';
		}

		$token = $this->generateRandomDeviceToken();
		$deviceToken = $this->tokenProvider->generateToken(
			$token,
			$this->userId,
			$loginName,
			$password,
			$name,
			$type,
			scope: $scope,
		);
		$tokenData = $deviceToken->jsonSerialize();
		$tokenData['canDelete'] = true;
		$tokenData['canRename'] = true;

		$this->publishActivity(Provider::APP_TOKEN_CREATED, $deviceToken->getId(), ['name' => $deviceToken->getName()]);
		$this->auditLog(
			'App password with ID "%s" and name "%s" was created',
			['tokenId' => $deviceToken->getId(), 'tokenName' => $deviceToken->getName()],
			'auth.app_password.created',
		);

		return new JSONResponse([
			'token' => $token,
			'loginName' => $loginName,
			'deviceToken' => $tokenData,
		]);
	}

	private function getServiceNotAvailableResponse(): JSONResponse {
		$resp = new JSONResponse();
		$resp->setStatus(Http::STATUS_SERVICE_UNAVAILABLE);
		return $resp;
	}

	/**
	 * Return a 25 digit device password
	 *
	 * Example: AbCdE-fGhJk-MnPqR-sTwXy-23456
	 */
	private function generateRandomDeviceToken(): string {
		$groups = [];
		for ($i = 0; $i < 5; $i++) {
			$groups[] = $this->random->generate(5, ISecureRandom::CHAR_HUMAN_READABLE);
		}
		return implode('-', $groups);
	}

	private function checkAppToken(): bool {
		return $this->session->exists('app_password');
	}

	#[NoSubAdminRequired]
	#[NoAdminRequired]
	#[PasswordConfirmationRequired(strict: true)]
	public function destroy(int $id): JSONResponse {
		if ($this->checkAppToken()) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}

		assert($this->userId !== null);
		$token = $this->tokenProvider->getLoginOfUser($this->userId, $id);
		if ($token === null) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}

		// Deleting a wipe-pending token cancels the pending wipe; the device
		// may already be uninstalled so we allow it, but record it under a
		// distinct subject so the audit trail captures the consequence.
		$subject = $token->getType() === IToken::WIPE_TOKEN ? Provider::APP_TOKEN_DELETED_WIPE_CANCELLED : Provider::APP_TOKEN_DELETED;

		$this->tokenProvider->invalidateTokenById($this->userId, $id);
		$this->publishActivity($subject, $id, ['name' => $token->getName()]);
		$this->auditLog('App password with ID "%s" was deleted', ['tokenId' => $id], 'auth.app_password.deleted');
		return new JSONResponse([]);
	}

	/**
	 * Revoke the logins of the current user other than the session's own.
	 *
	 * Wipe-pending logins are kept too: revoking one cancels its pending wipe, so
	 * that stays a per-login decision.
	 */
	#[NoSubAdminRequired]
	#[NoAdminRequired]
	#[PasswordConfirmationRequired(strict: true)]
	public function destroyOthers(): JSONResponse {
		if ($this->checkAppToken()) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}

		if ($this->userSession->getImpersonatingUserID() !== null) {
			return $this->getServiceNotAvailableResponse();
		}

		try {
			$currentToken = $this->tokenProvider->getToken($this->session->getId());
			$currentLoginId = $this->tokenProvider->getLoginId($currentToken);
		} catch (SessionNotAvailableException|InvalidTokenException) {
			return $this->getServiceNotAvailableResponse();
		}

		$revoked = [];
		foreach ($this->tokenProvider->getAllLoginsOfUser($this->userId) as $loginId => $token) {
			if ($loginId === $currentLoginId || $token->getType() === IToken::WIPE_TOKEN) {
				continue;
			}

			$this->tokenProvider->invalidateTokenById($this->userId, $loginId);
			$revoked[] = $loginId;
			$this->auditLog('App password with ID "%s" was deleted', ['tokenId' => $loginId], 'auth.app_password.deleted');
		}
		// The other session tokens of this browser login
		$this->tokenProvider->invalidateOtherTokensOfLogin($currentToken);

		if ($revoked !== []) {
			// One aggregate entry rather than one per login, so a bulk revoke does not bury the feed.
			$this->publishActivity(Provider::APP_TOKEN_DELETED_ALL, null, ['count' => count($revoked)]);
		}

		return new JSONResponse(['revoked' => $revoked]);
	}

	#[NoSubAdminRequired]
	#[NoAdminRequired]
	#[PasswordConfirmationRequired(strict: true)]
	public function update(int $id, array $scope, string $name): JSONResponse {
		if ($this->checkAppToken()) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}

		assert($this->userId !== null);
		$token = $this->tokenProvider->getLoginOfUser($this->userId, $id);
		if ($token === null || $token->getType() === IToken::WIPE_TOKEN) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}

		$currentName = $token->getName();
		$currentScope = $token->getScopeAsArray();

		if ($name !== $currentName) {
			$name = trim($name);
			if ($name === '') {
				return new JSONResponse([], Http::STATUS_BAD_REQUEST);
			}
		}

		try {
			$newScope = $this->tokenScopes->updateScope($currentScope, $scope, $this->grantableApps->getAppIds());
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		$changedScope = null;
		if ($newScope !== $currentScope) {
			$changedScope = $newScope;
			$newScopes = $this->tokenScopes->fromBlob($newScope);
			if ($newScopes !== $this->tokenScopes->fromBlob($currentScope)) {
				$this->publishActivity(Provider::APP_TOKEN_SCOPES_CHANGED, $id, ['name' => $currentName]);
				$this->auditLog(
					'Scopes of app password with ID "%s" were changed to "%s"',
					['tokenId' => $id, 'scopes' => $newScopes === null ? 'all' : implode(', ', $newScopes)],
					'auth.app_password.scope_changed',
				);
			} elseif ($newScope[IToken::SCOPE_FILESYSTEM] !== ($currentScope[IToken::SCOPE_FILESYSTEM] ?? false)) {
				// Only legacy tokens without scopes flip filesystem on its own
				$this->publishActivity($newScope[IToken::SCOPE_FILESYSTEM] ? Provider::APP_TOKEN_FILESYSTEM_GRANTED : Provider::APP_TOKEN_FILESYSTEM_REVOKED, $id, ['name' => $currentName]);
				$this->auditLog(
					'Filesystem access of app password with ID "%s" was %s',
					['tokenId' => $id, 'filesystemAccess' => $newScope[IToken::SCOPE_FILESYSTEM] ? 'granted' : 'revoked'],
					'auth.app_password.scope_changed',
				);
			}
		}

		if (mb_strlen($name) > 128) {
			$name = mb_substr($name, 0, 120) . '…';
		}

		$newName = null;
		if ($token instanceof INamedToken && $name !== $currentName) {
			$newName = $name;
			$this->publishActivity(Provider::APP_TOKEN_RENAMED, $id, ['name' => $currentName, 'newName' => $name]);
		}

		if ($newName !== null || $changedScope !== null) {
			$this->tokenProvider->updateLogin($this->userId, $id, $newName, $changedScope);
		}
		return new JSONResponse(['scope' => $newScope]);
	}

	/**
	 * @param int|null $id Login the event is about, or null for events that span several logins
	 */
	private function publishActivity(string $subject, ?int $id, array $parameters = []): void {
		$event = $this->activityManager->generateEvent();
		$event->setApp('settings')
			->setType('security')
			->setAffectedUser($this->userId)
			->setAuthor($this->userId)
			->setSubject($subject, $parameters);

		if ($id !== null) {
			$event->setObject('app_token', $id, 'App Password');
		}

		try {
			$this->activityManager->publish($event);
		} catch (BadMethodCallException $e) {
			$this->logger->warning('could not publish activity', ['exception' => $e]);
		}
	}

	private function auditLog(string $message, array $parameters, string $operation): void {
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent($message, $parameters, false, $operation));
	}

	/**
	 * @throws InvalidTokenException
	 */
	#[NoSubAdminRequired]
	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	public function wipe(int $id): JSONResponse {
		if ($this->checkAppToken()) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}

		assert($this->userId !== null);
		$token = $this->tokenProvider->getLoginOfUser($this->userId, $id);
		if ($token === null || $token->getType() === IToken::WIPE_TOKEN) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}

		if (!$this->remoteWipe->markTokenForWipe($token)) {
			return new JSONResponse([], Http::STATUS_BAD_REQUEST);
		}
		$this->auditLog('Remote wipe was requested for app password with ID "%s"', ['tokenId' => $id], 'auth.remote_wipe.requested');

		return new JSONResponse([]);
	}
}
