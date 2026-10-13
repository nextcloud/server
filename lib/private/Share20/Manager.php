<?php

/**
 * SPDX-FileCopyrightText: 2016-2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Share20;

use ArrayIterator;
use OC\Authentication\Exceptions\InvalidTokenException;
use OC\Authentication\Token\PublicKeyTokenProvider;
use OC\Core\AppInfo\ConfigLexicon;
use OC\Files\Filesystem;
use OC\KnownUser\KnownUserService;
use OC\Share\Constants as ShareConstants;
use OC\Share20\Exception\ProviderException;
use OCA\Circles\Api\v1\Circles;
use OCA\Files_Sharing\AppInfo\Application;
use OCA\Files_Sharing\SharedStorage;
use OCA\Files_Sharing\ViewOnly;
use OCA\ShareByMail\ShareByMailProvider;
use OCP\Constants;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IShareOwnerlessMount;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\HintException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\Interaction\Actions\ShareAction;
use OCP\Interaction\Receivers\CircleReceiver;
use OCP\Interaction\Receivers\DeckReceiver;
use OCP\Interaction\Receivers\EmailReceiver;
use OCP\Interaction\Receivers\GroupReceiver;
use OCP\Interaction\Receivers\LinkReceiver;
use OCP\Interaction\Receivers\RemoteGroupReceiver;
use OCP\Interaction\Receivers\RemoteUserReceiver;
use OCP\Interaction\Receivers\RoomReceiver;
use OCP\Interaction\Receivers\UserReceiver;
use OCP\Interaction\Resources\NodeResource;
use OCP\Interaction\RestrictInteractionEvent;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\Events\ValidatePasswordPolicyEvent;
use OCP\Security\IHasher;
use OCP\Security\ISecureRandom;
use OCP\Security\PasswordContext;
use OCP\Server;
use OCP\Share;
use OCP\Share\Events\BeforeShareCreatedEvent;
use OCP\Share\Events\BeforeShareDeletedEvent;
use OCP\Share\Events\ShareAcceptedEvent;
use OCP\Share\Events\ShareCreatedEvent;
use OCP\Share\Events\ShareDeletedEvent;
use OCP\Share\Events\ShareDeletedFromSelfEvent;
use OCP\Share\Events\ShareMovedEvent;
use OCP\Share\Exceptions\AlreadySharedException;
use OCP\Share\Exceptions\GenericShareException;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\Exceptions\ShareTokenException;
use OCP\Share\IManager;
use OCP\Share\IPartialShareProvider;
use OCP\Share\IProviderFactory;
use OCP\Share\IShare;
use OCP\Share\IShareProvider;
use OCP\Share\IShareProviderGetUsers;
use OCP\Share\IShareProviderSupportsAccept;
use OCP\Share\IShareProviderSupportsAllSharesInFolder;
use OCP\Share\IShareProviderSupportsFileIds;
use OCP\Share\IShareProviderWithNotification;
use Override;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * This class is the communication hub for all sharing related operations.
 */
class Manager implements IManager {

	private ?IL10N $l;

	public function __construct(
		private LoggerInterface $logger,
		private IConfig $config,
		private ISecureRandom $secureRandom,
		private IHasher $hasher,
		private IMountManager $mountManager,
		private IGroupManager $groupManager,
		private IFactory $l10nFactory,
		private IProviderFactory $factory,
		private IUserManager $userManager,
		private IRootFolder $rootFolder,
		private IEventDispatcher $dispatcher,
		private IUserSession $userSession,
		private KnownUserService $knownUserService,
		private ShareDisableChecker $shareDisableChecker,
		private IDateTimeZone $dateTimeZone,
		private IAppConfig $appConfig,
		private IDBConnection $connection,
	) {
		$this->l = $this->l10nFactory->get('lib');
	}

	/**
	 * Convert from a full share id to a tuple (providerId, shareId)
	 *
	 * @return string[]
	 */
	private function splitFullId(string $id): array {
		return explode(':', $id, 2);
	}

	/**
	 * Verify if a password meets all requirements
	 *
	 * @throws HintException
	 */
	protected function verifyPassword(?string $password): void {
		if ($password === null) {
			// No password is set, check if this is allowed.
			if ($this->shareApiLinkEnforcePassword()) {
				throw new \InvalidArgumentException($this->l->t('Passwords are enforced for link and mail shares'));
			}

			return;
		}

		// Let others verify the password
		try {
			$event = new ValidatePasswordPolicyEvent($password, PasswordContext::SHARING);
			$this->dispatcher->dispatchTyped($event);
		} catch (HintException $e) {
			/* Wrap in a 400 bad request error */
			throw new HintException($e->getMessage(), $e->getHint(), 400, $e);
		}
	}

	/**
	 * Check for generic requirements before creating a share
	 *
	 * @param IShare $share
	 * @throws \InvalidArgumentException
	 * @throws GenericShareException
	 *
	 * @suppress PhanUndeclaredClassMethod
	 */
	protected function generalChecks(IShare $share): void {
		$shareWith = $share->getSharedWith();
		if ($share->getShareType() === IShare::TYPE_USER) {
			// We expect a valid user as sharedWith for user shares
			if ($shareWith === null || !$this->userManager->userExists($shareWith)) {
				throw new \InvalidArgumentException($this->l->t('Share recipient is not a valid user'));
			}
		} elseif ($share->getShareType() === IShare::TYPE_GROUP) {
			// We expect a valid group as sharedWith for group shares
			if ($shareWith === null || !$this->groupManager->groupExists($shareWith)) {
				throw new \InvalidArgumentException($this->l->t('Share recipient is not a valid group'));
			}
		} elseif ($share->getShareType() === IShare::TYPE_LINK) {
			// No check for TYPE_EMAIL here as we have a recipient for them
			if ($share->getSharedWith() !== null) {
				throw new \InvalidArgumentException($this->l->t('Share recipient should be empty'));
			}
		} elseif ($share->getShareType() === IShare::TYPE_EMAIL) {
			if ($share->getSharedWith() === null) {
				throw new \InvalidArgumentException($this->l->t('Share recipient should not be empty'));
			}
		} elseif ($share->getShareType() === IShare::TYPE_REMOTE) {
			if ($share->getSharedWith() === null) {
				throw new \InvalidArgumentException($this->l->t('Share recipient should not be empty'));
			}
		} elseif ($share->getShareType() === IShare::TYPE_REMOTE_GROUP) {
			if ($share->getSharedWith() === null) {
				throw new \InvalidArgumentException($this->l->t('Share recipient should not be empty'));
			}
		} elseif ($share->getShareType() === IShare::TYPE_CIRCLE) {
			/** @psalm-suppress UndefinedClass */
			$circle = Circles::detailsCircle($share->getSharedWith());
			if ($circle === null) {
				throw new \InvalidArgumentException($this->l->t('Share recipient is not a valid team'));
			}
		} elseif ($share->getShareType() !== IShare::TYPE_ROOM && $share->getShareType() !== IShare::TYPE_DECK) {
			// We cannot handle other types yet
			throw new \InvalidArgumentException($this->l->t('Unknown share type'));
		}

		// Verify the initiator of the share is set
		if ($share->getSharedBy() === null) {
			throw new \InvalidArgumentException($this->l->t('Share initiator must be set'));
		}

		// Cannot share with yourself
		if ($share->getShareType() === IShare::TYPE_USER
			&& $share->getSharedWith() === $share->getSharedBy()) {
			throw new \InvalidArgumentException($this->l->t('Cannot share with yourself'));
		}

		// The path should be set
		try {
			$share->getNode();
		} catch (NotFoundException $e) {
			throw new \InvalidArgumentException($this->l->t('Shared path must be set'));
		}

		// And it should be a file or a folder
		if (!($share->getNode() instanceof File)
			&& !($share->getNode() instanceof Folder)) {
			throw new \InvalidArgumentException($this->l->t('Shared path must be either a file or a folder'));
		}

		// Permissions must be valid
		if ($share->getPermissions() < 0 || $share->getPermissions() > Constants::PERMISSION_ALL) {
			throw new \InvalidArgumentException($this->l->t('Valid permissions are required for sharing'));
		}

		$action = new ShareAction($share->getPermissions());
		$receiver = match ($share->getShareType()) {
			IShare::TYPE_USER => new UserReceiver($share->getSharedWith()),
			IShare::TYPE_GROUP => new GroupReceiver($share->getSharedWith()),
			IShare::TYPE_LINK => new LinkReceiver(),
			IShare::TYPE_EMAIL => new EmailReceiver($share->getSharedWith()),
			IShare::TYPE_REMOTE => new RemoteUserReceiver($share->getSharedWith()),
			IShare::TYPE_CIRCLE => new CircleReceiver($share->getSharedWith()),
			IShare::TYPE_REMOTE_GROUP => new RemoteGroupReceiver($share->getSharedWith()),
			IShare::TYPE_ROOM => new RoomReceiver($share->getSharedWith()),
			IShare::TYPE_DECK => new DeckReceiver((int)$share->getSharedWith()),
			default => throw new \InvalidArgumentException('Unknown share type.'),
		};

		$users = [];
		if ($share->getShareOwner() !== null && ($user = $this->userManager->get($share->getShareOwner())) !== null) {
			$users[] = $user;
		}
		if ($share->getSharedBy() !== $share->getShareOwner() && ($user = $this->userManager->get($share->getSharedBy())) !== null) {
			$users[] = $user;
		}

		if ($users === []) {
			throw new \RuntimeException('Cannot check sharing restrictions.');
		}

		foreach ($users as $user) {
			$resource = new NodeResource($share->getNodeId(), $user->getUID());
			$event = new RestrictInteractionEvent($user->getUID(), $user, [$resource], $action, [$receiver]);
			try {
				$isRestricted = $event->isInteractionRestricted();
				if ($isRestricted !== false) {
					throw new GenericShareException($isRestricted, code: 403);
				}
			} catch (\Exception $exception) {
				throw new GenericShareException($exception->getMessage(), $exception instanceof HintException ? $exception->getHint() : '', code: 403, previous: $exception);
			}
		}
	}

