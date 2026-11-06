<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\Token;

use OC\Authentication\Exceptions\ExpiredTokenException;
use OC\Authentication\Exceptions\InvalidTokenException;
use OC\Authentication\Exceptions\PasswordlessTokenException;
use OC\Authentication\Exceptions\TokenMaxLifetimeExpiredException;
use OC\Authentication\Exceptions\TokenPasswordExpiredException;
use OC\Authentication\Exceptions\WipeTokenException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Authentication\Events\TokenInvalidatedEvent;
use OCP\Authentication\Token\IToken as OCPIToken;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use OCP\Security\IHasher;
use Psr\Log\LoggerInterface;

class PublicKeyTokenProvider implements IProvider {
	public const TOKEN_MIN_LENGTH = 22;

	/** Token cache TTL in seconds */
	private const int TOKEN_CACHE_TTL = 10;

	/**
	 * Maximum plaintext size for a 2048-bit RSA key using OAEP with SHA-1:
	 * 256 - (2 * 20) - 2 = 214 bytes.
	 */
	private const int RSA_2048_OAEP_MAX_PLAINTEXT_LENGTH = 214;

	use TTransactional;

	/** @var ICache */
	private $cache;

	public function __construct(
		private PublicKeyTokenMapper $mapper,
		private ICrypto $crypto,
		private IConfig $config,
		private IDBConnection $db,
		private LoggerInterface $logger,
		private ITimeFactory $time,
		private IHasher $hasher,
		ICacheFactory $cacheFactory,
		private IEventDispatcher $eventDispatcher,
	) {
		$this->cache = $cacheFactory->isLocalCacheAvailable()
			? $cacheFactory->createLocal('authtoken_')
			: $cacheFactory->createInMemory();
	}

	/**
	 * {@inheritDoc}
	 */
	#[\Override]
	public function generateToken(string $token,
		string $uid,
		string $loginName,
		?string $password,
		string $name,
		int $type = OCPIToken::TEMPORARY_TOKEN,
		int $remember = OCPIToken::DO_NOT_REMEMBER,
		?array $scope = null,
		?int $expires = null,
		?TokenOrigin $origin = null,
	): OCPIToken {
		if (strlen($token) < self::TOKEN_MIN_LENGTH) {
			$exception = new InvalidTokenException('Token is too short, minimum of ' . self::TOKEN_MIN_LENGTH . ' characters is required, ' . strlen($token) . ' characters given');
			$this->logger->error('Invalid token provided when generating new token', ['exception' => $exception]);
			throw $exception;
		}

		if (mb_strlen($name) > 128) {
			$name = mb_substr($name, 0, 120) . '…';
		}

		// We need to check against one old token to see if there is a password
		// hash that we can reuse for detecting outdated passwords
		$randomOldToken = $this->mapper->getFirstTokenForUser($uid);
		$oldTokenMatches = $randomOldToken && $randomOldToken->getPasswordHash() && $password !== null && $this->hasher->verify(sha1($password) . $password, $randomOldToken->getPasswordHash());

		$dbToken = $this->newToken($token, $uid, $loginName, $password, $name, $type, $remember, $expires);
		$dbToken->setOrigin($origin?->value);

		if ($oldTokenMatches) {
			$dbToken->setPasswordHash($randomOldToken->getPasswordHash());
		}

		if ($scope !== null) {
			$dbToken->setScope($scope);
		}

		$this->mapper->insert($dbToken);

		if (!$oldTokenMatches && $password !== null) {
			$this->updatePasswords($uid, $password);
		}

		// Add the token to the cache
		$this->cacheToken($dbToken);

		return $dbToken;
	}

