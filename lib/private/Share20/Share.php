<?php

/**
 * SPDX-FileCopyrightText: 2016-2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Share20;

use OCP\Constants;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use OCP\OneTimePassword\IOneTimePassword;
use OCP\Security\IHasher;
use OCP\Server;
use OCP\Share\Exceptions\IllegalIDChangeException;
use OCP\Share\IAttributes;
use OCP\Share\IManager;
use OCP\Share\IShare;
use OCP\User\Exceptions\UserNotFoundException;
use Override;

class Share implements IShare {
	private ?string $id = null;
	private ?string $providerId = null;
	private ?Node $node = null;
	/** @var int */
	private $fileId;
	/** @var string */
	private $nodeType;
	/** @var IShare::TYPE_* */
	private $shareType;
	/** @var string */
	private $sharedWith;
	private ?string $sharedWithDisplayName = null;
	/** @var ?callable */
	private $sharedWithDisplayNameCallback = null;
	/** @var string */
	private $sharedWithAvatar;
	/** @var string */
	private $sharedBy;
	/** @var string */
	private $shareOwner;
	/** @var int-mask-of<Constants::PERMISSION_*> */
	private int $permissions = 0;
	/** @var IAttributes */
	private $attributes;
	/** @var self::STATUS_* */
	private $status;
	/** @var string */
	private $note = '';
	/** @var \DateTime */
	private $expireDate;
	/** @var ?string */
	private $password;
	/** @var ?IOneTimePassword */
	private $otp = null;
	private bool $isPasswordHashed = false;
	private ?\DateTimeInterface $passwordExpirationTime = null;
	/** @var bool */
	private $sendPasswordByTalk = false;
	/** @var string */
	private $token = '';
	private ?int $parent = null;
	/** @var string */
	private $target;
	/** @var string */
	private ?string $originalTarget = null;
	/** @var \DateTime */
	private $shareTime;
	/** @var bool */
	private $mailSend;
	/** @var ICacheEntry|null */
	private $nodeCacheEntry;
	/** @var bool */
	private $hideDownload = false;
	private bool $reminderSent = false;

	private string $label = '';
	private bool $noExpirationDate = false;

	public function __construct(
		private IRootFolder $rootFolder,
		private IUserManager $userManager,
	) {
	}

	#[Override]
	public function setId(string $id): self {
		if ($this->id !== null) {
			throw new IllegalIDChangeException('Not allowed to assign a new internal id to a share');
		}
		$this->id = $id;
		return $this;
	}

	#[Override]
	public function getId(): string {
		if ($this->id === null) {
			throw new \LogicException('Share id is null');
		}
		return $this->id;
	}

	#[Override]
	public function getFullId(): string {
		if ($this->providerId === null || $this->id === null) {
			throw new \UnexpectedValueException;
		}
		return $this->providerId . ':' . $this->id;
	}

	#[Override]
	public function setProviderId(string $id): self {
		if ($this->providerId !== null) {
			throw new IllegalIDChangeException('Not allowed to assign a new provider id to a share');
		}

		$this->providerId = $id;
		return $this;
	}

	#[Override]
	public function getProviderId(): string {
		if ($this->providerId === null) {
			throw new \UnexpectedValueException;
		}

		return $this->providerId;
	}

	#[Override]
	public function setNode(Node $node): self {
		$this->fileId = null;
		$this->nodeType = null;
		$this->node = $node;
		return $this;
	}

	#[Override]
	public function getNode(): Node {
		if ($this->node === null) {
			if ($this->shareOwner === null || $this->fileId === null) {
				throw new NotFoundException();
			}

			try {
				// for federated shares the owner can be a remote user, in this
				// case we use the initiator
				if ($this->userManager->userExists($this->shareOwner)) {
					$userFolder = $this->rootFolder->getUserFolder($this->shareOwner);
				} else {
					$userFolder = $this->rootFolder->getUserFolder($this->sharedBy);
				}

				$node = $userFolder->getFirstNodeById($this->fileId);
				if (!$node) {
					throw new NotFoundException('Node for share not found, fileid: ' . $this->fileId);
				}

				$this->node = $node;
			} catch (UserNotFoundException $e) {
				throw new NotFoundException('Owner for share not found, fileid: ' . $this->fileId, previous:$e);
			}
		}

		return $this->node;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setNodeId($fileId) {
		$this->node = null;
		$this->fileId = $fileId;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getNodeId(): int {
		if ($this->fileId === null) {
			$this->fileId = $this->getNode()->getId();
		}

		if ($this->fileId === null) {
			throw new NotFoundException('Share source not found');
		} else {
			return $this->fileId;
		}
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setNodeType($type) {
		if ($type !== 'file' && $type !== 'folder') {
			throw new \InvalidArgumentException();
		}

		$this->nodeType = $type;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getNodeType() {
		if ($this->nodeType === null) {
			if ($this->getNodeCacheEntry()) {
				$info = $this->getNodeCacheEntry();
				$this->nodeType = $info->getMimeType() === FileInfo::MIMETYPE_FOLDER ? 'folder' : 'file';
			} else {
				$node = $this->getNode();
				$this->nodeType = $node instanceof File ? 'file' : 'folder';
			}
		}

		return $this->nodeType;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setShareType($shareType) {
		$this->shareType = $shareType;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getShareType() {
		return $this->shareType;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setSharedWith($sharedWith) {
		if (!is_string($sharedWith)) {
			throw new \InvalidArgumentException();
		}
		$this->sharedWith = $sharedWith;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getSharedWith() {
		return $this->sharedWith;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setSharedWithDisplayName($displayName) {
		if (!is_string($displayName)) {
			throw new \InvalidArgumentException();
		}
		$this->sharedWithDisplayName = $displayName;
		return $this;
	}

	/**
	 * @param callable(IShare):?string $callback
	 * @return $this
	 */
	public function setSharedWithDisplayNameCallback(callable $callback) {
		$this->sharedWithDisplayNameCallback = $callback;
		return $this;
	}

	#[\Override]
	public function getSharedWithDisplayName() {
		if ($this->sharedWithDisplayNameCallback !== null) {
			$displayName = ($this->sharedWithDisplayNameCallback)($this);
			if ($displayName !== null) {
				$this->sharedWithDisplayName = $displayName;
			}
			$this->sharedWithDisplayNameCallback = null;
		}
		return $this->sharedWithDisplayName ?? '';
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setSharedWithAvatar($src) {
		if (!is_string($src)) {
			throw new \InvalidArgumentException();
		}
		$this->sharedWithAvatar = $src;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getSharedWithAvatar() {
		return $this->sharedWithAvatar;
	}

	#[\Override]
	public function setPermissions(int $permissions): self {
		//TODO checks

		$this->permissions = $permissions;
		return $this;
	}

	#[\Override]
	public function getPermissions(): int {
		return $this->permissions;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function newAttributes(): IAttributes {
		return new ShareAttributes();
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setAttributes(?IAttributes $attributes) {
		$this->attributes = $attributes;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getAttributes(): ?IAttributes {
		return $this->attributes;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setStatus(int $status): IShare {
		$this->status = $status;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getStatus(): ?int {
		return $this->status;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setNote($note) {
		$this->note = $note;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getNote() {
		if (is_string($this->note)) {
			return $this->note;
		}
		return '';
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setLabel($label) {
		$this->label = $label;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getLabel() {
		return $this->label;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setExpirationDate($expireDate) {
		//TODO checks

		$this->expireDate = $expireDate;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getExpirationDate() {
		return $this->expireDate;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setNoExpirationDate(bool $noExpirationDate) {
		$this->noExpirationDate = $noExpirationDate;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getNoExpirationDate(): bool {
		return $this->noExpirationDate;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function isExpired() {
		$data = $this->getExpirationDate();
		return $data !== null
			&& \DateTimeImmutable::createFromInterface($data)->setTime(23, 59, 59) <= new \DateTimeImmutable();
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setSharedBy($sharedBy) {
		if (!is_string($sharedBy)) {
			throw new \InvalidArgumentException();
		}
		//TODO checks
		$this->sharedBy = $sharedBy;

		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getSharedBy() {
		//TODO check if set
		return $this->sharedBy;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setShareOwner($shareOwner) {
		if (!is_string($shareOwner)) {
			throw new \InvalidArgumentException();
		}
		//TODO checks

		$this->shareOwner = $shareOwner;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getShareOwner() {
		//TODO check if set
		return $this->shareOwner;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setPassword($password) {
		$this->password = $password;
		$this->isPasswordHashed = false;
		return $this;
	}

	#[\Override]
	public function setPasswordHash(string $passwordHash): IShare {
		if (!Server::get(IHasher::class)->validate($passwordHash)) {
			throw new \InvalidArgumentException();
		}

		$this->password = $passwordHash;
		$this->isPasswordHashed = true;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getPassword(): ?string {
		return $this->password;
	}

	#[\Override]
	public function isPasswordHashed(): bool {
		return $this->isPasswordHashed;
	}

	/**
	 * @param IOneTimePassword|null $otp
	 * @inheritdoc
	 */
	#[\Override]
	public function setOneTimePassword(?IOneTimePassword $otp): IShare {
		$this->otp = $otp;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getOneTimePassword(): ?IOneTimePassword {
		return $this->otp;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function isPasswordProtected(): bool {
		return ($this->password !== '' && $this->password !== null) || $this->otp !== null;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setPasswordExpirationTime(?\DateTimeInterface $passwordExpirationTime = null): IShare {
		$this->passwordExpirationTime = $passwordExpirationTime;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getPasswordExpirationTime(): ?\DateTimeInterface {
		return $this->passwordExpirationTime;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setSendPasswordByTalk(bool $sendPasswordByTalk) {
		$this->sendPasswordByTalk = $sendPasswordByTalk;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getSendPasswordByTalk(): bool {
		return $this->sendPasswordByTalk;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setToken($token) {
		$this->token = $token;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getToken() {
		return $this->token;
	}

	#[\Override]
	public function setParent(int $parent): self {
		$this->parent = $parent;
		return $this;
	}

	#[\Override]
	public function getParent(): ?int {
		return $this->parent;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setTarget($target) {
		// if the target is changed, save the original target
		if ($this->target && !$this->originalTarget) {
			$this->originalTarget = $this->target;
		}
		$this->target = $target;
		return $this;
	}

	/**
	 * Return the original target, if this share was moved
	 */
	#[\Override]
	public function getOriginalTarget(): ?string {
		return $this->originalTarget;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getTarget() {
		return $this->target;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setShareTime(\DateTime $shareTime) {
		$this->shareTime = $shareTime;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getShareTime() {
		return $this->shareTime;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setMailSend($mailSend) {
		$this->mailSend = $mailSend;
		return $this;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getMailSend() {
		return $this->mailSend;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function setNodeCacheEntry(ICacheEntry $entry) {
		$this->nodeCacheEntry = $entry;
	}

	/**
	 * @inheritdoc
	 */
	#[\Override]
	public function getNodeCacheEntry() {
		return $this->nodeCacheEntry;
	}

	#[\Override]
	public function setHideDownload(bool $hide): IShare {
		$this->hideDownload = $hide;
		return $this;
	}

	#[\Override]
	public function getHideDownload(): bool {
		return $this->hideDownload;
	}

	#[\Override]
	public function setReminderSent(bool $reminderSent): IShare {
		$this->reminderSent = $reminderSent;
		return $this;
	}

	#[\Override]
	public function getReminderSent(): bool {
		return $this->reminderSent;
	}

	#[\Override]
	public function canDownload(): bool {
		if (($this->getPermissions() & Constants::PERMISSION_READ) === 0) {
			return false;
		}

		$attributes = $this->getAttributes();
		if ($attributes?->getAttribute('permissions', 'download') === false) {
			return false;
		}

		return true;
	}

	#[\Override]
	public function canSeeContent(): bool {
		$shareManager = Server::get(IManager::class);

		$allowViewWithoutDownload = $shareManager->allowViewWithoutDownload();
		// If the share manager allows viewing without download, we can always see the content.
		if ($allowViewWithoutDownload) {
			return true;
		}

		return $this->canDownload();
	}
}