	/**
	 * Validate if the expiration date fits the provided share policy settings.
	 *
	 * @param IShare $share The share to validate the expiration date of
	 * @param bool $isEnforced Whether an expiration date is mandatory and capped
	 * @param bool $defaultExpireDate Whether a default expiration date should be applied
	 * @param int $defaultExpireDays Maximum/default number of expiration days
	 * @param string $configProp Config key used to retrieve the admin-configured default days
	 * @return IShare The modified share object
	 * @throws GenericShareException
	 * @throws \InvalidArgumentException
	 * @throws \Exception
	 */
	protected function validateExpirationDate(
		IShare $share,
		bool $isEnforced,
		bool $defaultExpireDate,
		int $defaultExpireDays,
		string $configProp,
	): IShare {
		$expirationDate = $share->getExpirationDate();

		// If no-expiration is allowed and expiration is not enforced, null is accepted.
		if (!$share->getNoExpirationDate() || $isEnforced) {
			if ($expirationDate !== null) {
				$expirationDate->setTimezone($this->dateTimeZone->getTimeZone());
				$expirationDate->setTime(23, 59, 59);

				$date = new \DateTime('now', $this->dateTimeZone->getTimeZone());
				$date->setTime(0, 0, 0);
				if ($date >= $expirationDate) {
					throw new GenericShareException($this->l->t('Expiration date is in the past'), code: 404);
				}
			}

			// If expire date is empty, set a default one for new shares if configured.
			$fullId = null;
			try {
				$fullId = $share->getFullId();
			} catch (\UnexpectedValueException $e) {
				// This is a new share
			}

			if ($fullId === null && $expirationDate === null && $defaultExpireDate) {
				$expirationDate = new \DateTime('now', $this->dateTimeZone->getTimeZone());
				$expirationDate->setTime(23, 59, 59);

				$days = (int)$this->config->getAppValue('core', $configProp, (string)$defaultExpireDays);
				if ($days > $defaultExpireDays) {
					$days = $defaultExpireDays;
				}
				$expirationDate->add(new \DateInterval('P' . $days . 'D'));
			}

			// If expiration is enforced, it must be present and must not exceed the maximum.
			if ($isEnforced) {
				if (empty($expirationDate)) {
					throw new \InvalidArgumentException($this->l->t('Expiration date is enforced'));
				}

				$date = new \DateTime('now', $this->dateTimeZone->getTimeZone());
				$date->setTime(23, 59, 59);
				$date->add(new \DateInterval('P' . $defaultExpireDays . 'D'));
				if ($date < $expirationDate) {
					throw new GenericShareException(
						$this->l->n(
							'Cannot set expiration date more than %n day in the future',
							'Cannot set expiration date more than %n days in the future',
							$defaultExpireDays
						),
						code: 404,
					);
				}
			}
		}

		$share->setExpirationDate($expirationDate);

		return $share;
	}

	/**
	 * Validate if the expiration date fits the system settings
	 *
	 * @param IShare $share The share to validate the expiration date of
	 * @return IShare The modified share object
	 * @throws GenericShareException
	 * @throws \InvalidArgumentException
	 * @throws \Exception
	 */
	protected function validateExpirationDateInternal(IShare $share): IShare {
		$isRemote = $share->getShareType() === IShare::TYPE_REMOTE || $share->getShareType() === IShare::TYPE_REMOTE_GROUP;

		if ($isRemote) {
			$defaultExpireDate = $this->shareApiRemoteDefaultExpireDate();
			$defaultExpireDays = $this->shareApiRemoteDefaultExpireDays();
			$configProp = 'remote_defaultExpDays';
			$isEnforced = $this->shareApiRemoteDefaultExpireDateEnforced();
		} else {
			$defaultExpireDate = $this->shareApiInternalDefaultExpireDate();
			$defaultExpireDays = $this->shareApiInternalDefaultExpireDays();
			$configProp = 'internal_defaultExpDays';
			$isEnforced = $this->shareApiInternalDefaultExpireDateEnforced();
		}

		return $this->validateExpirationDate(
			$share,
			$isEnforced,
			$defaultExpireDate,
			$defaultExpireDays,
			$configProp,
		);
	}

	/**
	 * Validate if the expiration date fits the system settings
	 *
	 * @param IShare $share The share to validate the expiration date of
	 * @return IShare The modified share object
	 * @throws GenericShareException
	 * @throws \InvalidArgumentException
	 * @throws \Exception
	 */
	protected function validateExpirationDateLink(IShare $share): IShare {
		return $this->validateExpirationDate(
			$share,
			$this->shareApiLinkDefaultExpireDateEnforced(),
			$this->shareApiLinkDefaultExpireDate(),
			$this->shareApiLinkDefaultExpireDays(),
			'link_defaultExpDays',
		);
	}

	/**
	 * Check for pre share requirements for user shares
	 *
	 * @throws \Exception
	 */
	protected function userCreateChecks(IShare $share): void {
		/*
		 * TODO: Could be costly, fix
		 *
		 * Also this is not what we want in the future.. then we want to squash identical shares.
		 */
		$provider = $this->factory->getProviderForType(IShare::TYPE_USER);
		$existingShares = $provider->getSharesByPath($share->getNode());
		foreach ($existingShares as $existingShare) {
			// Ignore if it is the same share
			try {
				if ($existingShare->getFullId() === $share->getFullId()) {
					continue;
				}
			} catch (\UnexpectedValueException $e) {
				//Shares are not identical
			}

			// Identical share already exists
			if ($existingShare->getSharedWith() === $share->getSharedWith() && $existingShare->getShareType() === $share->getShareType()) {
				throw new AlreadySharedException($this->l->t('Sharing %1$s failed, because this item is already shared with the account %2$s', [$share->getNode()->getName(), $share->getSharedWithDisplayName()]), $existingShare);
			}

			// The share is already shared with this user via a group share
			if ($existingShare->getShareType() === IShare::TYPE_GROUP) {
				$group = $this->groupManager->get($existingShare->getSharedWith());
				if (!is_null($group)) {
					$user = $this->userManager->get($share->getSharedWith());

					if ($group->inGroup($user) && $existingShare->getShareOwner() !== $share->getShareOwner()) {
						throw new AlreadySharedException($this->l->t('Sharing %1$s failed, because this item is already shared with the account %2$s', [$share->getNode()->getName(), $share->getSharedWithDisplayName()]), $existingShare);
					}
				}
			}
		}
	}

	/**
	 * Check for pre share requirements for group shares
	 *
	 * @throws \Exception
	 */
	protected function groupCreateChecks(IShare $share): void {
		/*
		 * TODO: Could be costly, fix
		 *
		 * Also this is not what we want in the future.. then we want to squash identical shares.
		 */
		$provider = $this->factory->getProviderForType(IShare::TYPE_GROUP);
		$existingShares = $provider->getSharesByPath($share->getNode());
		foreach ($existingShares as $existingShare) {
			try {
				if ($existingShare->getFullId() === $share->getFullId()) {
					continue;
				}
			} catch (\UnexpectedValueException $e) {
				//It is a new share so just continue
			}

			if ($existingShare->getSharedWith() === $share->getSharedWith() && $existingShare->getShareType() === $share->getShareType()) {
				throw new AlreadySharedException($this->l->t('Path is already shared with this group'), $existingShare);
			}
		}
	}

	/**
	 * To make sure we don't get invisible link shares we set the parent
	 * of a link if it is a reshare. This is a quick word around
	 * until we can properly display multiple link shares in the UI
	 *
	 * See: https://github.com/owncloud/core/issues/22295
	 *
	 * FIXME: Remove once multiple link shares can be properly displayed
	 */
	protected function setLinkParent(IShare $share): void {
		$storage = $share->getNode()->getStorage();
		if ($storage->instanceOfStorage(SharedStorage::class)) {
			/** @var SharedStorage $storage */
			$share->setParent((int)$storage->getShareId());
		}
	}

	protected function pathCreateChecks(Node $path): void {
		// Make sure that we do not share a path that contains a shared mountpoint
		if ($path instanceof Folder) {
			$mounts = $this->mountManager->findIn($path->getPath());
			foreach ($mounts as $mount) {
				if ($mount->getStorage()->instanceOfStorage('\OCA\Files_Sharing\ISharedStorage')) {
					// Using a flat sharing model ensures the file owner can always see who has access.
					// Allowing parent folder sharing would require tracking inherited access, which adds complexity
					// and hurts performance/scalability.
					// So we forbid sharing a parent folder of a share you received.
					throw new \InvalidArgumentException($this->l->t('You cannot share a folder that contains other shares'));
				}
			}
		}
	}