	#[\Override]
	public function getToken(string $tokenId, bool $allowReadFromCache = true): OCPIToken {
		/**
		 * Token length: 72
		 * @see \OC\Core\Controller\ClientFlowLoginController::generateAppPassword
		 * @see \OC\Core\Controller\AppPasswordController::getAppPassword
		 * @see \OC\Core\Command\User\AddAppPassword::execute
		 * @see \OC\Core\Service\LoginFlowV2Service::flowDone
		 * @see \OCA\Talk\MatterbridgeManager::generatePassword
		 * @see \OCA\Preferred_Providers\Controller\PasswordController::generateAppPassword
		 * @see \OCA\GlobalSiteSelector\TokenHandler::generateAppPassword
		 *
		 * Token length: 22-256 - https://www.php.net/manual/en/session.configuration.php#ini.session.sid-length
		 * @see \OC\User\Session::createSessionToken
		 *
		 * Token length: 29
		 * @see \OCA\Settings\Controller\AuthSettingsController::generateRandomDeviceToken
		 * @see \OCA\Registration\Service\RegistrationService::generateAppPassword
		 */
		if (strlen($tokenId) < self::TOKEN_MIN_LENGTH) {
			throw new InvalidTokenException('Token is too short for a generated token, should be the password during basic auth');
		}

		$tokenHash = $this->hashToken($tokenId);
		if ($allowReadFromCache) {
			if ($token = $this->getTokenFromCache($tokenHash)) {
				$this->checkToken($token);
				return $token;
			}
		}

		try {
			$token = $this->mapper->getToken($tokenHash);
			$this->cacheToken($token);
		} catch (DoesNotExistException $ex) {
			try {
				$token = $this->mapper->getToken($this->hashTokenWithEmptySecret($tokenId));
				$token = $this->rotate($token, $tokenId, $tokenId);
			} catch (DoesNotExistException) {
				$this->cacheInvalidHash($tokenHash);
				throw new InvalidTokenException('Token does not exist: ' . $ex->getMessage(), 0, $ex);
			}
		}

		$this->checkToken($token);

		return $token;
	}

	/**
	 * @throws InvalidTokenException when token doesn't exist
	 */
	private function getTokenFromCache(string $tokenHash): ?PublicKeyToken {
		$serializedToken = $this->cache->get($tokenHash);
		if ($serializedToken === false) {
			return null;
		}

		if ($serializedToken === null) {
			return null;
		}

		$token = unserialize($serializedToken, [
			'allowed_classes' => [PublicKeyToken::class],
		]);

		return $token instanceof PublicKeyToken ? $token : null;
	}

	private function cacheToken(PublicKeyToken $token): void {
		$this->cache->set($token->getToken(), serialize($token), self::TOKEN_CACHE_TTL);
	}

	private function cacheInvalidHash(string $tokenHash): void {
		// Invalid entries can be kept longer in cache since it’s unlikely to reuse them
		$this->cache->set($tokenHash, false, self::TOKEN_CACHE_TTL * 2);
	}

	#[\Override]
	public function getTokenById(int $tokenId): OCPIToken {
		try {
			$token = $this->mapper->getTokenById($tokenId);
		} catch (DoesNotExistException $ex) {
			throw new InvalidTokenException("Token with ID $tokenId does not exist: " . $ex->getMessage(), 0, $ex);
		}

		$this->checkToken($token);

		return $token;
	}

	private function checkToken(PublicKeyToken $token): void {
		if ($token->getType() === OCPIToken::WIPE_TOKEN) {
			throw new WipeTokenException($token);
		}

		// Checked before expires: OAuth2 refreshes tokens that are only past their expires date
		if ((int)$token->getMaxExpires() !== 0 && $token->getMaxExpires() < $this->time->getTime()) {
			throw new TokenMaxLifetimeExpiredException($token);
		}

		if ((int)$token->getExpires() !== 0 && $token->getExpires() < $this->time->getTime()) {
			throw new ExpiredTokenException($token);
		}

		if ($token->getSupersededAt() !== null
			&& $token->getSupersededAt() < $this->time->getTime() - self::SUPERSEDED_GRACE_PERIOD) {
			throw new InvalidTokenException('The session token was renewed');
		}

		if ($token->getPasswordInvalid() === true) {
			//The password is invalid we should throw an TokenPasswordExpiredException
			throw new TokenPasswordExpiredException($token);
		}
	}

	#[\Override]
	public function renewSessionToken(string $oldSessionId, string $sessionId): OCPIToken {
		return $this->renew($oldSessionId, $sessionId, false);
	}

	#[\Override]
	public function renewSessionTokenWithGracePeriod(string $oldSessionId, string $sessionId, ?\Closure $store = null): OCPIToken {
		return $this->renew($oldSessionId, $sessionId, true, $store);
	}

