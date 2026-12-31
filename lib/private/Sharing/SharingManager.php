<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OC\Sharing;

use Exception;
use NCU\Sharing\Event\PostShareDeletedEvent;
use NCU\Sharing\Event\PostShareRecipientAddedEvent;
use NCU\Sharing\Event\PostShareRecipientRemovedEvent;
use NCU\Sharing\Event\PostShareSourceAddedEvent;
use NCU\Sharing\Event\PostShareSourceRemovedEvent;
use NCU\Sharing\Event\PostShareStateUpdatedEvent;
use NCU\Sharing\Event\PostShareUserStatusUpdatedEvent;
use NCU\Sharing\Event\SharesDefaultSetEvent;
use NCU\Sharing\Event\SharesDeletedEvent;
use NCU\Sharing\Event\SharesUpdatedEvent;
use NCU\Sharing\Exception\ShareInvalidException;
use NCU\Sharing\Exception\ShareOperationForbiddenException;
use NCU\Sharing\ISharingBackend;
use NCU\Sharing\ISharingManager;
use NCU\Sharing\ISharingRegistry;
use NCU\Sharing\Permission\ISharePermissionType;
use NCU\Sharing\Permission\SharePermission;
use NCU\Sharing\Property\ISharePropertyTypeModifyValue;
use NCU\Sharing\Property\ShareProperty;
use NCU\Sharing\Recipient\IShareRecipientType;
use NCU\Sharing\Recipient\IShareRecipientTypePublicSecret;
use NCU\Sharing\Recipient\IShareRecipientTypeSearch;
use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\Share;
use NCU\Sharing\ShareAccessContext;
use NCU\Sharing\ShareState;
use NCU\Sharing\ShareUser;
use NCU\Sharing\ShareUserStatus;
use NCU\Sharing\Source\ShareSource;
use OC\Core\Sharing\Permission\ReshareSharePermissionType;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\EventDispatcher\IEventListener;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Interaction\Actions\ShareAction;
use OCP\Interaction\RestrictInteractionEvent;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ISecureRandom;
use OCP\Share\IManager;
use OCP\Snowflake\ISnowflakeGenerator;
use OCP\User\Events\BeforeUserDeletedEvent;
use Psr\Clock\ClockInterface;
use Random\Randomizer;
use RuntimeException;

// TODO: Test sharing to federated users, groups and circles
// TODO: Implement share transfers
// TODO: Cache share owner

/**
 * @psalm-import-type SharingShare from Share
 * @template-implements IEventListener<BeforeUserDeletedEvent|SharesDefaultSetEvent>
 */
final class SharingManager implements ISharingManager, IEventListener {
	private readonly Randomizer $randomizer;

	private readonly IL10N $l10n;

	/**
	 * Events to be dispatched after the surrounding transaction is committed
	 *
	 * @var list<Event>
	 */
	private array $pendingEvents = [];

	public function __construct(
		private readonly IEventDispatcher $eventDispatcher,
		private readonly IUserManager $userManager,
		private readonly IFactory $l10nFactory,
		private readonly ISnowflakeGenerator $snowflakeGenerator,
		private readonly IDBConnection $dbConnection,
		private readonly ISharingRegistry $registry,
		private readonly ISharingBackend $backend,
		private readonly ClockInterface $clock,
		private readonly IManager $legacySharingManager,
		private readonly IConfig $config,
	) {
		$this->randomizer = new Randomizer();
		$this->l10n = $l10nFactory->get('sharing');
	}

	#[\Override]
	public function searchRecipients(
		ShareAccessContext $accessContext, ?array $filterRecipientTypeClasses, string $query, int $limit, int $offset, ?Share $forShare = null,
	): array {
		$recipientTypes = $this->registry->getRecipientTypes();

		if ($filterRecipientTypeClasses !== null) {
			$filterRecipientTypeClasses = array_values(array_filter(array_unique($filterRecipientTypeClasses), fn (string $filterRecipientTypeClass): bool => isset($recipientTypes[$filterRecipientTypeClass])));
			if ($filterRecipientTypeClasses === []) {
				return [];
			}
		}

		$user = $accessContext->currentUser;
		if ($query === '' && $user instanceof IUser) {
			$shareUser = new ShareUser($user->getUID(), null);
			return $this->backend->getRecommendedRecipients($shareUser, $filterRecipientTypeClasses, $forShare?->id, $limit, $offset);
		}

		if ($filterRecipientTypeClasses !== null) {
			$filteredRecipientTypes = [];
			foreach ($filterRecipientTypeClasses as $recipientTypeClass) {
				$recipientType = $recipientTypes[$recipientTypeClass];

				if (!$recipientType instanceof IShareRecipientTypeSearch) {
					throw new RuntimeException('The recipient type is not searchable: ' . $recipientTypeClass);
				}

				$filteredRecipientTypes[] = $recipientType;
			}

			$recipientTypes = $filteredRecipientTypes;
		} else {
			$recipientTypes = array_values(
				array_filter(
					$recipientTypes,
					static fn (IShareRecipientType $recipientType): bool => $recipientType instanceof IShareRecipientTypeSearch,
				)
			);
		}

		$results = array_merge(
			...array_map(
				static fn (IShareRecipientTypeSearch $recipientType): array => $recipientType->searchRecipients($accessContext, $query, $limit, $offset),
				$recipientTypes,
			)
		);

		if ($forShare instanceof Share) {
			// Do not create a new access context with overridden checks, because it could leak the existence of shares and share recipients.
			$recipients = [];
			foreach ($forShare->recipients as $recipient) {
				$recipients[$recipient->class] ??= [];
				$recipients[$recipient->class][$recipient->instance ?? ''] ??= [];
				$recipients[$recipient->class][$recipient->instance ?? ''][$recipient->value] = true;
			}

			$results = array_values(
				array_filter(
					$results,
					static fn (ShareRecipient $recipient): bool => !isset($recipients[$recipient->class][$recipient->instance ?? ''][$recipient->value])
				)
			);
		}

		return $results;
	}