	#[Override]
	public function createShare(IShare $share): IShare {
		$this->generalChecks($share);

		// Verify if there are any issues with the path
		$this->pathCreateChecks($share->getNode());

		/*
		 * On creation of a share the owner is always the owner of the path
		 * Except for mounted federated shares.
		 */
		$storage = $share->getNode()->getStorage();
		if ($storage->instanceOfStorage('OCA\Files_Sharing\External\Storage')) {
			$parent = $share->getNode()->getParent();
			while ($parent->getStorage()->instanceOfStorage('OCA\Files_Sharing\External\Storage')) {
				$parent = $parent->getParent();
			}
			$share->setShareOwner($parent->getOwner()->getUID());
		} else {
			if ($share->getNode()->getOwner()) {
				$share->setShareOwner($share->getNode()->getOwner()->getUID());
			} else {
				$share->setShareOwner($share->getSharedBy());
			}
		}

		$plainTextPassword = null;
		try {
			// Verify share type
			if ($share->getShareType() === IShare::TYPE_USER) {
				$this->userCreateChecks($share);

				// Verify the expiration date
				$share = $this->validateExpirationDateInternal($share);
			} elseif ($share->getShareType() === IShare::TYPE_GROUP) {
				$this->groupCreateChecks($share);

				// Verify the expiration date
				$share = $this->validateExpirationDateInternal($share);
			} elseif ($share->getShareType() === IShare::TYPE_REMOTE || $share->getShareType() === IShare::TYPE_REMOTE_GROUP) {
				// Verify the expiration date
				$share = $this->validateExpirationDateInternal($share);
			} elseif ($share->getShareType() === IShare::TYPE_LINK
				|| $share->getShareType() === IShare::TYPE_EMAIL) {
				$this->setLinkParent($share);

				if ($share->getToken() === '') {
					$token = $this->generateToken();
					// Set the unique token
					$share->setToken($token);
				}

				// Verify the expiration date
				$share = $this->validateExpirationDateLink($share);

				// Verify the password
				$this->verifyPassword($share->getPassword());

				// If a password is set. Hash it!
				if (($share->getShareType() === IShare::TYPE_LINK || $share->getShareType() === IShare::TYPE_EMAIL) && $share->getPassword() !== null && !$share->isPasswordHashed()) {
					$plainTextPassword = $share->getPassword();
					$share->setPasswordHash($this->hasher->hash($plainTextPassword));
				}
			}

			// Cannot share with the owner
			if ($share->getShareType() === IShare::TYPE_USER
				&& $share->getSharedWith() === $share->getShareOwner()) {
				throw new \InvalidArgumentException($this->l->t('Cannot share with the share owner'));
			}

			// Generate the target
			$shareFolder = $this->config->getSystemValue('share_folder', '/');
			if ($share->getShareType() === IShare::TYPE_USER) {
				$allowCustomShareFolder = $this->config->getSystemValueBool('sharing.allow_custom_share_folder', true);
				if ($allowCustomShareFolder) {
					$shareFolder = $this->config->getUserValue($share->getSharedWith(), Application::APP_ID, 'share_folder', $shareFolder);
				}
			}

			if ($share->getTarget() === null) {
				$target = $shareFolder . '/' . $share->getNode()->getName();
				$target = Filesystem::normalizePath($target);
				$share->setTarget($target);
			}

			// Pre share event
			$event = new BeforeShareCreatedEvent($share);
			$this->dispatchEvent($event, 'before share created');
			if ($event->isPropagationStopped() && $event->getError()) {
				throw new \Exception($event->getError());
			}

			$oldShare = $share;
			$provider = $this->factory->getProviderForType($share->getShareType());
			$share = $provider->create($share);

			// Reuse the node we already have
			$share->setNode($oldShare->getNode());

			// Reset the target if it is null for the new share
			if ($share->getTarget() === '') {
				$share->setTarget($target);
			}
		} catch (AlreadySharedException $e) {
			$existingShare = $e->getExistingShare();

			/*
			 * Reusing a share which is hidden because one of the accounts involved
			 * in it is disabled would leave the recipient without access, so report
			 * it to the sharer instead. Such a share has to be deleted first.
			 */
			if ($this->isHiddenDisabledUserShare($existingShare)) {
				throw $e;
			}

			// If a share for the same target already exists, dont create a new one,
			// but do trigger the hooks and notifications again
			$oldShare = $share;

			// Reuse the node we already have
			$share = $existingShare;
			$share->setNode($oldShare->getNode());
		}

		// Post share event
		$this->dispatchEvent(new ShareCreatedEvent($share), 'share created');

		// Send email if needed
		if ($this->config->getSystemValueBool('sharing.enable_share_mail', true)) {
			if ($share->getMailSend()) {
				$provider = $this->factory->getProviderForType($share->getShareType());
				if ($provider instanceof IShareProviderWithNotification) {
					$notifiedShare = $share;
					if ($plainTextPassword !== null) {
						// The share only holds the hash, the mail needs the clear password given by the caller
						$notifiedShare = clone $share;
						$notifiedShare->setPassword($plainTextPassword);
					}
					$provider->sendMailNotification($notifiedShare);
				} else {
					$this->logger->debug('Share notification not sent because the provider does not support it.', ['app' => 'share']);
				}
			} else {
				$this->logger->debug('Share notification not sent because mailsend is false.', ['app' => 'share']);
			}
		} else {
			$this->logger->debug('Share notification not sent because sharing notification emails is disabled.', ['app' => 'share']);
		}

		return $share;
	}

	#[Override]
	public function updateShare(IShare $share, bool $onlyValid = true): IShare {
		$expirationDateUpdated = false;

		try {
			$originalShare = $this->getShareById($share->getFullId(), onlyValid: $onlyValid);
		} catch (\UnexpectedValueException $e) {
			throw new \InvalidArgumentException($this->l->t('Share does not have a full ID'));
		}

		// We cannot change the share type!
		if ($share->getShareType() !== $originalShare->getShareType()) {
			throw new \InvalidArgumentException($this->l->t('Cannot change share type'));
		}

		// We can only change the recipient on user shares
		if ($share->getSharedWith() !== $originalShare->getSharedWith()
			&& $share->getShareType() !== IShare::TYPE_USER) {
			throw new \InvalidArgumentException($this->l->t('Can only update recipient on user shares'));
		}

		// Cannot share with the owner
		if ($share->getShareType() === IShare::TYPE_USER
			&& $share->getSharedWith() === $share->getShareOwner()) {
			throw new \InvalidArgumentException($this->l->t('Cannot share with the share owner'));
		}

		$this->generalChecks($share);

		if ($share->getShareType() === IShare::TYPE_USER) {
			$this->userCreateChecks($share);

			if ($share->getExpirationDate() !== $originalShare->getExpirationDate()) {
				// Verify the expiration date
				$this->validateExpirationDateInternal($share);
				$expirationDateUpdated = true;
			}
		} elseif ($share->getShareType() === IShare::TYPE_GROUP) {
			$this->groupCreateChecks($share);

			if ($share->getExpirationDate() !== $originalShare->getExpirationDate()) {
				// Verify the expiration date
				$this->validateExpirationDateInternal($share);
				$expirationDateUpdated = true;
			}
		} elseif ($share->getShareType() === IShare::TYPE_LINK
			|| $share->getShareType() === IShare::TYPE_EMAIL) {

			// The new password is not set again if it is the same as the old
			// one, unless when switching from sending by Talk to sending by
			// mail.
			$plainTextPassword = $share->getPassword();
			$updatedPassword = $this->updateSharePasswordIfNeeded($share, $originalShare);

			if ($share->getToken() !== '') {
				try {
					$shareFound = $this->getShareByToken($share->getToken());
					if ($share->getId() !== $shareFound->getId()) {
						throw new ShareTokenException('Unable to update share. Share token already exists');
					}
				} catch (ShareNotFound $e) {
				}
			}

			/**
			 * Cannot enable the getSendPasswordByTalk if there is no password set
			 */
			if (empty($plainTextPassword) && $share->getSendPasswordByTalk()) {
				throw new \InvalidArgumentException($this->l->t('Cannot enable sending the password by Talk with an empty password'));
			}

			/**
			 * If we're in a mail share, we need to force a password change
			 * as either the user is not aware of the password or is already (received by mail)
			 * Thus the SendPasswordByTalk feature would not make sense
			 */
			if (!$updatedPassword && $share->getShareType() === IShare::TYPE_EMAIL) {
				if (!$originalShare->getSendPasswordByTalk() && $share->getSendPasswordByTalk()) {
					throw new \InvalidArgumentException($this->l->t('Cannot enable sending the password by Talk without setting a new password'));
				}
				if ($originalShare->getSendPasswordByTalk() && !$share->getSendPasswordByTalk()) {
					throw new \InvalidArgumentException($this->l->t('Cannot disable sending the password by Talk without setting a new password'));
				}
			}

			if ($share->getExpirationDate() !== $originalShare->getExpirationDate()) {
				// Verify the expiration date
				$this->validateExpirationDateLink($share);
				$expirationDateUpdated = true;
			}
		} elseif ($share->getShareType() === IShare::TYPE_REMOTE || $share->getShareType() === IShare::TYPE_REMOTE_GROUP) {
			if ($share->getExpirationDate() !== $originalShare->getExpirationDate()) {
				// Verify the expiration date
				$this->validateExpirationDateInternal($share);
				$expirationDateUpdated = true;
			}
		}

		$this->pathCreateChecks($share->getNode());

		// Now update the share!
		$provider = $this->factory->getProviderForType($share->getShareType());
		if ($share->getShareType() === IShare::TYPE_EMAIL) {
			/** @var ShareByMailProvider $provider */
			$share = $provider->update($share, $plainTextPassword);
		} else {
			$share = $provider->update($share);
		}

		if (in_array($share->getShareType(), [IShare::TYPE_USER, IShare::TYPE_GROUP, IShare::TYPE_CIRCLE, IShare::TYPE_ROOM, IShare::TYPE_DECK], true)
			&& $originalShare->getAttributes()?->getAttribute('permissions', 'download') !== false
			&& $share->getAttributes()?->getAttribute('permissions', 'download') === false) {
			$this->restrictDownloadOfReshares($share->getNode(), [$share->getFullId() => true]);
		}

		if ($expirationDateUpdated === true) {
			\OC_Hook::emit(Share::class, 'post_set_expiration_date', [
				'itemType' => $share->getNode() instanceof File ? 'file' : 'folder',
				'itemSource' => $share->getNode()->getId(),
				'date' => $share->getExpirationDate(),
				'uidOwner' => $share->getSharedBy(),
			]);
		}

		if ($share->getPassword() !== $originalShare->getPassword()) {
			\OC_Hook::emit(Share::class, 'post_update_password', [
				'itemType' => $share->getNode() instanceof File ? 'file' : 'folder',
				'itemSource' => $share->getNode()->getId(),
				'uidOwner' => $share->getSharedBy(),
				'token' => $share->getToken(),
				'disabled' => is_null($share->getPassword()),
			]);
		}

		if ($share->getPermissions() !== $originalShare->getPermissions()) {
			if ($this->userManager->userExists($share->getShareOwner())) {
				$userFolder = $this->rootFolder->getUserFolder($share->getShareOwner());
			} else {
				$userFolder = $this->rootFolder->getUserFolder($share->getSharedBy());
			}
			\OC_Hook::emit(Share::class, 'post_update_permissions', [
				'itemType' => $share->getNode() instanceof File ? 'file' : 'folder',
				'itemSource' => $share->getNode()->getId(),
				'shareType' => $share->getShareType(),
				'shareWith' => $share->getSharedWith(),
				'uidOwner' => $share->getSharedBy(),
				'permissions' => $share->getPermissions(),
				'attributes' => $share->getAttributes() !== null ? $share->getAttributes()->toArray() : null,
				'path' => $userFolder->getRelativePath($share->getNode()->getPath()),
			]);
		}

		$attributes = $this->formatShareAttributes($share);
		if ($share->getHideDownload() !== $originalShare->getHideDownload()
			|| $attributes !== $this->formatShareAttributes($originalShare)) {
			$this->dispatcher->dispatchTyped(new CriticalActionPerformedEvent(
				'The attributes of the share of the %s with ID "%s" were updated: hide download "%s", attributes "%s" (Share ID: %s)',
				[
					'itemType' => $share->getNodeType(),
					'itemSource' => $share->getNodeId(),
					'hideDownload' => $share->getHideDownload() ? 'enabled' : 'disabled',
					'attributes' => $attributes,
					'id' => $share->getId(),
					'shareType' => $share->getShareType(),
				],
				false,
				'sharing.share.attributes_updated',
			));
		}

		if ($share->getToken() !== $originalShare->getToken()) {
			$this->dispatcher->dispatchTyped(new CriticalActionPerformedEvent(
				'The link token of the share of the %s with ID "%s" was changed (Share ID: %s)',
				[
					'itemType' => $share->getNodeType(),
					'itemSource' => $share->getNodeId(),
					'id' => $share->getId(),
					'shareType' => $share->getShareType(),
				],
				false,
				'sharing.share.token_updated',
			));
		}

		return $share;
	}