	/**
	 * @param bool $keepSource Keep the old token valid for the grace period instead of deleting it
	 * @param ?\Closure():void $store Runs in the transaction of the renewal
	 * @throws InvalidTokenException
	 */
	private function renew(
		#[\SensitiveParameter]
		string $oldSessionId,
		#[\SensitiveParameter]
		string $sessionId,
		bool $keepSource,
		?\Closure $store = null,
	): PublicKeyToken {
		$token = $this->getToken($oldSessionId, allowReadFromCache: false);

		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		$keyPair = $this->keyPairLike($token);
		$renewal = $this->atomicRetryOutermost(function () use ($token, $oldSessionId, $sessionId, $keyPair, $keepSource, $store): array {
			$source = $this->lockSessionToken($token);
			$newToken = $this->newSessionTokenOfLogin($source, $oldSessionId, $sessionId, $keyPair);
			if ($keepSource) {
				// Written on every renewal, as some database clusters detect conflicting writes but don't share row locks.
				// An unchanged value would not be written.
				$source->setLastActivity(max($this->time->getTime(), $source->getLastActivity() + 1));
				if ($source->getSupersededAt() === null) {
					$source->setSupersededAt($this->time->getTime());
				}
				$this->mapper->update($source);
			} elseif (!$this->mapper->deleteSessionToken($source->getId())) {
				// Without row locks, as on SQLite, deleting first is what lets only one request renew the token
				throw new InvalidTokenException('The session token was renewed or invalidated meanwhile');
			}
			$this->mapper->insert($newToken);
			if ($store !== null) {
				$store();
			}

			return ['source' => $source, 'newToken' => $newToken];
		});
		if ($keepSource) {
			$this->cacheToken($renewal['source']);
		} else {
			$this->cacheInvalidHash($token->getToken());
		}
		$this->cacheToken($renewal['newToken']);

		return $renewal['newToken'];
	}

	/**
	 * Lock the session token $token until the end of the transaction, and read its current state
	 *
	 * @throws InvalidTokenException when its row holds another token now, or it can't be used
	 */
	private function lockSessionToken(PublicKeyToken $token): PublicKeyToken {
		try {
			$current = $this->mapper->getTokenById($token->getId(), true);
		} catch (DoesNotExistException $e) {
			throw new InvalidTokenException('The session token was renewed or invalidated meanwhile', 0, $e);
		}
		$this->checkToken($current);
		if ($current->getToken() !== $token->getToken()
			|| $current->getType() !== OCPIToken::TEMPORARY_TOKEN) {
			throw new InvalidTokenException('Only session tokens can be renewed');
		}
		return $current;
	}

	/**
	 * A key pair of the size of the key of $token. Generated before locking the token, as that takes a while.
	 *
	 * @return array{privateKey: string, publicKey: string}
	 * @throws \RuntimeException when OpenSSL reports a problem
	 */
	private function keyPairLike(PublicKeyToken $token): array {
		$publicKey = openssl_pkey_get_public($token->getPublicKey());
		$details = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
		return $this->generateKeyPair($details === false ? 2048 : $details['bits']);
	}

	/**
	 * A new, not yet stored session token for $sessionId in the login of $token, the session token of $sourceSessionId
	 *
	 * @param array{privateKey: string, publicKey: string} $keyPair
	 */
	private function newSessionTokenOfLogin(
		PublicKeyToken $token,
		#[\SensitiveParameter]
		string $sourceSessionId,
		#[\SensitiveParameter]
		string $sessionId,
		#[\SensitiveParameter]
		array $keyPair,
	): PublicKeyToken {
		$password = null;
		if (!is_null($token->getPassword())) {
			// Not invalidated on failure, the transaction this runs in is rolled back
			$privateKey = $this->decrypt($token->getPrivateKey(), $sourceSessionId);
			$password = $this->decryptPassword($token->getPassword(), $privateKey);
		}

		$newToken = $this->newToken(
			$sessionId,
			$token->getUID(),
			$token->getLoginName(),
			$password,
			$token->getName(),
			OCPIToken::TEMPORARY_TOKEN,
			$token->getRemember(),
			$token->getExpires(),
			$token->getPasswordHash(),
			$keyPair,
		);
		if ($token->getScope() !== '') {
			$newToken->setScope($token->getScopeAsArray());
		}
		$newToken->setLoginId($token->getLoginId());

		return $newToken;
	}

	#[\Override]
	public function invalidateToken(string $token) {
		$tokenHash = $this->hashToken($token);
		try {
			// Transactions read from the primary, a replica may not know the token yet
			$tokenEntry = $this->atomic(fn (): PublicKeyToken => $this->mapper->getToken($tokenHash), $this->db);
			$this->invalidateTokensOfLogin($tokenEntry->getUID(), $tokenEntry->getLoginId());
		} catch (DoesNotExistException) {
		}
		$this->mapper->invalidate($this->hashTokenWithEmptySecret($token));
		$this->cacheInvalidHash($tokenHash);
	}