	#[\Override]
	public function generateSecret(): string {
		/** @var non-empty-string $secret */
		$secret = $this->randomizer->getBytesFromString(ISecureRandom::CHAR_ALPHANUMERIC, 32);
		return $secret;
	}

	#[\Override]
	public function getTime(): \DateTimeImmutable {
		return $this->clock->now();
	}

	#[\Override]
	public function isApiEnabled(): bool {
		// TODO: Enable Unified Sharing API by default
		return $this->legacySharingManager->shareApiEnabled() && $this->config->getSystemValueBool('sharing.unified_api_enable');
	}

	#[\Override]
	public function createShare(ShareAccessContext $accessContext): Share {
		if (!($currentUser = $accessContext->currentUser) instanceof IUser) {
			throw new RuntimeException('No user present to create a share');
		}

		$id = $this->snowflakeGenerator->nextId();
		$lastUpdated = $this->getTime();
		$this->backend->createShare($id, new ShareUser($currentUser->getUID(), null), $lastUpdated);

		$share = $this->backend->getShare($accessContext, $id);
		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s" was created by "%s"', [
			'shareId' => $share->id,
			'owner' => $share->owner->userId,
		], 'unified_sharing.share.created');

		return $share;
	}

	#[\Override]
	public function createShareFromRemote(ShareAccessContext $accessContext, ShareUser $owner, array $sources, ShareRecipient $recipient): Share {
		if (!$accessContext->overrideChecks) {
			throw new RuntimeException('Only possible if checks are overridden.');
		}

		if ($owner->instance === null) {
			throw new RuntimeException('The owner of a remote share must be on a remote instance.');
		}

		if ($recipient->instance !== null) {
			throw new RuntimeException('The recipient of a remote share must be local.');
		}

		foreach ($sources as $source) {
			if (!isset($this->registry->getSourceTypes()[$source->class])) {
				throw new RuntimeException('The source type is not registered: ' . $source->class);
			}
		}

		if (($recipientType = $this->registry->getRecipientTypes()[$recipient->class] ?? null) === null) {
			throw new RuntimeException('The recipient type is not registered: ' . $recipient->class);
		}

		if (!$recipientType->validateRecipient($recipient->value)) {
			throw new ShareInvalidException(
				'Invalid recipient: ' . $recipient->value . ' ' . $recipient->class,
				$this->l10n->t('The recipient does not exist.')
			);
		}

		$shareId = $this->snowflakeGenerator->nextId();
		$lastUpdated = $this->getTime();
		$this->backend->createShare($shareId, $owner, $lastUpdated);

		foreach ($sources as $source) {
			$this->backend->addShareSource($shareId, $source);
		}

		$this->backend->addShareRecipient($shareId, new ShareRecipient(
			$recipient->class,
			$recipient->value,
			null,
			$this->generateSecret(),
			$recipient->initiator,
		));

		$this->backend->updateShareState($shareId, ShareState::Active);

		$share = $this->backend->getShare($accessContext, $shareId);
		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s" of "%s" on "%s" was received', [
			'shareId' => $share->id,
			'owner' => $owner->userId,
			'instance' => $owner->instance,
		], 'unified_sharing.share.received');

		return $share;
	}

	#[\Override]
	public function onOwnerDeleted(ShareAccessContext $accessContext, ShareUser $owner): void {
		if (!$accessContext->overrideChecks) {
			throw new RuntimeException('Only possible if checks are overridden.');
		}

		// No need to update the last updated timestamp, because the share will be deleted anyway.

		$ids = $this->backend->onOwnerDeleted($owner);
		if ($ids !== []) {
			$this->eventDispatcher->dispatchTyped(new SharesDeletedEvent($ids));
		}
	}

	#[\Override]
	public function updateShareState(ShareAccessContext $accessContext, Share $share, ShareState $state): Share {
		$this->assertLocalShare($share);

		$time = $this->getTime();
		$this->backend->setLastUpdated([$share->id], $time);

		$this->validateShareEditPermissions($accessContext, $share);

		if ($state === ShareState::Active) {
			$this->assertShareCanBeActive($share);
		}

		$this->backend->updateShareState($share->id, $state);

		$previousState = $share->state;
		$share = new Share(
			$share->id,
			$share->owner,
			$time,
			$state,
			$share->userStatus,
			$share->sources,
			$share->recipients,
			$share->properties,
			$share->permissions,
		);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('State of share "%s" was set to "%s"', [
			'shareId' => $share->id,
			'state' => $state->value,
		], 'unified_sharing.share.state_updated');

		$this->pendingEvents[] = new PostShareStateUpdatedEvent($share, $previousState);

		return $share;
	}

	#[\Override]
	public function updateShareUserStatus(ShareAccessContext $accessContext, Share $share, ShareUserStatus $userStatus): Share {
		if (!($currentUser = $accessContext->currentUser) instanceof IUser) {
			throw new RuntimeException('No user present to update share status for.');
		}

		if ($share->owner->isCurrentUser($accessContext)) {
			throw new ShareInvalidException('Cannot set user status for the owner of the share.', $this->l10n->t('Cannot set user status for the owner of the share.'));
		}

		// We don't update the share last updated value, because the user status is not part of the share itself.

		$this->backend->updateShareUserStatus($share->id, $currentUser->getUID(), $userStatus);

		$share = new Share(
			$share->id,
			$share->owner,
			$share->lastUpdated,
			$share->state,
			$userStatus,
			$share->sources,
			$share->recipients,
			$share->properties,
			$share->permissions,
		);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s" was set to "%s" by recipient "%s"', [
			'shareId' => $share->id,
			'userStatus' => $userStatus->value,
			'user' => $currentUser->getUID(),
		], 'unified_sharing.share.user_status_updated');

		$this->pendingEvents[] = new PostShareUserStatusUpdatedEvent($share, $currentUser->getUID(), $userStatus);

		return $share;
	}

	#[\Override]
	public function addShareSource(ShareAccessContext $accessContext, Share $share, ShareSource $source): Share {
		$this->assertLocalShare($share);

		// only the owner can add sources, otherwise a user could add sources others don't have access to, which would remove their access
		$this->validateShareEditPermissions($accessContext, $share, true);

		if (($sourceType = $this->registry->getSourceTypes()[$source->class] ?? null) === null) {
			throw new RuntimeException('The source type is not registered: ' . $source->class);
		}

		$ownerUser = $this->userManager->get($share->owner->userId);
		if (!$ownerUser instanceof IUser) {
			throw new RuntimeException('Owner does not exist.');
		}

		if (!$sourceType->validateSource($ownerUser, $source->value)) {
			throw new ShareInvalidException('Invalid source: ' . $source->value . ' ' . $source->class, $this->l10n->t('The source does not exist.'));
		}

		$time = $this->getTime();

		$sources = $share->sources;
		$sources[] = $source;
		$share = new Share(
			$share->id,
			$share->owner,
			$time,
			$share->state,
			$share->userStatus,
			$sources,
			$share->recipients,
			$share->properties,
			$share->permissions,
		);

		if (!$accessContext->overrideChecks) {
			$this->validateInteraction($accessContext, $share);
		}

		$this->backend->setLastUpdated([$share->id], $time);

		$this->backend->addShareSource($share->id, $source);

		[$share] = $this->backend->ensureDefaults([$share]);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s": source %s "%s" was added', [
			'shareId' => $share->id,
			'sourceClass' => $source->class,
			'sourceValue' => $source->value,
		], 'unified_sharing.source.added');

		$this->pendingEvents[] = new PostShareSourceAddedEvent($share, $source);

		return $share;
	}

	#[\Override]
	public function addShareSourceFromRemote(ShareAccessContext $accessContext, Share $share, ShareSource $source): Share {
		if (!$accessContext->overrideChecks) {
			throw new RuntimeException('Only possible if checks are overridden.');
		}

		if ($share->owner->instance === null) {
			throw new RuntimeException('Only possible for shares with a remote owner.');
		}

		if (!isset($this->registry->getSourceTypes()[$source->class])) {
			throw new RuntimeException('The source type is not registered: ' . $source->class);
		}

		$time = $this->getTime();
		$this->backend->setLastUpdated([$share->id], $time);

		$this->backend->addShareSource($share->id, $source);

		$sources = $share->sources;
		$sources[] = $source;
		$share = new Share(
			$share->id,
			$share->owner,
			$time,
			$share->state,
			$share->userStatus,
			$sources,
			$share->recipients,
			$share->properties,
			$share->permissions,
		);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s": source %s "%s" was received', [
			'shareId' => $share->id,
			'sourceClass' => $source->class,
			'sourceValue' => $source->value,
		], 'unified_sharing.source.received');

		return $share;
	}

	#[\Override]
	public function removeShareSource(ShareAccessContext $accessContext, Share $share, ShareSource $source): Share {
		$this->assertLocalShare($share);

		// only the owner can remove sources, to mirror the "add source" permissions
		$this->validateShareEditPermissions($accessContext, $share, true);

		$time = $this->getTime();
		$this->backend->setLastUpdated([$share->id], $time);

		$this->backend->removeShareSource($share->id, $source);

		$sources = array_values(array_filter($share->sources, static fn (ShareSource $shareSource): bool => !$shareSource->equals($source)));

		$sourceClasses = array_map(static fn (ShareSource $source): string => $source->class, $sources);
		$recipientClasses = array_map(static fn (ShareRecipient $recipient): string => $recipient->class, $share->recipients);
		$compatiblePropertyClasses = $this->registry->getCompatiblePropertyTypeClasses($sourceClasses, $recipientClasses);
		$compatiblePermissionsClasses = $this->registry->getCompatiblePermissionTypeClasses($sourceClasses);

		$properties = array_intersect_key($share->properties, array_flip($compatiblePropertyClasses));
		$permissions = array_intersect_key($share->permissions, array_flip($compatiblePermissionsClasses));

		$previousState = $share->state;
		$share = new Share(
			$share->id,
			$share->owner,
			$time,
			$share->state,
			$share->userStatus,
			$sources,
			$share->recipients,
			$properties,
			$permissions,
		);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s": source %s "%s" was removed', [
			'shareId' => $share->id,
			'sourceClass' => $source->class,
			'sourceValue' => $source->value,
		], 'unified_sharing.source.removed');

		$this->pendingEvents[] = new PostShareSourceRemovedEvent($share, $source, $previousState);

		return $share;
	}

	#[\Override]
	public function removeShareSourceFromRemote(ShareAccessContext $accessContext, Share $share, ShareSource $source): Share {
		if (!$accessContext->overrideChecks) {
			throw new RuntimeException('Only possible if checks are overridden.');
		}

		if ($share->owner->instance === null) {
			throw new RuntimeException('Only possible for shares with a remote owner.');
		}

		$time = $this->getTime();
		$this->backend->setLastUpdated([$share->id], $time);

		$this->backend->removeShareSource($share->id, $source);

		$sources = array_values(array_filter($share->sources, static fn (ShareSource $shareSource): bool => !$shareSource->equals($source)));
		$share = new Share(
			$share->id,
			$share->owner,
			$time,
			$share->state,
			$share->userStatus,
			$sources,
			$share->recipients,
			$share->properties,
			$share->permissions,
		);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s": source %s "%s" was unshared by the remote owner', [
			'shareId' => $share->id,
			'sourceClass' => $source->class,
			'sourceValue' => $source->value,
		], 'unified_sharing.source.remote_removed');

		return $share;
	}

	#[\Override]
	public function onSourceDeleted(ShareAccessContext $accessContext, ShareSource $source): void {
		if (!$accessContext->overrideChecks) {
			throw new RuntimeException('Only possible if checks are overridden.');
		}

		$timestamp = $this->getTime();

		$updatedIds = $this->backend->onSourceDeleted($source);
		if ($updatedIds === []) {
			return;
		}

		$this->backend->setLastUpdated($updatedIds, $timestamp);

		$this->processShareUpdates(array_map(fn (string $id): Share => $this->backend->getShare($accessContext, $id), $updatedIds));
	}

	#[\Override]
	public function addShareRecipient(ShareAccessContext $accessContext, Share $share, ShareRecipient $recipient): Share {
		$this->assertLocalShare($share);

		if (!($currentUser = $accessContext->currentUser) instanceof IUser) {
			throw new RuntimeException('No current user provided in access context.');
		}

		try {
			$this->validateShareEditPermissions($accessContext, $share);
		} catch (ShareOperationForbiddenException) {
			// Only check that we have reshare permission, because we can't check if we're the initiator for a non-existent recipient that we're about to add.
			$this->validatePermission($accessContext, $share, ReshareSharePermissionType::class);
		}

		if (($recipientType = $this->registry->getRecipientTypes()[$recipient->class] ?? null) === null) {
			throw new RuntimeException('The recipient type is not registered: ' . $recipient->class);
		}

		if (!$recipientType->validateRecipient($recipient->value, $recipient->instance)) {
			if ($recipient->instance !== null) {
				$hint = $this->l10n->t('The recipient is not a valid Federated Cloud ID.');
			} else {
				$hint = $this->l10n->t('The recipient does not exist.');
			}

			throw new ShareInvalidException(
				'Invalid recipient: ' . $recipient->value . ' ' . $recipient->class . ' ' . ($recipient->instance ?? 'local'),
				$hint
			);
		}

		$recipients = $share->recipients;
		$recipients[] = $recipient;
		$validationShare = new Share(
			$share->id,
			$share->owner,
			$share->lastUpdated,
			$share->state,
			$share->userStatus,
			$share->sources,
			$recipients,
			$share->properties,
			$share->permissions,
		);

		if (!$accessContext->overrideChecks) {
			$this->validateInteraction($accessContext, $validationShare);
		}

		$time = $this->getTime();
		$this->backend->setLastUpdated([$share->id], $time);

		if ($recipient->secret === null || !$recipient->initiator instanceof ShareUser) {
			$secret = $recipient->secret ?? $this->generateSecret();
			$initiator = $recipient->initiator ?? new ShareUser($currentUser->getUID(), null);

			$recipient = new ShareRecipient(
				$recipient->class,
				$recipient->value,
				$recipient->instance,
				$secret,
				$initiator,
			);
		}

		$recipientId = $this->backend->addShareRecipient($share->id, $recipient);
		$recipient = new ShareRecipient(
			$recipient->class,
			$recipient->value,
			$recipient->instance,
			$recipient->secret,
			$recipient->initiator,
			$recipient->permissions,
			$recipientId,
		);

		$recipients = $share->recipients;
		$recipients[] = $recipient;
		$share = new Share(
			$share->id,
			$share->owner,
			$time,
			$share->state,
			$share->userStatus,
			$share->sources,
			$recipients,
			$share->properties,
			$share->permissions,
		);

		[$share] = $this->backend->ensureDefaults([$share]);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s": recipient %s "%s" on "%s" was added', [
			'shareId' => $share->id,
			'recipientClass' => $recipient->class,
			'recipientValue' => $recipient->value,
			'instance' => $recipient->instance ?? 'local',
		], 'unified_sharing.recipient.added');

		$this->pendingEvents[] = new PostShareRecipientAddedEvent($share, $recipient);

		return $share;
	}

	#[\Override]
	public function removeShareRecipient(ShareAccessContext $accessContext, Share $share, ShareRecipient $recipient): Share {
		$this->assertLocalShare($share);

		try {
			$this->validateShareEditPermissions($accessContext, $share);
		} catch (ShareOperationForbiddenException) {
			// This does not allow removing own recipients. A user can only reject a share, but not remove it for the recipient.
			$this->validateReshareOperation($accessContext, $share, $recipient);
		}

		$time = $this->getTime();
		$this->backend->setLastUpdated([$share->id], $time);

		$this->backend->removeShareRecipient($share->id, $recipient);

		// $recipient can lack stored ID and secret, so we get it from the share
		$removedRecipient = $recipient;
		foreach ($share->recipients as $shareRecipient) {
			if ($shareRecipient->equals($recipient)) {
				$removedRecipient = $shareRecipient;
				break;
			}
		}
		$recipients = array_values(array_filter($share->recipients, static fn (ShareRecipient $shareRecipient): bool => !$shareRecipient->equals($recipient)));

		$sourceClasses = array_map(static fn (ShareSource $source): string => $source->class, $share->sources);
		$recipientClasses = array_map(static fn (ShareRecipient $recipient): string => $recipient->class, $recipients);
		$compatiblePropertyClasses = $this->registry->getCompatiblePropertyTypeClasses($sourceClasses, $recipientClasses);

		$properties = array_intersect_key($share->properties, array_flip($compatiblePropertyClasses));

		$previousState = $share->state;
		$share = new Share(
			$share->id,
			$share->owner,
			$time,
			$share->state,
			$share->userStatus,
			$share->sources,
			$recipients,
			$properties,
			$share->permissions,
		);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s": recipient %s "%s" on "%s" was removed', [
			'shareId' => $share->id,
			'recipientClass' => $recipient->class,
			'recipientValue' => $recipient->value,
			'instance' => $recipient->instance ?? 'local',
		], 'unified_sharing.recipient.removed');

		$this->pendingEvents[] = new PostShareRecipientRemovedEvent($share, $removedRecipient, $previousState);

		return $share;
	}

	#[\Override]
	public function onRecipientDeleted(ShareAccessContext $accessContext, ShareRecipient $recipient): void {
		if (!$accessContext->overrideChecks) {
			throw new RuntimeException('Only possible if checks are overridden.');
		}

		$timestamp = $this->getTime();

		$updatedIds = $this->backend->onRecipientDeleted($recipient);
		if ($updatedIds === []) {
			return;
		}

		$this->backend->setLastUpdated($updatedIds, $timestamp);

		$this->processShareUpdates(array_map(fn (string $id): Share => $this->backend->getShare($accessContext, $id), $updatedIds));
	}

	#[\Override]
	public function onInitiatorDeleted(ShareAccessContext $accessContext, ShareUser $initiator): void {
		if (!$accessContext->overrideChecks) {
			throw new RuntimeException('Only possible if checks are overridden.');
		}

		$timestamp = $this->getTime();

		$updatedIds = $this->backend->onInitiatorDeleted($initiator);
		if ($updatedIds === []) {
			return;
		}

		$this->backend->setLastUpdated($updatedIds, $timestamp);

		$this->processShareUpdates(array_map(fn (string $id): Share => $this->backend->getShare($accessContext, $id), $updatedIds));
	}

	/**
	 * @psalm-assert-if-true non-empty-string $secret
	 */
	private function validateShareSecret(string $secret): bool {
		return (bool)preg_match('/^[a-z0-9-]{1,32}$/i', $secret);
	}

	#[\Override]
	public function updateShareRecipientSecret(ShareAccessContext $accessContext, Share $share, ShareRecipient $recipient, string $secret): Share {
		$this->assertLocalShare($share);

		try {
			$this->validateShareEditPermissions($accessContext, $share);
		} catch (ShareOperationForbiddenException) {
			$this->validateReshareOperation($accessContext, $share, $recipient);
		}

		if (($recipientType = $this->registry->getRecipientTypes()[$recipient->class] ?? null) === null) {
			throw new RuntimeException('The recipient type is not registered: ' . $recipient->class);
		}

		if (!$recipientType instanceof IShareRecipientTypePublicSecret || !$recipientType->isSecretUpdatable($recipient->value)) {
			throw new ShareOperationForbiddenException();
		}

		if (!$this->validateShareSecret($secret)) {
			throw new ShareInvalidException(
				'Invalid secret: ' . $secret, $this->l10n->t('The value must be alphanumeric, 1 to 32 characters long and may contain dashes.')
			);
		}

		$time = $this->getTime();
		$this->backend->setLastUpdated([$share->id], $time);

		$this->backend->updateShareRecipientSecret($share->id, $recipient, $secret);

		$recipients = $share->recipients;
		foreach ($recipients as &$shareRecipient) {
			if ($shareRecipient->equals($recipient)) {
				$shareRecipient = new ShareRecipient(
					$recipient->class,
					$recipient->value,
					$recipient->instance,
					$secret,
					$shareRecipient->initiator,
					$shareRecipient->permissions,
					$shareRecipient->id,
				);
			}
		}

		$share = new Share(
			$share->id,
			$share->owner,
			$time,
			$share->state,
			$share->userStatus,
			$share->sources,
			$recipients,
			$share->properties,
			$share->permissions,
		);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s": the secret of recipient %s "%s" was changed', [
			'shareId' => $share->id,
			'recipientClass' => $recipient->class,
			'recipientValue' => $recipient->value,
		], 'unified_sharing.recipient_secret.updated');

		return $share;
	}

	#[\Override]
	public function updateShareProperty(ShareAccessContext $accessContext, Share $share, ShareProperty $property): Share {
		$this->assertLocalShare($share);

		$this->validateShareEditPermissions($accessContext, $share);

		if (($propertyType = $this->registry->getPropertyTypes()[$property->class] ?? null) === null) {
			throw new RuntimeException('The property is not registered: ' . $property->class);
		}

		if ($property->value !== null && ($message = $propertyType->validateValue($this->l10nFactory, $share, $property->value)) !== true) {
			throw new ShareInvalidException('Invalid property value: ' . $property->value . ' ' . $property->class, $message);
		}

		$time = $this->getTime();
		$this->backend->setLastUpdated([$share->id], $time);

		$value = $property->value;
		if ($propertyType instanceof ISharePropertyTypeModifyValue) {
			$value = $propertyType->modifyValueOnSave($this->backend->getSharePropertyValue($share->id, $property->class), $value);
		}

		$property = new ShareProperty(
			$property->class,
			$value,
		);

		$this->backend->updateShareProperty($share->id, $property);

		$properties = $share->properties;
		$properties[$property->class] = $property;

		$share = new Share(
			$share->id,
			$share->owner,
			$time,
			$share->state,
			$share->userStatus,
			$share->sources,
			$share->recipients,
			$properties,
			$share->permissions,
		);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s": property %s was changed', [
			'shareId' => $share->id,
			'propertyClass' => $property->class,
		], 'unified_sharing.property.updated');

		return $share;
	}

	#[\Override]
	public function updateSharePermission(ShareAccessContext $accessContext, Share $share, SharePermission $permission): Share {
		$this->assertLocalShare($share);

		$this->validateShareEditPermissions($accessContext, $share);

		if (!isset($this->registry->getPermissionTypes()[$permission->class])) {
			throw new RuntimeException('The permission type is not registered: ' . $permission->class);
		}

		$time = $this->getTime();

		$permissions = $share->permissions;
		$permissions[$permission->class] = $permission;
		$share = new Share(
			$share->id,
			$share->owner,
			$time,
			$share->state,
			$share->userStatus,
			$share->sources,
			$share->recipients,
			$share->properties,
			$permissions,
		);

		if (!$accessContext->overrideChecks) {
			$this->validateInteraction($accessContext, $share);
		}

		$this->backend->setLastUpdated([$share->id], $time);

		$this->backend->updateSharePermission($share->id, $permission);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s": permission %s was %s', [
			'shareId' => $share->id,
			'permissionClass' => $permission->class,
			'enabled' => $permission->enabled ? 'enabled' : 'disabled',
		], 'unified_sharing.permission.updated');

		return $share;
	}

	#[\Override]
	public function updateShareRecipientPermission(ShareAccessContext $accessContext, Share $share, ShareRecipient $recipient, SharePermission $permission): Share {
		$this->assertLocalShare($share);

		$time = $this->getTime();
		$this->backend->setLastUpdated([$share->id], $time);

		try {
			$this->validateShareEditPermissions($accessContext, $share);
		} catch (ShareOperationForbiddenException) {
			$this->validateReshareOperation($accessContext, $share, $recipient);
		}

		if ($permission->enabled) {
			$enabledPermissions = $share->getEffectiveEnabledPermissions($accessContext);
			if (!isset($enabledPermissions[$permission->class])) {
				throw new ShareOperationForbiddenException();
			}
		}

		$this->backend->updateShareRecipientPermission($share->id, $recipient, $permission);

		$recipients = $share->recipients;
		foreach ($recipients as &$shareRecipient) {
			if ($shareRecipient->equals($recipient)) {
				$permissions = $shareRecipient->permissions;
				$permissions[$permission->class] = $permission;

				$shareRecipient = new ShareRecipient(
					$shareRecipient->class,
					$shareRecipient->value,
					$shareRecipient->instance,
					$shareRecipient->secret,
					$shareRecipient->initiator,
					$permissions,
					$shareRecipient->id,
				);

				break;
			}
		}

		$share = new Share(
			$share->id,
			$share->owner,
			$time,
			$share->state,
			$share->userStatus,
			$share->sources,
			$recipients,
			$share->properties,
			$share->permissions,
		);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s": permission %s of recipient %s "%s" was %s', [
			'shareId' => $share->id,
			'permissionClass' => $permission->class,
			'recipientClass' => $recipient->class,
			'recipientValue' => $recipient->value,
			'enabled' => $permission->enabled ? 'enabled' : 'disabled',
		], 'unified_sharing.recipient_permission.updated');

		return $share;
	}

	#[\Override]
	public function selectSharePermissionPreset(ShareAccessContext $accessContext, Share $share, string $permissionPresetClass): Share {
		$this->assertLocalShare($share);

		$this->validateShareEditPermissions($accessContext, $share);

		if (($this->registry->getPermissionPresetCompatiblePermissionTypeClasses()[$permissionPresetClass] ?? null) === null) {
			throw new RuntimeException('The permission preset is not registered: ' . $permissionPresetClass);
		}

		$time = $this->getTime();
		$this->backend->setLastUpdated([$share->id], $time);

		$this->backend->selectSharePermissionPreset($share->id, $permissionPresetClass);

		$sourceClasses = array_map(static fn (ShareSource $source): string => $source->class, $share->sources);
		$allPermissionClasses = $this->registry->getCompatiblePermissionTypeClasses($sourceClasses);
		$permissionPresetCompatiblePermissionTypeClasses = $this->registry->getPermissionPresetCompatiblePermissionTypeClasses()[$permissionPresetClass];
		$presetPermissions = array_combine($allPermissionClasses, array_map(fn (string $class): SharePermission => new SharePermission(
			$class,
			in_array($class, $permissionPresetCompatiblePermissionTypeClasses, true),
		), $allPermissionClasses));

		$share = new Share(
			$share->id,
			$share->owner,
			$time,
			$share->state,
			$share->userStatus,
			$share->sources,
			$share->recipients,
			$share->properties,
			$presetPermissions,
		);

		[$share] = $this->processShareUpdates([$share]);

		$this->audit('Share "%s": permission preset %s was selected', [
			'shareId' => $share->id,
			'presetClass' => $permissionPresetClass,
		], 'unified_sharing.permission_preset.selected');

		return $share;
	}

	#[\Override]
	public function deleteShare(ShareAccessContext $accessContext, Share $share): void {
		// Deleting a remote share is allowed.

		// No need to update the last updated timestamp, because the share will be deleted anyway.

		$this->validateShareEditPermissions($accessContext, $share);

		$this->backend->deleteShare($share->id);

		$this->audit('Share "%s" of "%s" was deleted', [
			'shareId' => $share->id,
			'owner' => $share->owner->userId,
		], 'unified_sharing.share.deleted');

		$this->eventDispatcher->dispatchTyped(new SharesDeletedEvent([$share->id]));
		$this->pendingEvents[] = new PostShareDeletedEvent($share);
	}

	/**
	 * @param array<string, scalar> $params
	 */
	private function audit(string $message, array $params, string $operation): void {
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent($message, $params, false, $operation));
	}

	#[\Override]
	public function getShare(ShareAccessContext $accessContext, string $id): Share {
		return $this->backend->getShare($accessContext, $id);
	}

	#[\Override]
	public function getShareIdByRecipientSecret(string $secret): string {
		return $this->backend->getShareIdByRecipientSecret($secret);
	}

	#[\Override]
	public function dispatchPendingEvents(): void {
		if ($this->dbConnection->inTransaction()) {
			return;
		}

		$events = $this->pendingEvents;
		$this->pendingEvents = [];
		foreach ($events as $event) {
			$this->eventDispatcher->dispatchTyped($event);
		}
	}

	#[\Override]
	public function discardPendingEvents(): void {
		$this->pendingEvents = [];
	}

	#[\Override]
	public function getShares(
		ShareAccessContext $accessContext,
		?string $filterSourceTypeClass,
		?string $filterSourceTypeValue,
		?ShareState $filterState,
		?ShareUserStatus $filterUserStatus,
		?string $lastShareID,
		?int $limit,
	): array {
		return $this->backend->getShares($accessContext, null, $filterSourceTypeClass, $filterSourceTypeValue, $filterState, $filterUserStatus, $lastShareID, $limit);
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof SharesDefaultSetEvent) {
			$shares = $event->getShares();
			$keys = array_keys($shares);
			$shares = $this->processShareUpdates(array_values($shares));
			$event->setShares(array_combine($keys, $shares));
		}

		if ($event instanceof BeforeUserDeletedEvent) {
			$shareUser = new ShareUser($event->getUser()->getUID(), null);

			try {
				$this->dbConnection->beginTransaction();
				$this->onOwnerDeleted(new ShareAccessContext(overrideChecks: true), $shareUser);
				$this->onInitiatorDeleted(new ShareAccessContext(overrideChecks: true), $shareUser);
				$this->dbConnection->commit();
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				throw $exception;
			}
		}
	}

	/**
	 * @throws ShareOperationForbiddenException
	 */
	private function validateShareEditPermissions(ShareAccessContext $accessContext, Share $share, bool $onlyOwner = false): void {
		if ($accessContext->overrideChecks) {
			return;
		}

		if ($share->owner->instance !== null || !$accessContext->currentUser instanceof IUser) {
			throw new ShareOperationForbiddenException();
		}

		if ($share->owner->userId === $accessContext->currentUser->getUID()) {
			return;
		}

		if ($onlyOwner) {
			throw new ShareOperationForbiddenException();
		}

		foreach ($share->sources as $source) {
			$sourceType = $this->registry->getSourceTypes()[$source->class] ?? null;
			if (!$sourceType) {
				throw new ShareOperationForbiddenException();
			}

			if (!$sourceType->userHasDirectSharingAccessToSource($accessContext->currentUser, $source->value)) {
				throw new ShareOperationForbiddenException();
			}
		}
	}

	/**
	 * @param class-string<ISharePermissionType> $permissionTypeClass
	 * @throws ShareOperationForbiddenException
	 */
	private function validatePermission(ShareAccessContext $accessContext, Share $share, string $permissionTypeClass): void {
		if (!isset($share->getEffectiveEnabledPermissions($accessContext)[$permissionTypeClass])) {
			throw new ShareOperationForbiddenException();
		}
	}

	/**
	 * @throws ShareOperationForbiddenException
	 */
	private function validateReshareOperation(ShareAccessContext $accessContext, Share $share, ShareRecipient $recipient): void {
		$this->validatePermission($accessContext, $share, ReshareSharePermissionType::class);

		foreach ($share->recipients as $shareRecipient) {
			if (
				$recipient->class === $shareRecipient->class
				&& $recipient->value === $shareRecipient->value
				&& $recipient->instance === $shareRecipient->instance
				&& $shareRecipient->initiator !== null
				&& $shareRecipient->initiator->isCurrentUser($accessContext)) {
				return;
			}
		}

		// We're only allowed to remove or update recipients, if we're the initiator.
		throw new ShareOperationForbiddenException();
	}

	/**
	 * @throws ShareInvalidException
	 */
	private function validateInteraction(ShareAccessContext $accessContext, Share $share): void {
		$action = new ShareAction(
			null, array_values(array_map(static fn (SharePermission $permission): string => $permission->class, $share->getEffectiveEnabledPermissions($accessContext)))
		);

		if ($share->owner->instance !== null) {
			throw new ShareOperationForbiddenException();
		}

		$ownerUser = $this->userManager->get($share->owner->userId);
		if (!$ownerUser instanceof IUser) {
			throw new RuntimeException('Owner does not exist.');
		}

		$usersToCheck = [$ownerUser];

		if ($accessContext->currentUser instanceof IUser && !$share->owner->isCurrentUser($accessContext)) {
			$usersToCheck[] = $accessContext->currentUser;
		}

		$recipientTypes = $this->registry->getRecipientTypes();
		$sourceTypes = $this->registry->getSourceTypes();

		$receivers = [];
		foreach ($share->recipients as $recipient) {
			if (($recipientType = $recipientTypes[$recipient->class] ?? null) === null) {
				throw new RuntimeException('The recipient type is not registered: ' . $recipient->class);
			}

			if (!$recipientType->validateRecipient($recipient->value, $recipient->instance)) {
				continue;
			}

			$receivers[] = $recipientType->getRecipientInteractionReceiver($recipient->value, $recipient->instance);
		}

		foreach ($usersToCheck as $userToCheck) {
			$resources = [];
			foreach ($share->sources as $source) {
				if (($sourceType = $sourceTypes[$source->class] ?? null) === null) {
					throw new RuntimeException('The source type is not registered: ' . $source->class);
				}

				if (!$sourceType->validateSource($ownerUser, $source->value)) {
					continue;
				}

				$resources[] = $sourceType->getSourceInteractionResource($userToCheck, $source->value);
			}

			$event = new RestrictInteractionEvent($userToCheck->getUID(), $userToCheck, $resources, $action, $receivers);
			$isRestricted = $event->isInteractionRestricted();
			if ($isRestricted !== false) {
				throw new ShareInvalidException('Share interaction restricted.', $isRestricted);
			}
		}
	}

	/**
	 * @throws ShareInvalidException
	 */
	private function assertShareCanBeActive(Share $share): void {
		if ($share->sources === []) {
			throw new ShareInvalidException('No source set.', $this->l10n->t('You need to add at least one source to make the share available.'));
		}

		if ($share->recipients === []) {
			throw new ShareInvalidException('No recipient set.', $this->l10n->t('You need to add at least one recipient to make the share available.'));
		}

		if ($share->getEffectiveEnabledPermissions(new ShareAccessContext(overrideChecks: true)) === []) {
			throw new ShareInvalidException('No permission given.', $this->l10n->t('You need to allow at least one permission to make the share available.'));
		}

		$propertyTypes = $this->registry->getPropertyTypes();
		foreach ($share->properties as $propertyTypeClass => $property) {
			$propertyType = $propertyTypes[$propertyTypeClass];
			if ($property->value === null && $propertyType->isRequired($share)) {
				throw new ShareInvalidException(
					'Missing value for required property: ' . $propertyTypeClass,
					$this->l10n->t('You need to set a value for the %s', [$propertyType->getDisplayName($this->l10nFactory)])
				);
			}
		}
	}

	/**
	 * @param non-empty-list<Share> $shares
	 * @return non-empty-list<Share>
	 */
	private function processShareUpdates(array $shares): array {
		foreach ($shares as &$share) {
			// The state of remote shares is controlled by the owner's instance
			if ($share->state === ShareState::Active && $share->owner->instance === null) {
				try {
					$this->assertShareCanBeActive($share);
				} catch (ShareInvalidException) {
					$time = $this->getTime();
					$this->backend->setLastUpdated([$share->id], $time);

					$this->backend->updateShareState($share->id, ShareState::Draft);

					$share = new Share(
						$share->id,
						$share->owner,
						$time,
						ShareState::Draft,
						$share->userStatus,
						$share->sources,
						$share->recipients,
						$share->properties,
						$share->permissions,
					);
				}
			}
		}

		$this->eventDispatcher->dispatchTyped(new SharesUpdatedEvent(array_map(static fn (Share $share): string => $share->id, $shares)));

		return $shares;
	}

	/**
	 * @return numeric-string
	 */
	public static function timeToMs(\DateTimeImmutable $time): string {
		$micros = method_exists($time, 'getMicrosecond') ? (float)$time->getMicrosecond() : (float)$time->format('u');

		$time = (string)floor((float)$time->getTimestamp() * 1000.0 + $micros / 1000.0);
		if ((float)$time > 0) {
			return $time;
		}

		throw new \RuntimeException('invalid date-time');
	}

	private function assertLocalShare(Share $share): void {
		if ($share->owner->instance !== null) {
			throw new RuntimeException('The SharingManager can only modify local shares.');
		}
	}
}