	/**
	 * Format the share attributes as a comma-separated list of `scope.key=value`
	 */
	private function formatShareAttributes(IShare $share): string {
		$attributes = $share->getAttributes()?->toArray() ?? [];
		return implode(', ', array_map(
			static fn (array $attribute): string => $attribute['scope'] . '.' . $attribute['key'] . '=' . json_encode($attribute['value']),
			$attributes,
		));
	}

	/**
	 * Restrict downloads of the reshares of the given node and its descendants
	 * whose sharer cannot download them through a chain of received shares
	 * that allow downloads, starting at the owner.
	 *
	 * @param array<string, true> $restrictedShareIds full ids of received shares to treat as restricted
	 */
	public function restrictDownloadOfReshares(Node $node, array $restrictedShareIds = []): void {
		$reshares = $this->getResharesOf($node);

		// Grow the allowed reshares from received shares outside of them, so that
		// reshares which only allow each other (cycles) end up restricted.
		$allowed = [];
		$allowsDownload = function (IShare $receivedShare) use ($restrictedShareIds, $reshares, &$allowed): bool {
			$id = $receivedShare->getFullId();
			return !isset($restrictedShareIds[$id])
				&& $receivedShare->getAttributes()?->getAttribute('permissions', 'download') !== false
				&& (!isset($reshares[$id]) || isset($allowed[$id]));
		};
		do {
			$changed = false;
			foreach ($reshares as $id => $reshare) {
				if (isset($allowed[$id]) || $reshare->getAttributes()?->getAttribute('permissions', 'download') === false) {
					continue;
				}
				if ($this->canDownloadThroughReceivedShares($reshare->getSharedBy(), $reshare->getNodeId(), $allowsDownload)) {
					$allowed[$id] = true;
					$changed = true;
				}
			}
		} while ($changed);

		foreach ($reshares as $id => $reshare) {
			if (isset($allowed[$id]) || $reshare->getAttributes()?->getAttribute('permissions', 'download') === false) {
				continue;
			}
			$attributes = $reshare->getAttributes() ?? $reshare->newAttributes();
			$attributes->setAttribute('permissions', 'download', false);
			$reshare->setAttributes($attributes);
			$this->factory->getProviderForType($reshare->getShareType())->update($reshare);
		}
	}