	#[\Override]
	public function invalidateTokenById(string $uid, int $id): bool {
		return $this->invalidateTokensOfLogin($uid, $id);
	}

	#[\Override]
	public function invalidateOtherTokensOfLogin(OCPIToken $token): void {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		$this->invalidateTokensOfLogin($token->getUID(), $token->getLoginId(), $token->getId());
	}

	/**
	 * Delete every token of a login of $uid, except the token $keptTokenId
	 *
	 * @param int $id The id of the login or of any of its tokens
	 * @return bool Whether there was a token to delete
	 */
	private function invalidateTokensOfLogin(string $uid, int $id, ?int $keptTokenId = null): bool {
		$tokens = $this->atomicRetryOutermost(function () use ($uid, $id, $keptTokenId): array {
			$tokens = array_filter(
				$this->lockTokensOfLogin($uid, $id),
				static fn (PublicKeyToken $token): bool => $token->getId() !== $keptTokenId,
			);
			foreach ($tokens as $token) {
				$this->mapper->delete($token);
			}
			return $tokens;
		});
		foreach ($tokens as $token) {
			$this->cacheInvalidHash($token->getToken());
			$this->eventDispatcher->dispatchTyped(new TokenInvalidatedEvent($token));
		}
		return $tokens !== [];
	}

	/**
	 * Lock every token of a login of $uid until the end of the transaction
	 *
	 * Renewals lock their source until the new token is stored, so waiting for those locks can reveal tokens that were
	 * not stored yet. The tokens are locked until there are no others, which blocks later renewals. They are locked one
	 * by one, as MySQL would lock other tokens of the user as well while searching for those of the login.
	 *
	 * @param int $id The id of the login or of any of its tokens
	 * @return list<PublicKeyToken>
	 */
	private function lockTokensOfLogin(string $uid, int $id): array {
		$loginId = $this->resolveLoginId($id);
		/** @var array<int, ?PublicKeyToken> $tokens */
		$tokens = [];
		do {
			$unlocked = array_filter(
				$this->mapper->getTokensOfLogin($uid, $loginId),
				static fn (PublicKeyToken $token): bool => !array_key_exists($token->getId(), $tokens),
			);
			foreach ($unlocked as $token) {
				try {
					$tokens[$token->getId()] = $this->mapper->getTokenById($token->getId(), true);
				} catch (DoesNotExistException) {
					$tokens[$token->getId()] = null;
				}
			}
		} while ($unlocked !== []);

		return array_values(array_filter($tokens));
	}

	/**
	 * Run $fn in a transaction and retry it when the database refuses it because of a concurrent one. Inside another
	 * transaction it is not retried, as the database can end that one as a whole.
	 *
	 * @template T
	 * @param \Closure(): T $fn
	 * @return T
	 */
	private function atomicRetryOutermost(\Closure $fn): mixed {
		return $this->db->inTransaction()
			? $this->atomic($fn, $this->db)
			: $this->atomicRetry($fn, $this->db);
	}

	/**
	 * The login of the token $id, or $id itself when that token is gone, as the id of a login outlives its first token
	 */
	private function resolveLoginId(int $id): int {
		try {
			return $this->mapper->getTokenById($id)->getLoginId();
		} catch (DoesNotExistException) {
			return $id;
		}
	}

	#[\Override]
	public function getLoginOfUser(string $uid, int $id): ?OCPIToken {
		$tokens = $this->mapper->getTokensOfLogin($uid, $this->resolveLoginId($id));
		return $tokens === [] ? null : $this->mostRecentlyUsed($tokens);
	}

	#[\Override]
	public function getLoginsOfUser(string $uid): array {
		$logins = [];
		foreach ($this->mapper->getTokenByUser($uid) as $token) {
			$logins[$token->getLoginId()][] = $token;
		}
		return array_map($this->mostRecentlyUsed(...), $logins);
	}

	#[\Override]
	public function getAllLoginsOfUser(string $uid): iterable {
		$seen = [];
		foreach ($this->mapper->getAllTokensByUser($uid) as $token) {
			$loginId = $token->getLoginId();
			if (!isset($seen[$loginId])) {
				$seen[$loginId] = true;
				yield $loginId => $token;
			}
		}
	}

