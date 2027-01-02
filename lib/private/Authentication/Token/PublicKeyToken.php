<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\Token;

use OCP\AppFramework\Db\Entity;
use OCP\Authentication\Token\IToken;
use OCP\DB\Types;

/**
 * @method void setId(int $id)
 * @method void setUid(string $uid);
 * @method void setLoginName(string $loginname)
 * @method string getToken()
 * @method void setType(int $type)
 * @method int getType()
 * @method void setRemember(int $remember)
 * @method void setLastActivity(int $lastactivity)
 * @method int getLastActivity()
 * @method string getPrivateKey()
 * @method void setPrivateKey(string $key)
 * @method string getPublicKey()
 * @method void setPublicKey(string $key)
 * @method void setVersion(int $version)
 * @method bool getPasswordInvalid()
 * @method string getPasswordHash()
 * @method setPasswordHash(string $hash)
 * @method int|null getMaxExpires()
 * @method void setMaxExpires(?int $maxExpires)
 * @method string|null getOrigin()
 * @method void setOrigin(?string $origin)
 * @method void setLoginId(?int $loginId)
 * @method ?int getSupersededAt()
 * @method void setSupersededAt(?int $supersededAt)
 */
class PublicKeyToken extends Entity implements INamedToken, IWipeableToken {
	public const VERSION = 2;

	/** @var string user UID */
	protected $uid;

	/** @var string login name used for generating the token */
	protected $loginName;

	/** @var string encrypted user password */
	protected $password;

	/** @var string hashed user password */
	protected $passwordHash;

	/** @var string token name (e.g. browser/OS) */
	protected $name;

	/** @var string */
	protected $token;

	/** @var int */
	protected $type;

	/** @var int */
	protected $remember;

	/** @var int */
	protected $lastActivity;

	/** @var int */
	protected $lastCheck;

	/** @var string */
	protected $scope;

	/** @var int */
	protected $expires;

	/** @var int|null hard expiration date, which unlike expires is never moved */
	protected $maxExpires;

	/** @var string|null a TokenOrigin value */
	protected $origin;

	/** @var string */
	protected $privateKey;

	/** @var string */
	protected $publicKey;

	/** @var int */
	protected $version;

	/** @var bool */
	protected $passwordInvalid;

	/** @var int|null id of the first token of the login, null for that token itself */
	protected $loginId;

	/** @var int|null when a renewal replaced this session token, which stays valid for a grace period */
	protected $supersededAt;

	public function __construct() {
		$this->addType('uid', 'string');
		$this->addType('loginName', 'string');
		$this->addType('password', 'string');
		$this->addType('passwordHash', 'string');
		$this->addType('name', 'string');
		$this->addType('token', 'string');
		$this->addType('type', Types::INTEGER);
		$this->addType('remember', Types::INTEGER);
		$this->addType('lastActivity', Types::INTEGER);
		$this->addType('lastCheck', Types::INTEGER);
		$this->addType('scope', 'string');
		$this->addType('expires', Types::INTEGER);
		$this->addType('maxExpires', Types::INTEGER);
		$this->addType('origin', Types::STRING);
		$this->addType('publicKey', 'string');
		$this->addType('privateKey', 'string');
		$this->addType('version', Types::INTEGER);
		$this->addType('passwordInvalid', Types::BOOLEAN);
		$this->addType('loginId', Types::BIGINT);
		$this->addType('supersededAt', Types::INTEGER);
	}

	#[\Override]
	public function getId(): int {
		assert(!is_string($this->id) && $this->id !== null);
		return $this->id;
	}

	/**
	 * The login this token belongs to, identified by the id of the login's first token
	 */
	public function getLoginId(): int {
		return $this->getter('loginId') ?? $this->getId();
	}

	#[\Override]
	public function getUID(): string {
		return $this->uid;
	}

	/**
	 * Get the login name used when generating the token
	 *
	 * @return string
	 */
	#[\Override]
	public function getLoginName(): string {
		return parent::getLoginName();
	}

	/**
	 * Get the (encrypted) login password
	 */
	#[\Override]
	public function getPassword(): ?string {
		$password = parent::getPassword();
		if ($password === '') {
			return null;
		}
		return $password;
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'name' => $this->getName(),
			'lastActivity' => $this->lastActivity,
			'maxExpires' => $this->maxExpires,
			'origin' => $this->origin,
			'type' => $this->type,
			'scope' => $this->getScopeAsArray()
		];
	}

	/**
	 * Get the timestamp of the last password check
	 *
	 * @return int
	 */
	#[\Override]
	public function getLastCheck(): int {
		return parent::getLastCheck();
	}

	/**
	 * Get the timestamp of the last password check
	 */
	#[\Override]
	public function setLastCheck(int $time): void {
		parent::setLastCheck($time);
	}

	#[\Override]
	public function getScope(): string {
		$scope = parent::getScope();
		if ($scope === null) {
			return '';
		}

		return $scope;
	}

	#[\Override]
	public function getScopeAsArray(): array {
		$scope = json_decode($this->getScope(), true);
		if (!is_array($scope) && $this->getScope() !== '') {
			return [
				IToken::SCOPE_FILESYSTEM => false,
				TokenScopes::KEY => [],
			];
		}
		if (!$scope) {
			return [
				IToken::SCOPE_FILESYSTEM => true
			];
		}
		return $scope;
	}

	#[\Override]
	public function setScope(array|string|null $scope): void {
		if (is_array($scope)) {
			parent::setScope(json_encode($scope, JSON_THROW_ON_ERROR));
		} else {
			parent::setScope((string)$scope);
		}
	}

	#[\Override]
	public function getName(): string {
		// Rows stored before names were scrubbed may hold invalid UTF-8
		return mb_scrub(parent::getName() ?? '', 'UTF-8');
	}

	#[\Override]
	public function setName(string $name): void {
		// Names often come from the User-Agent header, which isn't guaranteed to be UTF-8
		parent::setName(mb_scrub($name, 'UTF-8'));
	}

	#[\Override]
	public function getRemember(): int {
		return parent::getRemember();
	}

	public function getToken(): string {
		return parent::getToken();
	}

	#[\Override]
	public function getType(): int {
		return $this->getter('type');
	}

	#[\Override]
	public function setToken(string $token): void {
		parent::setToken($token);
	}

	#[\Override]
	public function setPassword(?string $password = null): void {
		parent::setPassword($password);
	}

	#[\Override]
	public function setExpires($expires): void {
		parent::setExpires($expires);
	}

	/**
	 * @return int|null
	 */
	public function getExpires() {
		return parent::getExpires();
	}

	public function setPasswordInvalid(bool $invalid) {
		parent::setPasswordInvalid($invalid);
	}

	#[\Override]
	public function wipe(): void {
		parent::setType(IToken::WIPE_TOKEN);
	}
}