	/**
	 * Get the shares of the node and its descendants that were not created by the node owner.
	 *
	 * @return array<string, IShare> shares indexed by their full id
	 */
	private function getResharesOf(Node $node): array {
		$internalPath = $node->getInternalPath();

		$qb = $this->connection->getQueryBuilder();
		$qb->select('s.id', 's.share_type')
			->from('share', 's')
			->innerJoin('s', 'filecache', 'f', $qb->expr()->eq('s.file_source', 'f.fileid'))
			->where($qb->expr()->eq('f.storage', $qb->createNamedParameter($node->getStorage()->getCache()->getNumericStorageId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('s.item_type', $qb->createNamedParameter(['file', 'folder'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->neq('s.share_type', $qb->createNamedParameter(IShare::TYPE_USERGROUP, IQueryBuilder::PARAM_INT)));

		$owner = $node->getOwner()?->getUID();
		if ($owner !== null) {
			$qb->andWhere($qb->expr()->neq('s.uid_initiator', $qb->createNamedParameter($owner)));
		}
		if ($internalPath !== '') {
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->eq('f.fileid', $qb->createNamedParameter($node->getId(), IQueryBuilder::PARAM_INT)),
				$qb->expr()->like('f.path', $qb->createNamedParameter($this->connection->escapeLikeParameter($internalPath) . '/%')),
			));
		}

		$reshares = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetchAssociative()) {
			try {
				$reshare = $this->factory->getProviderForType((int)$row['share_type'])->getShareById((string)$row['id']);
				$reshares[$reshare->getFullId()] = $reshare;
			} catch (ProviderException|ShareNotFound) {
			}
		}
		$result->closeCursor();

		return $reshares;
	}

	/**
	 * Whether the user can download the node through their own storage or
	 * through one of the shares they received it from.
	 *
	 * @param callable(IShare): bool $allowsDownload whether a received share allows downloads
	 */
	private function canDownloadThroughReceivedShares(string $userId, int $nodeId, callable $allowsDownload): bool {
		try {
			$nodes = $this->rootFolder->getUserFolder($userId)->getById($nodeId);
		} catch (\Exception $e) {
			$this->logger->warning('Could not resolve the received shares of ' . $userId . ', restricting downloads of their reshares', ['exception' => $e]);
			return false;
		}

		foreach ($nodes as $node) {
			if (ViewOnly::canDownloadThroughMount($node, $allowsDownload)) {
				return true;
			}
		}

		return false;
	}

	#[Override]
	public function acceptShare(IShare $share, string $recipientId): IShare {
		[$providerId,] = $this->splitFullId($share->getFullId());
		$provider = $this->factory->getProvider($providerId);

		if (!($provider instanceof IShareProviderSupportsAccept)) {
			throw new \InvalidArgumentException($this->l->t('Share provider does not support accepting'));
		}
		/** @var IShareProvider&IShareProviderSupportsAccept $provider */
		$provider->acceptShare($share, $recipientId);

		$event = new ShareAcceptedEvent($share);
		$this->dispatchEvent($event, 'share accepted');

		return $share;
	}

	/**
	 * Updates the password of the given share if it is not the same as the
	 * password of the original share.
	 *
	 * @param IShare $share the share to update its password.
	 * @param IShare $originalShare the original share to compare its
	 *                              password with.
	 * @return bool whether the password was updated or not.
	 */
	private function updateSharePasswordIfNeeded(IShare $share, IShare $originalShare): bool {
		$passwordsAreDifferent = ($share->getPassword() !== $originalShare->getPassword())
			&& (($share->getPassword() !== null && $originalShare->getPassword() === null)
				|| ($share->getPassword() === null && $originalShare->getPassword() !== null)
				|| ($share->getPassword() !== null && $originalShare->getPassword() !== null
					&& !$this->hasher->verify($share->getPassword(), $originalShare->getPassword())));

		// Password updated.
		if ($passwordsAreDifferent) {
			// Verify the password
			$this->verifyPassword($share->getPassword());

			// If a password is set. Hash it!
			if (!empty($share->getPassword())) {
				$share->setPasswordHash($this->hasher->hash($share->getPassword()));
				if ($share->getShareType() === IShare::TYPE_EMAIL) {
					// Shares shared by email have temporary passwords
					$this->setSharePasswordExpirationTime($share);
				}

				return true;
			} else {
				// Empty string and null are seen as NOT password protected
				$share->setPassword(null);
				if ($share->getShareType() === IShare::TYPE_EMAIL) {
					$share->setPasswordExpirationTime(null);
				}
				return true;
			}
		} else {
			// Reset the password to the original one, as it is either the same
			// as the "new" password or a hashed version of it.
			$password = $originalShare->getPassword();
			if ($password !== null && $originalShare->isPasswordHashed()) {
				$share->setPasswordHash($password);
			} else {
				$share->setPassword($password);
			}
		}

		return false;
	}

	/**
	 * Set the share's password expiration time
	 */
	private function setSharePasswordExpirationTime(IShare $share): void {
		if (!$this->config->getSystemValueBool('sharing.enable_mail_link_password_expiration', false)) {
			// Sets password expiration date to NULL
			$share->setPasswordExpirationTime();
			return;
		}
		// Sets password expiration date
		$expirationTime = null;
		$now = new \DateTime();
		$expirationInterval = $this->config->getSystemValue('sharing.mail_link_password_expiration_interval', 3600);
		$expirationTime = $now->add(new \DateInterval('PT' . $expirationInterval . 'S'));
		$share->setPasswordExpirationTime($expirationTime);
	}

	/**
	 * Delete all the children of this share
	 *
	 * @param IShare $share
	 * @return list<IShare> List of deleted shares
	 */
	protected function deleteChildren(IShare $share): array {
		$deletedShares = [];

		$provider = $this->factory->getProviderForType($share->getShareType());

		foreach ($provider->getChildren($share) as $child) {
			$this->dispatchEvent(new BeforeShareDeletedEvent($child), 'before share deleted');

			$deletedChildren = $this->deleteChildren($child);
			$deletedShares = array_merge($deletedShares, $deletedChildren);

			$provider->delete($child);
			$this->dispatchEvent(new ShareDeletedEvent($child), 'share deleted');
			$deletedShares[] = $child;
		}

		return $deletedShares;
	}

	/** Promote re-shares into direct shares so that target user keeps access */
	protected function promoteReshares(IShare $share): void {
		try {
			$node = $share->getNode();
		} catch (NotFoundException) {
			/* Skip if node not found */
			return;
		}

		$userIds = [];

		if ($share->getShareType() === IShare::TYPE_USER) {
			$userIds[] = $share->getSharedWith();
		} elseif ($share->getShareType() === IShare::TYPE_GROUP) {
			$group = $this->groupManager->get($share->getSharedWith());
			$users = $group?->getUsers() ?? [];

			foreach ($users as $user) {
				/* Skip share owner */
				if ($user->getUID() === $share->getShareOwner() || $user->getUID() === $share->getSharedBy()) {
					continue;
				}
				$userIds[] = $user->getUID();
			}
		} else {
			/* We only support user and group shares */
			return;
		}

		$reshareRecords = [];
		$shareTypes = [
			IShare::TYPE_GROUP,
			IShare::TYPE_USER,
			IShare::TYPE_LINK,
			IShare::TYPE_REMOTE,
			IShare::TYPE_EMAIL,
		];

		// Figure out which users has some shares with which providers
		$qb = $this->connection->getQueryBuilder();
		$qb->select('uid_initiator', 'share_type', 'uid_owner', 'file_source')
			->from('share')
			->andWhere($qb->expr()->in('item_type', $qb->createNamedParameter(['file', 'folder'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->in('share_type', $qb->createNamedParameter($shareTypes, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere(
				$qb->expr()->orX(
					$qb->expr()->in('uid_initiator', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)),
					// Special case for old shares created via the web UI
					$qb->expr()->andX(
						$qb->expr()->in('uid_owner', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)),
						$qb->expr()->isNull('uid_initiator')
					)
				)
			);

		if (!$node instanceof Folder) {
			$qb->andWhere($qb->expr()->eq('file_source', $qb->createNamedParameter($node->getId(), IQueryBuilder::PARAM_INT)));
		}

		$qb->orderBy('id');

		$cursor = $qb->executeQuery();
		/** @var array<string, list<array{IShare::TYPE_*, Node}>> $rawShare */
		$rawShares = [];
		while ($data = $cursor->fetchAssociative()) {
			if (!isset($rawShares[$data['uid_initiator']])) {
				$rawShares[$data['uid_initiator']] = [];
			}
			if (!in_array($data['share_type'], $rawShares[$data['uid_initiator']], true)) {
				if ($node instanceof Folder) {
					if ($data['file_source'] === null || $data['uid_owner'] === null) {
						/* Ignore share of non-existing node */
						continue;
					}

					// for federated shares the owner can be a remote user, in this
					// case we use the initiator
					if ($this->userManager->userExists($data['uid_owner'])) {
						$userFolder = $this->rootFolder->getUserFolder($data['uid_owner']);
					} else {
						$userFolder = $this->rootFolder->getUserFolder($data['uid_initiator']);
					}
					$sharedNode = $userFolder->getFirstNodeById((int)$data['file_source']);
					if (!$sharedNode) {
						continue;
					}
					if ($node->getRelativePath($sharedNode->getPath()) !== null) {
						$rawShares[$data['uid_initiator']][] = [(int)$data['share_type'], $sharedNode];
					}
				} elseif ($node instanceof File) {
					$rawShares[$data['uid_initiator']][] = [(int)$data['share_type'], $node];
				}
			}
		}
		$cursor->closeCursor();

		foreach ($rawShares as $userId => $shareInfos) {
			foreach ($shareInfos as $shareInfo) {
				[$shareType, $sharedNode] = $shareInfo;
				try {
					$provider = $this->factory->getProviderForType($shareType);
				} catch (ProviderException) {
					continue;
				}

				$shares = $provider->getSharesBy($userId, $shareType, $sharedNode, false, -1, 0);
				foreach ($shares as $child) {
					$reshareRecords[] = $child;
				}
			}
		}

		foreach ($reshareRecords as $child) {
			try {
				/* Check if the share is still valid (means the resharer still has access to the file through another mean) */
				$this->generalChecks($child);
			} catch (GenericShareException $e) {
				/* The check is invalid, promote it to a direct share from the sharer of parent share */
				$this->logger->debug('Promote reshare because of exception ' . $e->getMessage(), ['exception' => $e, 'fullId' => $child->getFullId()]);
				try {
					$child->setSharedBy($share->getSharedBy());
					$this->updateShare($child);
				} catch (GenericShareException|\InvalidArgumentException $e) {
					$this->logger->warning('Failed to promote reshare because of exception ' . $e->getMessage(), ['exception' => $e, 'fullId' => $child->getFullId()]);
				}
			}
		}
	}

	#[Override]
	public function deleteShare(IShare $share): void {
		try {
			$share->getFullId();
		} catch (\UnexpectedValueException $e) {
			throw new \InvalidArgumentException($this->l->t('Share does not have a full ID'));
		}

		$this->dispatchEvent(new BeforeShareDeletedEvent($share), 'before share deleted');

		// Get all children and delete them as well
		$this->deleteChildren($share);

		// Do the actual delete
		$provider = $this->factory->getProviderForType($share->getShareType());
		$provider->delete($share);

		$this->dispatchEvent(new ShareDeletedEvent($share), 'share deleted');

		// Promote reshares of the deleted share
		$this->promoteReshares($share);
	}

	#[Override]
	public function deleteFromSelf(IShare $share, string $recipientId): void {
		[$providerId,] = $this->splitFullId($share->getFullId());
		$provider = $this->factory->getProvider($providerId);

		$provider->deleteFromSelf($share, $recipientId);
		$event = new ShareDeletedFromSelfEvent($share);
		$this->dispatchEvent($event, 'leave share');
	}

	#[Override]
	public function restoreShare(IShare $share, string $recipientId): IShare {
		[$providerId,] = $this->splitFullId($share->getFullId());
		$provider = $this->factory->getProvider($providerId);

		return $provider->restore($share, $recipientId);
	}

	#[Override]
	public function moveShare(IShare $share, string $recipientId): IShare {
		if ($share->getShareType() === IShare::TYPE_LINK
			|| $share->getShareType() === IShare::TYPE_EMAIL) {
			throw new \InvalidArgumentException($this->l->t('Cannot change target of link share'));
		}

		if ($share->getShareType() === IShare::TYPE_USER && $share->getSharedWith() !== $recipientId) {
			throw new \InvalidArgumentException($this->l->t('Invalid share recipient'));
		}
		$recipient = $this->userManager->get($recipientId);
		if (!$recipient) {
			throw new \InvalidArgumentException($this->l->t('Unknown share recipient'));
		}

		if ($share->getShareType() === IShare::TYPE_GROUP) {
			$sharedWith = $this->groupManager->get($share->getSharedWith());
			if (is_null($sharedWith)) {
				throw new \InvalidArgumentException($this->l->t('Group "%s" does not exist', [$share->getSharedWith()]));
			}
			if (!$sharedWith->inGroup($recipient)) {
				throw new \InvalidArgumentException($this->l->t('Invalid share recipient'));
			}
		}

		[$providerId,] = $this->splitFullId($share->getFullId());
		$provider = $this->factory->getProvider($providerId);

		$result = $provider->move($share, $recipientId);

		$this->dispatchEvent(new ShareMovedEvent($share, $recipient), 'share moved');

		return $result;
	}

	#[Override]
	public function getSharesInFolder($userId, Folder $node, bool $reshares = false, bool $shallow = true): array {
		$providers = $this->factory->getAllProviders();
		if (!$shallow) {
			throw new \Exception('non-shallow getSharesInFolder is no longer supported');
		}

		$isOwnerless = $node->getMountPoint() instanceof IShareOwnerlessMount;

		$shares = [];
		foreach ($providers as $provider) {
			if ($isOwnerless) {
				// If the provider does not implement the additional interface,
				// we lack a performant way of querying all shares and therefore ignore the provider.
				if ($provider instanceof IShareProviderSupportsAllSharesInFolder) {
					foreach ($provider->getAllSharesInFolder($node) as $fid => $data) {
						$shares[$fid] ??= [];
						$shares[$fid] = array_merge($shares[$fid], $data);
					}
				}
			} else {
				foreach ($provider->getSharesInFolder($userId, $node, $reshares) as $fid => $data) {
					$shares[$fid] ??= [];
					$shares[$fid] = array_merge($shares[$fid], $data);
				}
			}
		}

		return $shares;
	}

	#[Override]
	public function getSharesBy(string $userId, int $shareType, ?Node $path = null, bool $reshares = false, int $limit = 50, int $offset = 0, bool $onlyValid = true): array {
		if ($path !== null
			&& !($path instanceof File)
			&& !($path instanceof Folder)) {
			throw new \InvalidArgumentException($this->l->t('Invalid path'));
		}

		try {
			$provider = $this->factory->getProviderForType($shareType);
		} catch (ProviderException $e) {
			return [];
		}

		if ($onlyValid && $this->config->getAppValue('files_sharing', 'hide_disabled_user_shares', 'no') === 'yes') {
			/*
			 * If shares from disabled users are hidden, check user status first to avoid useless work.
			 * Otherwise all shares would’ve been filtered out by checkShare anyway.
			 */
			$user = $this->userManager->get($userId);
			if ($user?->isEnabled() === false) {
				return [];
			}
		}

		if ($path?->getMountPoint() instanceof IShareOwnerlessMount) {
			$shares = array_filter($provider->getSharesByPath($path), static fn (IShare $share) => $share->getShareType() === $shareType);
		} else {
			$shares = $provider->getSharesBy($userId, $shareType, $path, $reshares, $limit, $offset);
		}

		/*
		 * Work around so we don't return expired shares but still follow
		 * proper pagination.
		 */

		$shares2 = [];

		while (true) {
			$added = 0;
			foreach ($shares as $share) {
				$added++;
				if ($onlyValid) {
					try {
						$this->checkShare($share, $added, $userId);
					} catch (ShareNotFound $e) {
						// Ignore since this basically means the share is deleted
						continue;
					}
				}

				$shares2[] = $share;

				if (count($shares2) === $limit) {
					break;
				}
			}

			// If we did not fetch more shares than the limit then there are no more shares
			if (count($shares) < $limit) {
				break;
			}

			if (count($shares2) === $limit) {
				break;
			}

			// If there was no limit on the select we are done
			if ($limit === -1) {
				break;
			}

			$offset += $added;

			// Fetch again $limit shares
			if ($path?->getMountPoint() instanceof IShareOwnerlessMount) {
				// We already fetched all shares, so end here
				$shares = [];
			} else {
				$shares = $provider->getSharesBy($userId, $shareType, $path, $reshares, $limit, $offset);
			}

			// No more shares means we are done
			if (empty($shares)) {
				break;
			}
		}

		$shares = $shares2;

		return $shares;
	}

	#[Override]
	public function getSharesByNodes(string $userId, int $shareType, array $nodes): array {
		try {
			$provider = $this->factory->getProviderForType($shareType);
		} catch (ProviderException) {
			return [];
		}

		if ($this->config->getAppValue('files_sharing', 'hide_disabled_user_shares', 'no') === 'yes'
			&& $this->userManager->get($userId)?->isEnabled() === false) {
			return [];
		}

		$shares = [];
		$lookup = [];
		foreach ($nodes as $node) {
			if ($node->getMountPoint() instanceof IShareOwnerlessMount) {
				// Every share of the path, not only the ones the user created
				$shares[] = array_filter($provider->getSharesByPath($node), static fn (IShare $share): bool => $share->getShareType() === $shareType);
			} elseif ($provider instanceof IShareProviderSupportsFileIds) {
				$lookup[] = $node->getId();
			} else {
				$shares[] = $provider->getSharesBy($userId, $shareType, $node, false, -1, 0);
			}
		}
		foreach (array_chunk(array_values(array_unique($lookup)), 1000) as $fileIds) {
			/** @var IShareProviderSupportsFileIds $provider */
			$shares[] = $provider->getSharesByFileIds($userId, $shareType, $fileIds);
		}

		return $this->groupValidSharesByFileId(array_merge(...$shares), $userId);
	}

	#[Override]
	public function getSharedWithByNodes(string $userId, int $shareType, array $nodes): array {
		try {
			$provider = $this->factory->getProviderForType($shareType);
		} catch (ProviderException) {
			return [];
		}

		$shares = [];
		if ($provider instanceof IShareProviderSupportsFileIds) {
			$fileIds = array_values(array_unique(array_map(static fn (Node $node): int => $node->getId(), $nodes)));
			foreach (array_chunk($fileIds, 1000) as $chunk) {
				$shares[] = $provider->getSharedWithByFileIds($userId, $shareType, $chunk);
			}
		} else {
			foreach ($nodes as $node) {
				$shares[] = $provider->getSharedWith($userId, $shareType, $node, -1, 0);
			}
		}

		return $this->groupValidSharesByFileId(array_merge(...$shares), $userId);
	}

	/**
	 * Drop the expired and invalid shares, like `getSharesBy()` and `getSharedWith()` do
	 *
	 * @param list<IShare> $shares
	 * @return array<int, list<IShare>>
	 */
	private function groupValidSharesByFileId(array $shares, string $userId): array {
		$result = [];
		foreach ($shares as $share) {
			try {
				$this->checkShare($share, viewer: $userId);
			} catch (ShareNotFound) {
				continue;
			}
			$result[$share->getNodeId()][] = $share;
		}
		return $result;
	}

	#[Override]
	public function getSharedWith(string $userId, int $shareType, ?Node $node = null, int $limit = 50, int $offset = 0): array {
		try {
			$provider = $this->factory->getProviderForType($shareType);
		} catch (ProviderException $e) {
			return [];
		}

		$shares = $provider->getSharedWith($userId, $shareType, $node, $limit, $offset);

		// remove all shares which are already expired
		foreach ($shares as $key => $share) {
			try {
				$this->checkShare($share, viewer: $userId);
			} catch (ShareNotFound $e) {
				unset($shares[$key]);
			}
		}

		return $shares;
	}

	/**
	 * @inheritDoc
	 */
	#[\Override]
	public function getSharedWithByPath(string $userId, int $shareType, string $path, bool $forChildren, int $limit = 50, int $offset = 0): iterable {
		try {
			$provider = $this->factory->getProviderForType($shareType);
		} catch (ProviderException $e) {
			return [];
		}

		if (!$provider instanceof IPartialShareProvider) {
			throw new \RuntimeException(\get_class($provider) . ' must implement IPartialShareProvider');
		}

		$shares = $provider->getSharedWithByPath(
			$userId,
			$shareType,
			$path,
			$forChildren,
			$limit,
			$offset,
		);

		if (\is_array($shares)) {
			$shares = new ArrayIterator($shares);
		} elseif (!$shares instanceof \Iterator) {
			$shares = new \IteratorIterator($shares);
		}

		return new \CallbackFilterIterator($shares, function (IShare $share) use ($userId) {
			// remove all shares which are already expired
			try {
				$this->checkShare($share, viewer: $userId);
				return true;
			} catch (ShareNotFound $e) {
				return false;
			}
		});
	}

	#[Override]
	public function getDeletedSharedWith(string $userId, int $shareType, ?Node $node = null, int $limit = 50, int $offset = 0): array {
		$shares = $this->getSharedWith($userId, $shareType, $node, $limit, $offset);

		// Only get shares deleted shares and where the owner still exists
		return array_filter($shares, fn (IShare $share): bool => $share->getPermissions() === 0
			&& $this->userManager->userExists($share->getShareOwner()));
	}

	#[Override]
	public function getShareById($id, $recipient = null, bool $onlyValid = true): IShare {
		if ($id === null) {
			throw new ShareNotFound();
		}

		[$providerId, $id] = $this->splitFullId($id);

		try {
			$provider = $this->factory->getProvider($providerId);
		} catch (ProviderException $e) {
			throw new ShareNotFound();
		}

		$share = $provider->getShareById($id, $recipient);

		if ($onlyValid) {
			$this->checkShare($share, viewer: $recipient);
		}

		return $share;
	}

	#[Override]
	public function getShareByToken(string $token): IShare {
		// tokens cannot be valid local usernames or empty
		if ($token === '' || $this->userManager->userExists($token)) {
			throw new ShareNotFound();
		}
		$share = null;
		try {
			if ($this->config->getAppValue('core', 'shareapi_allow_links', 'yes') === 'yes') {
				$provider = $this->factory->getProviderForType(IShare::TYPE_LINK);
				$share = $provider->getShareByToken($token);
			}
		} catch (ProviderException|ShareNotFound) {
		}

		// If it is not a link share try to fetch a federated share by token
		if ($share === null) {
			try {
				$provider = $this->factory->getProviderForType(IShare::TYPE_REMOTE);
				$share = $provider->getShareByToken($token);
			} catch (ProviderException|ShareNotFound) {
			}
		}

		// Try to fetch a federated share by access token
		if ($share === null) {
			try {
				$provider = $this->factory->getProviderForType(IShare::TYPE_REMOTE);
				$tokenProvider = Server::get(PublicKeyTokenProvider::class);
				$accessTokenDb = $tokenProvider->getToken($token);
				$refreshToken = $accessTokenDb->getUID();
				$share = $provider->getShareByToken($refreshToken);
			} catch (ProviderException|ShareNotFound|InvalidTokenException $e) {
			}
		}

		// If it is not a link share try to fetch a mail share by token
		if ($share === null && $this->shareProviderExists(IShare::TYPE_EMAIL)) {
			try {
				$provider = $this->factory->getProviderForType(IShare::TYPE_EMAIL);
				$share = $provider->getShareByToken($token);
			} catch (ProviderException|ShareNotFound) {
			}
		}

		if ($share === null && $this->shareProviderExists(IShare::TYPE_CIRCLE)) {
			try {
				$provider = $this->factory->getProviderForType(IShare::TYPE_CIRCLE);
				$share = $provider->getShareByToken($token);
			} catch (ProviderException|ShareNotFound) {
			}
		}

		if ($share === null && $this->shareProviderExists(IShare::TYPE_ROOM)) {
			try {
				$provider = $this->factory->getProviderForType(IShare::TYPE_ROOM);
				$share = $provider->getShareByToken($token);
			} catch (ProviderException|ShareNotFound) {
			}
		}

		if ($share === null) {
			throw new ShareNotFound($this->l->t('The requested share does not exist anymore'));
		}

		$this->checkShare($share);

		/*
		 * Reduce the permissions for link or email shares if public upload is not enabled
		 */
		if (($share->getShareType() === IShare::TYPE_LINK || $share->getShareType() === IShare::TYPE_EMAIL)
			&& $share->getNodeType() === 'folder' && !$this->shareApiLinkAllowPublicUpload()) {
			$share->setPermissions($share->getPermissions() & ~(Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE));
		}

		return $share;
	}

	/**
	 * Whether a share has to be hidden because one of the accounts involved in it
	 * is disabled.
	 *
	 * A share initiated by an account that got disabled stays visible to the owner
	 * of the shared item, so that they can still manage or delete it.
	 *
	 * @param ?string $viewer Account the share is checked for, if known
	 */
	private function isHiddenDisabledUserShare(IShare $share, ?string $viewer = null): bool {
		if ($this->config->getAppValue('files_sharing', 'hide_disabled_user_shares', 'yes') !== 'yes') {
			return false;
		}

		$uids = [$share->getShareOwner()];
		if ($viewer !== $share->getShareOwner() && $share->getSharedBy() !== $share->getShareOwner()) {
			$uids[] = $share->getSharedBy();
		}

		foreach ($uids as $uid) {
			$user = $this->userManager->get($uid);
			if ($user?->isEnabled() === false) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check expire date and disabled owner
	 *
	 * @param int &$added If given, will be decremented if the share is deleted
	 * @param ?string $viewer Account the share is checked for, defaults to the account of the current session
	 * @throws ShareNotFound
	 */
	private function checkShare(IShare $share, int &$added = 1, ?string $viewer = null): void {
		if ($share->isExpired()) {
			$this->deleteShare($share);
			// Remove 1 to added, because this share was deleted
			$added--;
			throw new ShareNotFound($this->l->t('The requested share does not exist anymore'));
		}
		if ($this->isHiddenDisabledUserShare($share, $viewer ?? $this->userSession->getUser()?->getUID())) {
			throw new ShareNotFound($this->l->t('The requested share does not exist anymore'));
		}

		// For link and email shares, verify the share owner can still create such shares
		if ($share->getShareType() === IShare::TYPE_LINK || $share->getShareType() === IShare::TYPE_EMAIL) {
			$shareOwner = $this->userManager->get($share->getShareOwner());
			if ($shareOwner === null) {
				throw new ShareNotFound($this->l->t('The requested share does not exist anymore'));
			}
			if (!$this->userCanCreateLinkShares($shareOwner)) {
				throw new ShareNotFound($this->l->t('The requested share does not exist anymore'));
			}
		}
	}

	#[Override]
	public function checkPassword(IShare $share, ?string $password): bool {

		// if the share is not password protected or the password to check is empty, there is nothing to check
		if ($password === null || !$share->isPasswordProtected()) {
			return false;
		}

		// Makes sure password hasn't expired
		$expirationTime = $share->getPasswordExpirationTime();
		if ($expirationTime !== null && $expirationTime < new \DateTime()) {
			return false;
		}

		if (!$share->isPasswordHashed()) {
			throw new RuntimeException('The password must be hashed already.');
		}

		$newHash = '';
		if (!$this->hasher->verify($password, $share->getPassword(), $newHash)) {
			return false;
		}

		if (!empty($newHash)) {
			$share->setPasswordHash($newHash);
			$provider = $this->factory->getProviderForType($share->getShareType());
			$provider->update($share);
		}

		return true;
	}

	#[Override]
	public function userDeleted(string $uid): void {
		$types = [IShare::TYPE_USER, IShare::TYPE_GROUP, IShare::TYPE_LINK, IShare::TYPE_REMOTE, IShare::TYPE_EMAIL];

		foreach ($types as $type) {
			try {
				$provider = $this->factory->getProviderForType($type);
			} catch (ProviderException $e) {
				continue;
			}
			$provider->userDeleted($uid, $type);
		}
	}

	#[Override]
	public function groupDeleted(string $gid): void {
		foreach ([IShare::TYPE_GROUP, IShare::TYPE_REMOTE_GROUP] as $type) {
			try {
				$provider = $this->factory->getProviderForType($type);
			} catch (ProviderException $e) {
				continue;
			}
			$provider->groupDeleted($gid);
		}

		$excludedGroups = $this->config->getAppValue('core', 'shareapi_exclude_groups_list', '');
		if ($excludedGroups === '') {
			return;
		}

		$excludedGroups = json_decode($excludedGroups, true);
		if (json_last_error() !== JSON_ERROR_NONE) {
			return;
		}

		$excludedGroups = array_diff($excludedGroups, [$gid]);
		$this->config->setAppValue('core', 'shareapi_exclude_groups_list', json_encode($excludedGroups));
	}

	#[Override]
	public function userDeletedFromGroup(string $uid, string $gid): void {
		foreach ([IShare::TYPE_GROUP, IShare::TYPE_REMOTE_GROUP] as $type) {
			try {
				$provider = $this->factory->getProviderForType($type);
			} catch (ProviderException $e) {
				continue;
			}
			$provider->userDeletedFromGroup($uid, $gid);
		}
	}

	#[\Override]
	public function getAccessList(Node $path, $recursive = true, $currentAccess = false): array {
		$owner = $path->getOwner();

		if ($owner === null) {
			return [];
		}

		$owner = $owner->getUID();

		if ($currentAccess) {
			$al = ['users' => [], 'remote' => [], 'public' => false, 'mail' => []];
		} else {
			$al = ['users' => [], 'remote' => false, 'public' => false, 'mail' => []];
		}
		if (!$this->userManager->userExists($owner)) {
			return $al;
		}

		//Get node for the owner and correct the owner in case of external storage
		$userFolder = $this->rootFolder->getUserFolder($owner);
		if ($path->getId() !== $userFolder->getId() && !$userFolder->isSubNode($path)) {
			$path = $userFolder->getFirstNodeById($path->getId());
			if ($path === null || $path->getOwner() === null) {
				return [];
			}
			$owner = $path->getOwner()->getUID();
		}

		$providers = $this->factory->getAllProviders();

		/** @var Node[] $nodes */
		$nodes = [];

		if ($currentAccess) {
			$ownerPath = $path->getPath();
			$ownerPath = explode('/', $ownerPath, 4);
			if (count($ownerPath) < 4) {
				$ownerPath = '';
			} else {
				$ownerPath = $ownerPath[3];
			}
			$al['users'][$owner] = [
				'node_id' => $path->getId(),
				'node_path' => '/' . $ownerPath,
			];
		} else {
			$al['users'][] = $owner;
		}

		// Collect all the shares
		while ($path->getPath() !== $userFolder->getPath()) {
			$nodes[] = $path;
			if (!$recursive) {
				break;
			}
			$path = $path->getParent();
		}

		foreach ($providers as $provider) {
			$tmp = $provider->getAccessList($nodes, $currentAccess);

			foreach ($tmp as $k => $v) {
				if (isset($al[$k])) {
					if (is_array($al[$k])) {
						if ($currentAccess) {
							$al[$k] += $v;
						} else {
							$al[$k] = array_merge($al[$k], $v);
							$al[$k] = array_unique($al[$k]);
							$al[$k] = array_values($al[$k]);
						}
					} else {
						$al[$k] = $al[$k] || $v;
					}
				} else {
					$al[$k] = $v;
				}
			}
		}

		return $al;
	}

	#[Override]
	public function newShare(): IShare {
		return new \OC\Share20\Share($this->rootFolder, $this->userManager);
	}

	#[Override]
	public function shareApiEnabled(): bool {
		return $this->config->getAppValue('core', 'shareapi_enabled', 'yes') === 'yes';
	}

	#[Override]
	public function shareApiAllowLinks(?IUser $user = null): bool {
		if ($this->config->getAppValue('core', 'shareapi_allow_links', 'yes') !== 'yes') {
			return false;
		}

		$user = $user ?? $this->userSession->getUser();
		if ($user) {
			$excludedGroups = json_decode($this->config->getAppValue('core', 'shareapi_allow_links_exclude_groups', '[]'));
			if ($excludedGroups) {
				$userGroups = $this->groupManager->getUserGroupIds($user);
				return !(bool)array_intersect($excludedGroups, $userGroups);
			}
		}

		return true;
	}

	/**
	 * Check if a specific user can create link shares
	 *
	 * @param IUser $user The user to check
	 * @return bool
	 */
	protected function userCanCreateLinkShares(IUser $user): bool {
		return $this->shareApiAllowLinks($user);
	}

	#[Override]
	public function shareApiLinkEnforcePassword(bool $checkGroupMembership = true): bool {
		// Password enforcement requires the default password prompt to be enabled.
		if (!$this->appConfig->getValueBool('core', ConfigLexicon::SHARE_LINK_PASSWORD_DEFAULT)) {
			return false;
		}

		$excludedGroups = $this->config->getAppValue('core', 'shareapi_enforce_links_password_excluded_groups', '');
		if ($excludedGroups !== '' && $checkGroupMembership) {
			$excludedGroups = json_decode($excludedGroups);
			$user = $this->userSession->getUser();
			if ($user) {
				$userGroups = $this->groupManager->getUserGroupIds($user);
				if ((bool)array_intersect($excludedGroups, $userGroups)) {
					return false;
				}
			}
		}
		return $this->appConfig->getValueBool('core', ConfigLexicon::SHARE_LINK_PASSWORD_ENFORCED);
	}

	#[Override]
	public function shareApiLinkDefaultExpireDate(): bool {
		return $this->appConfig->getValueBool('core', ConfigLexicon::SHARE_LINK_EXPIRE_DATE_DEFAULT);
	}

	#[Override]
	public function shareApiLinkDefaultExpireDateEnforced(): bool {
		return $this->shareApiLinkDefaultExpireDate()
			&& $this->appConfig->getValueBool('core', ConfigLexicon::SHARE_LINK_EXPIRE_DATE_ENFORCED);
	}

	#[Override]
	public function shareApiLinkDefaultExpireDays(): int {
		return (int)$this->config->getAppValue('core', 'shareapi_expire_after_n_days', '7');
	}

	#[Override]
	public function shareApiInternalDefaultExpireDate(): bool {
		return $this->config->getAppValue('core', 'shareapi_default_internal_expire_date', 'no') === 'yes';
	}

	#[Override]
	public function shareApiRemoteDefaultExpireDate(): bool {
		return $this->config->getAppValue('core', 'shareapi_default_remote_expire_date', 'no') === 'yes';
	}

	#[Override]
	public function shareApiInternalDefaultExpireDateEnforced(): bool {
		return $this->shareApiInternalDefaultExpireDate()
			&& $this->config->getAppValue('core', 'shareapi_enforce_internal_expire_date', 'no') === 'yes';
	}

	#[Override]
	public function shareApiRemoteDefaultExpireDateEnforced(): bool {
		return $this->shareApiRemoteDefaultExpireDate()
			&& $this->config->getAppValue('core', 'shareapi_enforce_remote_expire_date', 'no') === 'yes';
	}

	#[Override]
	public function shareApiInternalDefaultExpireDays(): int {
		return (int)$this->config->getAppValue('core', 'shareapi_internal_expire_after_n_days', '7');
	}

	#[Override]
	public function shareApiRemoteDefaultExpireDays(): int {
		return (int)$this->config->getAppValue('core', 'shareapi_remote_expire_after_n_days', '7');
	}

	#[Override]
	public function shareApiLinkAllowPublicUpload(): bool {
		return $this->config->getAppValue('core', 'shareapi_allow_public_upload', 'yes') === 'yes';
	}

	#[Override]
	public function shareWithGroupMembersOnly(): bool {
		return $this->config->getAppValue('core', 'shareapi_only_share_with_group_members', 'no') === 'yes';
	}

	#[Override]
	public function shareWithGroupMembersOnlyExcludeGroupsList(): array {
		if (!$this->shareWithGroupMembersOnly()) {
			return [];
		}
		$excludeGroups = $this->config->getAppValue('core', 'shareapi_only_share_with_group_members_exclude_group_list', '');
		return json_decode($excludeGroups, true) ?? [];
	}

	#[Override]
	public function allowGroupSharing(): bool {
		return $this->config->getAppValue('core', 'shareapi_allow_group_sharing', 'yes') === 'yes';
	}

	#[Override]
	public function allowEnumeration(): bool {
		return $this->config->getAppValue('core', 'shareapi_allow_share_dialog_user_enumeration', 'yes') === 'yes';
	}

	#[Override]
	public function limitEnumerationToGroups(): bool {
		return $this->allowEnumeration()
			&& $this->config->getAppValue('core', 'shareapi_restrict_user_enumeration_to_group', 'no') === 'yes';
	}

	#[Override]
	public function limitEnumerationToPhone(): bool {
		return $this->allowEnumeration()
			&& $this->config->getAppValue('core', 'shareapi_restrict_user_enumeration_to_phone', 'no') === 'yes';
	}

	#[Override]
	public function allowEnumerationFullMatch(): bool {
		return $this->config->getAppValue('core', 'shareapi_restrict_user_enumeration_full_match', 'yes') === 'yes';
	}

	#[Override]
	public function matchEmail(): bool {
		return $this->config->getAppValue('core', 'shareapi_restrict_user_enumeration_full_match_email', 'yes') === 'yes';
	}

	#[Override]
	public function matchUserId(): bool {
		return $this->config->getAppValue('core', 'shareapi_restrict_user_enumeration_full_match_user_id', 'yes') === 'yes';
	}

	#[\Override]
	public function matchDisplayName(): bool {
		return $this->config->getAppValue('core', 'shareapi_restrict_user_enumeration_full_match_displayname', 'yes') === 'yes';
	}

	#[Override]
	public function ignoreSecondDisplayName(): bool {
		return $this->config->getAppValue('core', 'shareapi_restrict_user_enumeration_full_match_ignore_second_dn', 'no') === 'yes';
	}

	#[Override]
	public function allowCustomTokens(): bool {
		return $this->appConfig->getValueBool('core', ConfigLexicon::SHARE_CUSTOM_TOKEN);
	}

	#[Override]
	public function allowViewWithoutDownload(): bool {
		return $this->appConfig->getValueBool('core', 'shareapi_allow_view_without_download', true);
	}

	#[Override]
	public function currentUserCanEnumerateTargetUser(?IUser $currentUser, IUser $targetUser): bool {
		if ($this->allowEnumerationFullMatch()) {
			return true;
		}

		if (!$this->allowEnumeration()) {
			return false;
		}

		if (!$this->limitEnumerationToPhone() && !$this->limitEnumerationToGroups()) {
			// Enumeration is enabled and not restricted: OK
			return true;
		}

		if (!$currentUser instanceof IUser) {
			// Enumeration restrictions require an account
			return false;
		}

		// Enumeration is limited to phone match
		if ($this->limitEnumerationToPhone() && $this->knownUserService->isKnownToUser($currentUser->getUID(), $targetUser->getUID())) {
			return true;
		}

		// Enumeration is limited to groups
		if ($this->limitEnumerationToGroups()) {
			$currentUserGroupIds = $this->groupManager->getUserGroupIds($currentUser);
			$targetUserGroupIds = $this->groupManager->getUserGroupIds($targetUser);
			if (!empty(array_intersect($currentUserGroupIds, $targetUserGroupIds))) {
				return true;
			}
		}

		return false;
	}

	#[Override]
	public function sharingDisabledForUser(?string $userId): bool {
		return $this->shareDisableChecker->sharingDisabledForUser($userId);
	}

	#[Override]
	public function outgoingServer2ServerSharesAllowed(): bool {
		return $this->config->getAppValue('files_sharing', 'outgoing_server2server_share_enabled', 'yes') === 'yes';
	}

	#[Override]
	public function outgoingServer2ServerGroupSharesAllowed(): bool {
		return $this->config->getAppValue('files_sharing', 'outgoing_server2server_group_share_enabled', 'no') === 'yes';
	}

	#[Override]
	public function shareProviderExists(int $shareType): bool {
		try {
			$this->factory->getProviderForType($shareType);
		} catch (ProviderException $e) {
			return false;
		}

		return true;
	}

	#[\Override]
	public function registerShareProvider(string $shareProviderClass): void {
		$this->factory->registerProvider($shareProviderClass);
	}

	#[Override]
	public function getAllShares(): iterable {
		$providers = $this->factory->getAllProviders();

		foreach ($providers as $provider) {
			yield from $provider->getAllShares();
		}
	}

	private function getTokenLength(): int {
		$tokenLength = $this->appConfig->getValueInt('core', 'shareapi_token_length', ShareConstants::DEFAULT_TOKEN_LENGTH);
		$tokenLength = $tokenLength ?: ShareConstants::DEFAULT_TOKEN_LENGTH;

		// Token length should be within the defined min and max limits
		return max(ShareConstants::MIN_TOKEN_LENGTH, min($tokenLength, ShareConstants::MAX_TOKEN_LENGTH));
	}

	#[Override]
	public function generateToken(): string {
		// Initial token length
		$tokenLength = $this->getTokenLength();

		do {
			$tokenExists = false;

			for ($i = 0; $i <= 2; $i++) {
				// Generate a new token
				$token = $this->secureRandom->generate(
					$tokenLength,
					ISecureRandom::CHAR_HUMAN_READABLE,
				);

				try {
					// Try to fetch a share with the generated token
					$this->getShareByToken($token);
					$tokenExists = true; // Token exists, we need to try again
				} catch (ShareNotFound $e) {
					// Token is unique, exit the loop
					$tokenExists = false;
					break;
				}
			}

			// If we've reached the maximum attempts and the token still exists, increase the token length
			if ($tokenExists) {
				$tokenLength++;

				// Check if the token length exceeds the maximum allowed length
				if ($tokenLength > ShareConstants::MAX_TOKEN_LENGTH) {
					throw new ShareTokenException('Unable to generate a unique share token. Maximum token length exceeded.');
				}
			}
		} while ($tokenExists);

		return $token;
	}

	private function dispatchEvent(Event $event, string $name): void {
		try {
			$this->dispatcher->dispatchTyped($event);
		} catch (\Exception $e) {
			$this->logger->error("Error while sending '$name' event", ['exception' => $e]);
		}
	}

	#[\Override]
	public function getUsersForShare(IShare $share): iterable {
		$provider = $this->factory->getProviderForType($share->getShareType());
		if ($provider instanceof IShareProviderGetUsers) {
			return $provider->getUsersForShare($share);
		} else {
			return [];
		}
	}
}