	/**
	 * @param non-empty-list<PublicKeyToken> $tokens
	 */
	private function mostRecentlyUsed(array $tokens): PublicKeyToken {
		usort($tokens, fn (PublicKeyToken $a, PublicKeyToken $b): int => $b->getLastActivity() <=> $a->getLastActivity());
		return $tokens[0];
	}

	#[\Override]
	public function updateLogin(string $uid, int $id, ?string $name, ?array $scope): void {
		$this->updateTokensOfLogin($uid, $id, static function (PublicKeyToken $token) use ($name, $scope): void {
			if ($name !== null) {
				$token->setName($name);
			}
			if ($scope !== null) {
				$token->setScope($scope);
			}
		});
	}

	#[\Override]
	public function getLoginId(OCPIToken $token): int {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		return $token->getLoginId();
	}

	#[\Override]
	public function markForWipe(OCPIToken $token): array {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		return $this->updateTokensOfLogin($token->getUID(), $token->getLoginId(), static function (PublicKeyToken $loginToken): void {
			$loginToken->wipe();
		});
	}

	/**
	 * Apply $change to every token of a login of $uid and store them, caching them once committed
	 *
	 * @param int $id The id of the login or of any of its tokens
	 * @param \Closure(PublicKeyToken): void $change
	 * @return list<PublicKeyToken> The changed tokens
	 */
	private function updateTokensOfLogin(string $uid, int $id, \Closure $change): array {
		$tokens = $this->atomicRetryOutermost(function () use ($uid, $id, $change): array {
			$tokens = $this->lockTokensOfLogin($uid, $id);
			foreach ($tokens as $token) {
				$change($token);
				$this->mapper->update($token);
			}
			return $tokens;
		});
		foreach ($tokens as $token) {
			$this->cacheToken($token);
		}
		return $tokens;
	}

	#[\Override]
	public function invalidateOldTokens() {
		$olderThan = $this->time->getTime() - $this->config->getSystemValueInt('session_lifetime', 60 * 60 * 24);
		$this->logger->debug('Invalidating session tokens older than ' . date('c', $olderThan), ['app' => 'cron']);
		$this->mapper->invalidateOld($olderThan, OCPIToken::TEMPORARY_TOKEN, OCPIToken::DO_NOT_REMEMBER);

		$rememberThreshold = $this->time->getTime() - $this->config->getSystemValueInt('remember_login_cookie_lifetime', 60 * 60 * 24 * 15);
		$this->logger->debug('Invalidating remembered session tokens older than ' . date('c', $rememberThreshold), ['app' => 'cron']);
		$this->mapper->invalidateOld($rememberThreshold, OCPIToken::TEMPORARY_TOKEN, OCPIToken::REMEMBER);

		$wipeThreshold = $this->time->getTime() - $this->config->getSystemValueInt('token_auth_wipe_token_retention', 60 * 60 * 24 * 60);
		$this->logger->debug('Invalidating auth tokens marked for remote wipe older than ' . date('c', $wipeThreshold), ['app' => 'cron']);
		$this->mapper->invalidateOld($wipeThreshold, OCPIToken::WIPE_TOKEN);

		$authTokenThreshold = $this->time->getTime() - $this->config->getSystemValueInt('token_auth_token_retention', 60 * 60 * 24 * 365);
		$this->logger->debug('Invalidating auth tokens older than ' . date('c', $authTokenThreshold), ['app' => 'cron']);
		$this->mapper->invalidateOld($authTokenThreshold, OCPIToken::PERMANENT_TOKEN);

		// Tokens past their explicit expiration date can't be used anymore. They are kept for a grace period,
		// so a client still sending one is rejected quietly instead of counting as a failed login.
		$expiredThreshold = $this->time->getTime() - $this->config->getSystemValueInt('token_auth_expired_token_retention', 60 * 60 * 24 * 7);
		$this->logger->debug('Deleting auth tokens that expired before ' . date('c', $expiredThreshold), ['app' => 'cron']);
		$this->mapper->invalidateExpired($expiredThreshold);

		$supersededThreshold = $this->time->getTime() - self::SUPERSEDED_GRACE_PERIOD;
		$this->logger->debug('Deleting session tokens superseded before ' . date('c', $supersededThreshold), ['app' => 'cron']);
		$this->mapper->deleteSuperseded($supersededThreshold);
	}

	#[\Override]
	public function invalidateLastUsedBefore(string $uid, int $before): void {
		$this->atomicRetryOutermost(fn (): int => $this->mapper->invalidateLastUsedBefore($uid, $before));
	}

	#[\Override]
	public function updateToken(OCPIToken $token) {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}
		$this->mapper->update($token);
		$this->cacheToken($token);
	}

	#[\Override]
	public function updateTokenActivity(OCPIToken $token) {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		$activityInterval = $this->config->getSystemValueInt('token_auth_activity_update', 60);
		$activityInterval = min(max($activityInterval, 0), 300);

		/** @var PublicKeyToken $token */
		$now = $this->time->getTime();
		if ($token->getLastActivity() < ($now - $activityInterval)) {
			$token->setLastActivity($now);
			$this->mapper->updateActivity($token, $now);
			$this->cacheToken($token);
		}
	}

	#[\Override]
	public function getTokenByUser(string $uid): array {
		return $this->mapper->getTokenByUser($uid);
	}

	#[\Override]
	public function getAllTokensByUser(string $uid): iterable {
		return $this->mapper->getAllTokensByUser($uid);
	}

	#[\Override]
	public function getPassword(OCPIToken $savedToken, string $tokenId): string {
		if (!($savedToken instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		if ($savedToken->getPassword() === null) {
			throw new PasswordlessTokenException();
		}

		// Decrypt private key with tokenId
		$privateKey = $this->decryptOrInvalidate($savedToken->getPrivateKey(), $tokenId);

		// Decrypt password with private key
		return $this->decryptPassword($savedToken->getPassword(), $privateKey);
	}

	#[\Override]
	public function setPassword(
		OCPIToken $token,
		#[\SensitiveParameter]
		string $tokenId,
		#[\SensitiveParameter]
		string $password,
	) {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		$hashedPassword = $this->hashPassword($password);
		$this->atomicRetryOutermost(function () use ($password, $hashedPassword, $token): void {
			// When changing passwords all temp tokens are deleted
			$this->mapper->deleteTempToken($token);

			// Update the password for all tokens
			$tokens = $this->mapper->getTokenByUser($token->getUID());
			foreach ($tokens as $t) {
				$publicKey = $t->getPublicKey();
				$t->setPassword($this->encryptPassword($password, $publicKey));
				$t->setPasswordHash($hashedPassword);
				$this->updateToken($t);
			}
		});
	}

	private function hashPassword(string $password): string {
		return $this->hasher->hash(sha1($password) . $password);
	}

	#[\Override]
	public function rotate(OCPIToken $token, string $oldTokenId, string $newTokenId): PublicKeyToken {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		// The given token might come from the cache, so rotate what is stored:
		// it might have been invalidated, rotated or changed in the meantime
		$oldTokenHash = $token->getToken();
		try {
			$token = $this->mapper->getToken($oldTokenHash);
		} catch (DoesNotExistException $ex) {
			$this->cacheInvalidHash($oldTokenHash);
			throw new InvalidTokenException('Token does not exist: ' . $ex->getMessage(), 0, $ex);
		}
		if ($token->getType() === OCPIToken::WIPE_TOKEN) {
			$this->cacheToken($token);
			throw new WipeTokenException($token);
		}

		// Decrypt private key with oldTokenId
		$privateKey = $this->decryptOrInvalidate($token->getPrivateKey(), $oldTokenId);
		// Encrypt with the new token
		$token->setPrivateKey($this->encrypt($privateKey, $newTokenId));

		$newTokenHash = $this->hashToken($newTokenId);
		$token->setToken($newTokenHash);
		$this->updateToken($token);

		if ($oldTokenHash !== $newTokenHash) {
			$this->cacheInvalidHash($oldTokenHash);
		}

		return $token;
	}

	private function encrypt(string $plaintext, string $token): string {
		$secret = $this->config->getSystemValueString('secret');
		return $this->crypto->encrypt($plaintext, $token . $secret);
	}

	/**
	 * @throws InvalidTokenException
	 */
	private function decryptOrInvalidate(string $cipherText, string $token): string {
		try {
			return $this->decrypt($cipherText, $token);
		} catch (InvalidTokenException $ex) {
			// Delete the invalid token
			$this->invalidateToken($token);
			throw $ex;
		}
	}

	/**
	 * @throws InvalidTokenException when $cipherText can't be decrypted with $token
	 */
	private function decrypt(string $cipherText, string $token): string {
		$secret = $this->config->getSystemValueString('secret');
		try {
			return $this->crypto->decrypt($cipherText, $token . $secret);
		} catch (\Exception $ex) {
			// Retry with empty secret as a fallback for instances where the secret might not have been set by accident
			try {
				return $this->crypto->decrypt($cipherText, $token);
			} catch (\Exception $ex2) {
				throw new InvalidTokenException('Could not decrypt token password: ' . $ex->getMessage(), 0, $ex2);
			}
		}
	}

	private function encryptPassword(string $password, string $publicKey): string {
		if (!openssl_public_encrypt($password, $encryptedPassword, $publicKey, OPENSSL_PKCS1_OAEP_PADDING)) {
			// Never store missing or invalid ciphertext when password encryption fails.
			$this->logOpensslError();
			throw new \RuntimeException('OpenSSL reported a problem');
		}

		return base64_encode($encryptedPassword);
	}

	private function decryptPassword(string $encryptedPassword, string $privateKey): string {
		$encryptedPassword = base64_decode($encryptedPassword);
		openssl_private_decrypt($encryptedPassword, $password, $privateKey, OPENSSL_PKCS1_OAEP_PADDING);

		return $password;
	}

	private function hashToken(string $token): string {
		$secret = $this->config->getSystemValueString('secret');
		return hash('sha512', $token . $secret);
	}

	/**
	 * @deprecated 26.0.0 Fallback for instances where the secret might not have been set by accident
	 */
	private function hashTokenWithEmptySecret(string $token): string {
		return hash('sha512', $token);
	}

	/**
	 * @param ?string $passwordHash The hash of $password if already known
	 * @param ?array{privateKey: string, publicKey: string} $keyPair The key pair of the token if already generated
	 * @throws \RuntimeException when the password cannot be stored or OpenSSL reports a problem
	 */
	private function newToken(
		#[\SensitiveParameter]
		string $token,
		string $uid,
		string $loginName,
		#[\SensitiveParameter]
		?string $password,
		string $name,
		int $type,
		int $remember,
		?int $expires,
		?string $passwordHash = null,
		?array $keyPair = null,
	): PublicKeyToken {
		$dbToken = new PublicKeyToken();
		$dbToken->setUid($uid);
		$dbToken->setLoginName($loginName);

		$storeCryptedPassword = $password !== null
			&& $this->config->getSystemValueBool('auth.storeCryptedPassword', true);
		$passwordLength = $storeCryptedPassword ? strlen($password) : 0;

		if ($storeCryptedPassword && $passwordLength > IUserManager::MAX_PASSWORD_LENGTH) {
			throw new \RuntimeException(sprintf(
				'Storing an encrypted password longer than %d bytes in an authentication token is not supported.',
				IUserManager::MAX_PASSWORD_LENGTH,
			));
		}

		$requiredKeySize = $storeCryptedPassword
			&& $passwordLength > self::RSA_2048_OAEP_MAX_PLAINTEXT_LENGTH
			? 4096
			: 2048;

		['privateKey' => $privateKey, 'publicKey' => $publicKey] = $keyPair
			?? $this->generateKeyPair($requiredKeySize);

		$dbToken->setPublicKey($publicKey);
		$dbToken->setPrivateKey($this->encrypt($privateKey, $token));

		if ($storeCryptedPassword) {
			$dbToken->setPassword($this->encryptPassword($password, $publicKey));
			$dbToken->setPasswordHash($passwordHash ?? $this->hashPassword($password));
		}

		$dbToken->setName($name);
		$dbToken->setToken($this->hashToken($token));
		$dbToken->setType($type);
		$dbToken->setRemember($remember);
		$dbToken->setLastActivity($this->time->getTime());
		$dbToken->setLastCheck($this->time->getTime());
		$dbToken->setVersion(PublicKeyToken::VERSION);

		$maxLifetime = $this->config->getSystemValueInt('token_auth_max_lifetime', 0);
		if ($type === OCPIToken::PERMANENT_TOKEN && $maxLifetime > 0) {
			$maxExpires = $this->time->getTime() + $maxLifetime;
			$dbToken->setMaxExpires($maxExpires);
			if (!$expires || $expires > $maxExpires) {
				$expires = $maxExpires;
			}
		}

		if ($expires !== null) {
			$dbToken->setExpires($expires);
		} elseif ($type === OCPIToken::ONETIME_TOKEN) {
			// Minimum duration is 2 minutes as shown in the UI
			$expirationDuration = max(120, $this->config->getSystemValueInt('auth_onetime_token_validity', 120));
			$dbToken->setExpires($this->time->getTime() + $expirationDuration);
		}

		return $dbToken;
	}

	/**
	 * @return array{privateKey: string, publicKey: string}
	 * @throws \RuntimeException when OpenSSL reports a problem
	 */
	private function generateKeyPair(int $bits): array {
		$config = array_merge([
			'digest_alg' => 'sha512',
			'private_key_bits' => $bits,
		], $this->config->getSystemValue('openssl', []));

		// Generate new key
		$res = openssl_pkey_new($config);
		if ($res === false) {
			$this->logOpensslError();
			throw new \RuntimeException('OpenSSL reported a problem');
		}

		if (openssl_pkey_export($res, $privateKey, null, $config) === false) {
			$this->logOpensslError();
			throw new \RuntimeException('OpenSSL reported a problem');
		}

		// Extract the public key from $res to $pubKey
		$publicKey = openssl_pkey_get_details($res);

		return ['privateKey' => $privateKey, 'publicKey' => $publicKey['key']];
	}

	#[\Override]
	public function markPasswordInvalid(OCPIToken $token, string $tokenId) {
		if (!($token instanceof PublicKeyToken)) {
			throw new InvalidTokenException('Invalid token type');
		}

		$token->setPasswordInvalid(true);
		$this->mapper->update($token);
		$this->cacheToken($token);
	}

	#[\Override]
	public function updatePasswords(string $uid, string $password) {
		// prevent setting an empty pw as result of pw-less-login
		if ($password === '' || !$this->config->getSystemValueBool('auth.storeCryptedPassword', true)) {
			return;
		}

		$invalidated = $this->atomicRetryOutermost(function () use ($password, $uid): array {
			// Update the password for all tokens
			$tokens = $this->mapper->getTokenByUser($uid);
			$newPasswordHash = null;
			$invalidated = [];

			/**
			 * - true: The password hash could not be verified anymore
			 *     and the token needs to be updated with the newly encrypted password
			 * - false: The hash could still be verified
			 * - missing: The hash needs to be verified
			 */
			$hashNeedsUpdate = [];

			foreach ($tokens as $t) {
				$passwordHash = $t->getPasswordHash();
				if ($passwordHash === null) {
					$hashNeedsUpdate[''] = true;
					$needsUpdating = true;
				} elseif (!isset($hashNeedsUpdate[$passwordHash])) {
					if (!$this->hasher->verify(sha1($password) . $password, $passwordHash)) {
						$hashNeedsUpdate[$passwordHash] = true;
					} else {
						$hashNeedsUpdate[$passwordHash] = false;
					}
					$needsUpdating = $hashNeedsUpdate[$passwordHash] ?? true;
				} else {
					$needsUpdating = $hashNeedsUpdate[$passwordHash];
				}

				if ($needsUpdating && $passwordHash !== null && $t->getType() === OCPIToken::TEMPORARY_TOKEN) {
					// Only app passwords follow a password change. A session that was
					// opened with another password is deleted (like in setPassword),
					// otherwise it would outlive the password change
					$this->mapper->invalidate($t->getToken());
					$invalidated[] = $t;
					continue;
				}

				if ($needsUpdating) {
					if ($newPasswordHash === null) {
						$newPasswordHash = $this->hashPassword($password);
					}

					$publicKey = $t->getPublicKey();
					$t->setPassword($this->encryptPassword($password, $publicKey));
					$t->setPasswordHash($newPasswordHash);
					$t->setPasswordInvalid(false);
					$this->updateToken($t);
				} elseif ($t->getPasswordInvalid()) {
					// Unchanged password, so the rejection was temporary (e.g. a locked account)
					$t->setPasswordInvalid(false);
					$this->updateToken($t);
				}
			}

			// If password hashes are different we update them all to be equal so
			// that the next execution only needs to verify once
			if (count($hashNeedsUpdate) > 1) {
				$newPasswordHash = $this->hashPassword($password);
				$this->mapper->updateHashesForUser($uid, $newPasswordHash);
			}

			return $invalidated;
		});
		foreach ($invalidated as $token) {
			$this->cacheInvalidHash($token->getToken());
			$this->eventDispatcher->dispatchTyped(new TokenInvalidatedEvent($token));
		}
	}

	private function logOpensslError() {
		$errors = [];
		while ($error = openssl_error_string()) {
			$errors[] = $error;
		}
		$this->logger->critical('Something is wrong with your openssl setup: ' . implode(', ', $errors));
	}
}
