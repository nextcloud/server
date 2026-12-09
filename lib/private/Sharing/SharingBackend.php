<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OC\Sharing;

use Exception;
use NCU\Sharing\Event\SharesDefaultSetEvent;
use NCU\Sharing\Exception\ShareInvalidException;
use NCU\Sharing\Exception\ShareNotFoundException;
use NCU\Sharing\ISharingBackend;
use NCU\Sharing\ISharingRegistry;
use NCU\Sharing\Permission\ISharePermissionType;
use NCU\Sharing\Permission\SharePermission;
use NCU\Sharing\Property\ISharePropertyType;
use NCU\Sharing\Property\ISharePropertyTypeFilter;
use NCU\Sharing\Property\ISharePropertyTypeModifyValue;
use NCU\Sharing\Property\ShareProperty;
use NCU\Sharing\Recipient\IShareRecipientType;
use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\Share;
use NCU\Sharing\ShareAccessContext;
use NCU\Sharing\ShareState;
use NCU\Sharing\ShareUser;
use NCU\Sharing\ShareUserStatus;
use NCU\Sharing\Source\IShareSourceMetadata;
use NCU\Sharing\Source\IShareSourceType;
use NCU\Sharing\Source\ShareSource;
use OC\Core\Sharing\Recipient\EmailShareRecipientType;
use OC\Core\Sharing\Recipient\TokenShareRecipientType;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Snowflake\ISnowflakeGenerator;
use Psr\Clock\ClockInterface;
use RuntimeException;

/**
 * @psalm-import-type SharingShare from Share
 */
final readonly class SharingBackend implements ISharingBackend {
	private IL10N $l10n;

	public function __construct(
		IFactory $factory,
		private IDBConnection $connection,
		private IUserManager $userManager,
		private IAppConfig $appConfig,
		private ISharingRegistry $registry,
		private IEventDispatcher $eventDispatcher,
		private ClassMapper $classMapper,
		private InstanceMapper $instanceMapper,
		private ClockInterface $clock,
		private ISnowflakeGenerator $snowflakeGenerator,
	) {
		$this->l10n = $factory->get('sharing');
	}

	#[\Override]
	public function createShare(string $id, ShareUser $owner, \DateTimeImmutable $lastUpdated): void {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$qb
			->insert('sharing_share')
			->values([
				'id' => $qb->createNamedParameter($id),
				'owner_user_id' => $qb->createNamedParameter($owner->userId),
				'owner_instance_id' => $qb->createNamedParameter($this->instanceMapper->getInstanceId($owner->instance), IQueryBuilder::PARAM_INT),
				'last_updated' => $qb->createNamedParameter(SharingManager::timeToMs($lastUpdated)),
				'state_id' => $qb->createNamedParameter(ShareState::Draft->encode(), IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	#[\Override]
	public function onOwnerDeleted(ShareUser $owner): array {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$qb
			->selectDistinct('id')
			->from('sharing_share')
			->where($qb->expr()->eq('owner_user_id', $qb->createNamedParameter($owner->userId)))
			->andWhere($this->isNullOrEqual($qb, 'owner_instance_id', $this->instanceMapper->getInstanceId($owner->instance)));

		$result = $qb->executeQuery();

		/** @var list<string|int> $ids */
		$ids = $result->fetchFirstColumn();
		if ($ids === []) {
			return [];
		}

		$ids = array_map(static fn (string|int $id): string => (string)$id, $ids);

		foreach (array_chunk($ids, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->connection->getQueryBuilder();
			$qb
				->delete('sharing_share')
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
				->executeStatement();
		}

		return $ids;
	}

	#[\Override]
	public function updateShareState(string $id, ShareState $state): void {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$rowCount = $qb
			->update('sharing_share')
			->set('state_id', $qb->createNamedParameter($state->encode(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->executeStatement();
		if ($rowCount === 0) {
			throw new ShareNotFoundException();
		}
	}

	#[\Override]
	public function updateShareUserStatus(string $id, string $userId, ShareUserStatus $userStatus): void {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$rowCount = $qb
			->update('sharing_share_user_status')
			->set('status_id', $qb->createNamedParameter($userStatus->encode(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('share_id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		if ($rowCount === 0) {
			$qb = $this->connection->getQueryBuilder();
			$qb
				->insert('sharing_share_user_status')
				->values([
					'share_id' => $qb->createNamedParameter($id),
					'user_id' => $qb->createNamedParameter($userId),
					'status_id' => $qb->createNamedParameter($userStatus->encode(), IQueryBuilder::PARAM_INT),
				])
				->executeStatement();
		}
	}

	#[\Override]
	public function addShareSource(string $id, ShareSource $source): void {
		$this->assertInTransaction();

		try {
			$qb = $this->connection->getQueryBuilder();
			$qb
				->insert('sharing_share_sources')
				->values([
					'share_id' => $qb->createNamedParameter($id),
					'source_class_id' => $qb->createNamedParameter($this->classMapper->getClassId($source->class), IQueryBuilder::PARAM_INT),
					'source_value' => $qb->createNamedParameter($source->value),
				])
				->executeStatement();
		} catch (Exception $exception) {
			if ($exception instanceof \OCP\DB\Exception && $exception->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new ShareInvalidException(
					'Tried to add share source that already exists: ' . $source->class . ' ' . $source->value,
					$this->l10n->t('The share already contains the source.'), previous: $exception
				);
			}

			throw $exception;
		}
	}

	#[\Override]
	public function removeShareSource(string $id, ShareSource $source): void {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$rowCount = $qb
			->delete('sharing_share_sources')
			->where($qb->expr()->eq('share_id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('source_class_id', $qb->createNamedParameter($this->classMapper->getClassId($source->class), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('source_value', $qb->createNamedParameter($source->value)))
			->executeStatement();
		if ($rowCount === 0) {
			throw new ShareNotFoundException();
		}
	}

	#[\Override]
	public function onSourceDeleted(ShareSource $source): array {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$result = $qb
			->selectDistinct('share_id')
			->from('sharing_share_sources')
			->where($qb->expr()->eq('source_class_id', $qb->createNamedParameter($this->classMapper->getClassId($source->class), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('source_value', $qb->createNamedParameter($source->value)))
			->executeQuery();

		/** @var list<string|int> $ids */
		$ids = $result->fetchFirstColumn();
		if ($ids === []) {
			return [];
		}

		$ids = array_map(static fn (string|int $id): string => (string)$id, $ids);

		$qb = $this->connection->getQueryBuilder();
		$qb
			->delete('sharing_share_sources')
			->where($qb->expr()->eq('source_class_id', $qb->createNamedParameter($this->classMapper->getClassId($source->class), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('source_value', $qb->createNamedParameter($source->value)))
			->executeStatement();

		return $ids;
	}

	#[\Override]
	public function addShareRecipient(string $id, ShareRecipient $recipient): void {
		$this->assertInTransaction();

		if ($recipient->secret === null) {
			throw new RuntimeException('The secret must not be null.');
		}

		if (!$recipient->initiator instanceof ShareUser) {
			throw new RuntimeException('The initiator must not be null.');
		}

		try {
			$qb = $this->connection->getQueryBuilder();

			$values = [
				'id' => $qb->createNamedParameter($this->snowflakeGenerator->nextId()),
				'share_id' => $qb->createNamedParameter($id),
				'recipient_class_id' => $qb->createNamedParameter($this->classMapper->getClassId($recipient->class), IQueryBuilder::PARAM_INT),
				'recipient_value' => $qb->createNamedParameter($recipient->value),
				'recipient_instance_id' => $qb->createNamedParameter($this->instanceMapper->getInstanceId($recipient->instance), IQueryBuilder::PARAM_INT),
				'recipient_secret' => $qb->createNamedParameter($recipient->secret),
				'initiator_user_id' => $qb->createNamedParameter($recipient->initiator->userId),
				'initiator_instance_id' => $qb->createNamedParameter($this->instanceMapper->getInstanceId($recipient->initiator->instance), IQueryBuilder::PARAM_INT),
			];

			$qb
				->insert('sharing_share_recipients')
				->values($values)
				->executeStatement();
		} catch (Exception $exception) {
			if ($exception instanceof \OCP\DB\Exception && $exception->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new ShareInvalidException(
					'Tried to add share recipient that already exists: ' . $recipient->class . ' ' . $recipient->value . ' ' . ($recipient->instance ?? 'local'),
					$this->l10n->t('The share already contains the recipient.'), previous: $exception
				);
			}

			throw $exception;
		}
	}

	#[\Override]
	public function removeShareRecipient(string $id, ShareRecipient $recipient): void {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$rowCount = $qb
			->delete('sharing_share_recipients')
			->where($qb->expr()->eq('share_id', $qb->createNamedParameter($id)))
			->andWhere(
				$qb->expr()->eq('recipient_class_id', $qb->createNamedParameter($this->classMapper->getClassId($recipient->class), IQueryBuilder::PARAM_INT))
			)
			->andWhere($qb->expr()->eq('recipient_value', $qb->createNamedParameter($recipient->value)))
			->andWhere($this->isNullOrEqual($qb, 'recipient_instance_id', $this->instanceMapper->getInstanceId($recipient->instance)))
			->executeStatement();
		if ($rowCount === 0) {
			throw new ShareNotFoundException();
		}
	}

	#[\Override]
	public function onRecipientDeleted(ShareRecipient $recipient): array {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$result = $qb
			->selectDistinct('share_id')
			->from('sharing_share_recipients')
			->where(
				$qb->expr()->eq('recipient_class_id', $qb->createNamedParameter($this->classMapper->getClassId($recipient->class), IQueryBuilder::PARAM_INT))
			)
			->andWhere($qb->expr()->eq('recipient_value', $qb->createNamedParameter($recipient->value)))
			->andWhere($this->isNullOrEqual($qb, 'recipient_instance_id', $this->instanceMapper->getInstanceId($recipient->instance)))
			->executeQuery();

		/** @var list<string|int> $ids */
		$ids = $result->fetchFirstColumn();
		if ($ids === []) {
			return [];
		}

		$ids = array_map(static fn (string|int $id): string => (string)$id, $ids);

		$qb = $this->connection->getQueryBuilder();
		$qb
			->delete('sharing_share_recipients')
			->where(
				$qb->expr()->eq('recipient_class_id', $qb->createNamedParameter($this->classMapper->getClassId($recipient->class), IQueryBuilder::PARAM_INT))
			)
			->andWhere($qb->expr()->eq('recipient_value', $qb->createNamedParameter($recipient->value)))
			->andWhere($this->isNullOrEqual($qb, 'recipient_instance_id', $this->instanceMapper->getInstanceId($recipient->instance)))
			->executeStatement();

		return $ids;
	}

	#[\Override]
	public function onInitiatorDeleted(ShareUser $initiator): array {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$qb
			->selectDistinct('share_id')
			->from('sharing_share_recipients')
			->where($qb->expr()->eq('initiator_user_id', $qb->createNamedParameter($initiator->userId)))
			->andWhere($this->isNullOrEqual($qb, 'initiator_instance_id', $this->instanceMapper->getInstanceId($initiator->instance)));

		$result = $qb->executeQuery();

		/** @var list<string|int> $ids */
		$ids = $result->fetchFirstColumn();
		if ($ids === []) {
			return [];
		}

		$ids = array_map(static fn (string|int $id): string => (string)$id, $ids);

		foreach ($ids as $id) {
			$owner = $this->getShareOwner($id);

			$qb = $this->connection->getQueryBuilder();
			$qb
				->update('sharing_share_recipients')
				->set('initiator_user_id', $qb->createNamedParameter($owner->userId))
				->set('initiator_instance_id', $qb->createNamedParameter($this->instanceMapper->getInstanceId($owner->instance), IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('share_id', $qb->createNamedParameter($id)))
				->andWhere($qb->expr()->eq('initiator_user_id', $qb->createNamedParameter($initiator->userId)))
				->andWhere($this->isNullOrEqual($qb, 'initiator_instance_id', $this->instanceMapper->getInstanceId($initiator->instance)));

			$qb->executeStatement();
		}

		return $ids;
	}

	#[\Override]
	public function updateShareRecipientSecret(string $id, ShareRecipient $recipient, string $secret): void {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$rowCount = $qb
			->update('sharing_share_recipients')
			->set('recipient_secret', $qb->createNamedParameter($secret))
			->where($qb->expr()->eq('share_id', $qb->createNamedParameter($id)))
			->andWhere(
				$qb->expr()->eq('recipient_class_id', $qb->createNamedParameter($this->classMapper->getClassId($recipient->class), IQueryBuilder::PARAM_INT))
			)
			->andWhere($qb->expr()->eq('recipient_value', $qb->createNamedParameter($recipient->value)))
			->andWhere($this->isNullOrEqual($qb, 'recipient_instance_id', $this->instanceMapper->getInstanceId($recipient->instance)))
			->executeStatement();
		if ($rowCount === 0) {
			throw new ShareNotFoundException();
		}
	}

	#[\Override]
	public function updateShareProperty(string $id, ShareProperty $property): ?string {
		$this->assertInTransaction();

		$value = $property->value;

		$propertyType = $this->registry->getPropertyTypes()[$property->class];

		if ($propertyType instanceof ISharePropertyTypeModifyValue) {
			$qb = $this->connection->getQueryBuilder();
			$qb
				->select('sp.property_value')
				->from('sharing_share_properties', 'sp')
				->where($qb->expr()->eq('sp.share_id', $qb->createNamedParameter($id)))
				->andWhere(
					$qb->expr()->eq(
						'sp.property_class_id', $qb->createNamedParameter($this->classMapper->getClassId($property->class), IQueryBuilder::PARAM_INT)
					)
				);

			/** @var string|false $oldValue */
			$oldValue = $qb->executeQuery()->fetchOne();
			if ($oldValue === false) {
				$oldValue = null;
			}

			$value = $propertyType->modifyValueOnSave($oldValue, $property->value);
		}

		$qb = $this->connection->getQueryBuilder();
		$rowCount = $qb
			->update('sharing_share_properties')
			->set('property_value', $qb->createNamedParameter($value))
			->where($qb->expr()->eq('share_id', $qb->createNamedParameter($id)))
			->andWhere(
				$qb->expr()->eq('property_class_id', $qb->createNamedParameter($this->classMapper->getClassId($property->class), IQueryBuilder::PARAM_INT))
			)
			->executeStatement();
		if ($rowCount === 0) {
			$qb = $this->connection->getQueryBuilder();
			$qb
				->insert('sharing_share_properties')
				->values([
					'share_id' => $qb->createNamedParameter($id),
					'property_class_id' => $qb->createNamedParameter($this->classMapper->getClassId($property->class), IQueryBuilder::PARAM_INT),
					'property_value' => $qb->createNamedParameter($value),
				])
				->executeStatement();
		}

		return $value;
	}

	#[\Override]
	public function updateSharePermission(string $id, SharePermission $permission): void {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$rowCount = $qb
			->update('sharing_share_permissions')
			->set('permission_enabled', $qb->createNamedParameter($permission->enabled, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('share_id', $qb->createNamedParameter($id)))
			->andWhere(
				$qb->expr()->eq('permission_class_id', $qb->createNamedParameter($this->classMapper->getClassId($permission->class), IQueryBuilder::PARAM_INT))
			)
			->executeStatement();
		if ($rowCount === 0) {
			$qb = $this->connection->getQueryBuilder();
			$qb
				->insert('sharing_share_permissions')
				->values([
					'share_id' => $qb->createNamedParameter($id),
					'permission_class_id' => $qb->createNamedParameter($this->classMapper->getClassId($permission->class), IQueryBuilder::PARAM_INT),
					'permission_enabled' => $qb->createNamedParameter($permission->enabled, IQueryBuilder::PARAM_BOOL),
				])
				->executeStatement();
		}
	}

	#[\Override]
	public function updateShareRecipientPermission(string $id, ShareRecipient $recipient, SharePermission $permission): void {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$result = $qb
			->select('id')
			->from('sharing_share_recipients')
			->where($qb->expr()->eq('share_id', $qb->createNamedParameter($id)))
			->andWhere(
				$qb->expr()->eq('recipient_class_id', $qb->createNamedParameter($this->classMapper->getClassId($recipient->class), IQueryBuilder::PARAM_INT))
			)
			->andWhere($qb->expr()->eq('recipient_value', $qb->createNamedParameter($recipient->value)))
			->andWhere($this->isNullOrEqual($qb, 'recipient_instance_id', $this->instanceMapper->getInstanceId($recipient->instance)))
			->executeQuery();

		/** @var int|string|false $recipientId */
		$recipientId = $result->fetchOne();
		if ($recipientId === false) {
			throw new ShareNotFoundException();
		}

		$qb = $this->connection->getQueryBuilder();
		$rowCount = $qb
			->update('sharing_share_recipient_permissions')
			->set('permission_enabled', $qb->createNamedParameter($permission->enabled, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('recipient_id', $qb->createNamedParameter((string)$recipientId, IQueryBuilder::PARAM_STR)))
			->andWhere(
				$qb->expr()->eq('permission_class_id', $qb->createNamedParameter($this->classMapper->getClassId($permission->class), IQueryBuilder::PARAM_INT))
			)
			->executeStatement();
		if ($rowCount === 0) {
			$qb = $this->connection->getQueryBuilder();
			$qb
				->insert('sharing_share_recipient_permissions')
				->values([
					'recipient_id' => $qb->createNamedParameter((string)$recipientId, IQueryBuilder::PARAM_STR),
					'permission_class_id' => $qb->createNamedParameter($this->classMapper->getClassId($permission->class), IQueryBuilder::PARAM_INT),
					'permission_enabled' => $qb->createNamedParameter($permission->enabled, IQueryBuilder::PARAM_BOOL),
				])
				->executeStatement();
		}
	}

	#[\Override]
	public function selectSharePermissionPreset(string $id, string $permissionPresetClass): void {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$qb
			->update('sharing_share_permissions')
			->set('permission_enabled', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('share_id', $qb->createNamedParameter($id)))
			->executeStatement();

		$permissionPresetCompatiblePermissionTypeClasses = $this->registry->getPermissionPresetCompatiblePermissionTypeClasses()[$permissionPresetClass];
		foreach (array_chunk($permissionPresetCompatiblePermissionTypeClasses, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$chunkIds = array_map($this->classMapper->getClassId(...), $chunk);
			// Some permissions might not be compatible with the share, just ignore it and update the ones that are present.
			$qb = $this->connection->getQueryBuilder();
			$qb
				->update('sharing_share_permissions')
				->set('permission_enabled', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
				->where($qb->expr()->eq('share_id', $qb->createNamedParameter($id)))
				->andWhere($qb->expr()->in('permission_class_id', $qb->createNamedParameter($chunkIds, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}

		// We don't check if at least one permission is enabled and otherwise change the share state to draft, because we know every preset has at least one permission belonging to it.
	}

	#[\Override]
	public function deleteShare(string $id): void {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$rowCount = $qb
			->delete('sharing_share')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->executeStatement();
		if ($rowCount === 0) {
			throw new ShareNotFoundException();
		}

		// The other tables are cleared by their foreign key constraints and on delete cascade.
	}

	#[\Override]
	public function getShare(ShareAccessContext $accessContext, string $id): Share {
		$this->assertInTransaction();

		$shares = $this->list($accessContext, $id, null, null, null, null, null, null);
		if (count($shares) !== 1) {
			throw new ShareNotFoundException();
		}

		return $shares[0];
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
		$this->assertInTransaction();

		return $this->list($accessContext, null, $filterSourceTypeClass, $filterSourceTypeValue, $filterState, $filterUserStatus, $lastShareID, $limit);
	}

	#[\Override]
	public function hasShare(string $id): bool {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();

		$result = $qb
			->select('id')
			->from('sharing_share')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->executeQuery();

		return $result->fetchOne() !== false;
	}

	#[\Override]
	public function getShareOwner(string $id): ShareUser {
		$this->assertInTransaction();

		$qb = $this->connection->getQueryBuilder();
		$qb
			->select('owner_user_id', 'owner_instance_id')
			->from('sharing_share')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));

		/** @var array{owner_user_id: non-empty-string, owner_instance_id: int|string|null}|false $row */
		$row = $qb->executeQuery()->fetchAssociative();
		if ($row === false) {
			throw new ShareNotFoundException();
		}

		return new ShareUser(
			$row['owner_user_id'],
			$this->instanceMapper->getInstanceUrl($row['owner_instance_id']),
		);
	}

	/**
	 * @param non-empty-list<string> $ids
	 */
	#[\Override]
	public function setLastUpdated(array $ids, \DateTimeImmutable $lastUpdated): void {
		$this->assertInTransaction();

		foreach (array_chunk($ids, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->connection->getQueryBuilder();

			$rowCount = $qb
				->update('sharing_share')
				->set('last_updated', $qb->createNamedParameter(SharingManager::timeToMs($lastUpdated)))
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
				->executeStatement();
			if ($rowCount !== count($chunk)) {
				throw new ShareNotFoundException();
			}
		}
	}

	/**
	 * Whether recipients of the given kind are hidden when the account that owns the
	 * share or added the recipient is disabled.
	 * Public, mail and federated recipients are external, any other recipient is internal.
	 */
	private function hideDisabledUserShares(bool $external): bool {
		return $this->appConfig->getValueBool(
			'files_sharing',
			$external ? 'hide_disabled_user_external_shares' : 'hide_disabled_user_shares',
			true,
		);
	}

	/**
	 * @param class-string<IShareRecipientType> $class
	 */
	private function isExternalRecipient(string $class, ?string $instance): bool {
		return $instance !== null
			|| $class === TokenShareRecipientType::class
			|| $class === EmailShareRecipientType::class;
	}

	// TODO: Split up the method

	/**
	 * @param ?class-string<IShareSourceType> $filterSourceTypeClass
	 * @param ?non-empty-string $filterSourceTypeValue
	 * @return list<Share>
	 */
	private function list(
		ShareAccessContext $accessContext,
		?string $filterShareID,
		?string $filterSourceTypeClass,
		?string $filterSourceTypeValue,
		?ShareState $filterState,
		?ShareUserStatus $filterUserStatus,
		?string $lastShareID,
		?int $limit,
	): array {
		if ($filterSourceTypeClass) {
			$filterSourceType = $this->registry->getSourceTypes()[$filterSourceTypeClass] ?? null;
			if ($filterSourceType === null) {
				throw new RuntimeException('The source type is not registered: ' . $filterSourceTypeClass);
			}
		} else {
			$filterSourceType = null;
		}

		/** @var array<class-string<IShareRecipientType>, list<string>> $recipientTypeValues */
		$recipientTypeValues = [];

		/** @var list<IQueryBuilder> $queries */
		$queries = [];
		if ($accessContext->overrideChecks) {
			$queries[] = $this->connection->getQueryBuilder();
		} else {
			if ($accessContext->currentUser instanceof IUser) {
				$qb = $this->connection->getQueryBuilder();
				// if we're filtering by source or id, we need to also check for non-owned shares
				if ($filterSourceTypeValue === null && $filterShareID === null) {
					$qb->where($qb->expr()->eq('s.owner_user_id', $qb->createNamedParameter($accessContext->currentUser->getUID())));
				}

				$queries[] = $qb;
			}

			foreach ($this->registry->getRecipientTypes() as $recipientType) {
				$recipientValues = $recipientType->getRecipients($accessContext->currentUser, $accessContext->arguments[$recipientType::class] ?? null);
				if ($recipientValues !== []) {
					$recipientTypeValues[$recipientType::class] = $recipientValues;
				}
			}

			// Do not add a query if no recipients matched, otherwise all shares will be returned.
			// If the user has "direct" access, we already get all the shares, so no need to run an extra query for recipients
			if ($recipientTypeValues !== []) {
				$qb = $this->connection->getQueryBuilder();
				$qb->innerJoin(
					's', 'sharing_share_recipients', 'sr', $qb->expr()->andX(
						$qb->expr()->eq('s.state_id', $qb->createNamedParameter(ShareState::Active->encode())),
						$qb->expr()->eq('s.id', 'sr.share_id'),
					)
				);

				foreach ($recipientTypeValues as $recipientTypeClass => $recipientValues) {
					$qb->orWhere(
						$qb->expr()->andX(
							$qb->expr()->eq(
								'sr.recipient_class_id',
								$qb->createNamedParameter($this->classMapper->getClassId($recipientTypeClass), IQueryBuilder::PARAM_INT)
							),
							// TODO: Add chunking
							$qb->expr()->in('sr.recipient_value', $qb->createNamedParameter($recipientValues, IQueryBuilder::PARAM_STR_ARRAY)),
							$qb->expr()->isNull('sr.recipient_instance_id'),
						)
					);
				}

				$queries[] = $qb;
			}

			if ($filterShareID !== null && $accessContext->secret !== null) {
				$qb = $this->connection->getQueryBuilder();
				$qb->innerJoin(
					's', 'sharing_share_recipients', 'sr', $qb->expr()->andX(
						$qb->expr()->eq('s.state_id', $qb->createNamedParameter(ShareState::Active->encode())),
						$qb->expr()->eq('s.id', 'sr.share_id'),
						$qb->expr()->eq('sr.recipient_secret', $qb->createNamedParameter($accessContext->secret)),
					)
				);

				$queries[] = $qb;
			}
		}

		// Whether internal and external recipients are hidden when their share owner or initiator is disabled
		$hideInternal = $this->hideDisabledUserShares(false);
		$hideExternal = $this->hideDisabledUserShares(true);
		// Shares of a disabled owner that are only partly hidden, their recipients are filtered one by one
		/** @var array<array-key, true> $disabledOwnerShareIds */
		$disabledOwnerShareIds = [];

		// The key type is array-key, because PHP will automatically cast the value. We can't type it as integer though, because we need to also support 32 bit systems and there the autocasting doesn't happen, if the value is too large.
		/** @var array<array-key, array{id: non-empty-string, owner: ShareUser, last_updated: numeric-string, state: ShareState, user_status: ShareUserStatus, sources: list<ShareSource>, recipients: array<array-key, ShareRecipient>, properties: array<class-string<ISharePropertyType>, ShareProperty>, permissions: array<class-string<ISharePermissionType>, SharePermission>}> $shares */
		$shares = [];
		foreach ($queries as $qb) {
			$qb
				->select(
					's.id',
					's.owner_user_id',
					's.owner_instance_id',
					's.last_updated',
					's.state_id',
				)
				->from('sharing_share', 's')
				->orderBy('s.id', 'ASC');

			if ($filterShareID !== null) {
				$qb->andWhere($qb->expr()->eq('s.id', $qb->createNamedParameter($filterShareID)));
			}

			if ($filterSourceType !== null && $filterSourceTypeClass !== null) {
				$sourceTypeFilters = [
					$qb->expr()->eq('s.id', 'ss.share_id'),
					$qb->expr()->eq(
						'ss.source_class_id', $qb->createNamedParameter($this->classMapper->getClassId($filterSourceTypeClass), IQueryBuilder::PARAM_INT)
					),
				];

				if ($filterSourceTypeValue !== null) {
					$sourceTypeFilters[] = $qb->expr()->eq('ss.source_value', $qb->createNamedParameter($filterSourceTypeValue));
				}

				$qb->innerJoin('s', 'sharing_share_sources', 'ss', $qb->expr()->andX(...$sourceTypeFilters));
			}

			if ($filterState instanceof \NCU\Sharing\ShareState) {
				$qb->andWhere($qb->expr()->eq('s.state_id', $qb->createNamedParameter($filterState->encode())));
			}

			if ($lastShareID !== null) {
				$qb->andWhere($qb->expr()->gt('s.id', $qb->createNamedParameter($lastShareID)));
			}

			if ($limit !== null) {
				$qb->setMaxResults($limit);
			}

			$result = $qb->executeQuery();
			/** @var list<array{id: int|string, owner_user_id: non-empty-string, owner_instance_id: int|string|null, last_updated: int|string, state_id: int|string}> $rows */
			$rows = $result->fetchAll();
			foreach ($rows as $row) {
				$ownerUserId = $row['owner_user_id'];
				$ownerInstance = $this->instanceMapper->getInstanceUrl($row['owner_instance_id']);

				/** @var non-empty-string $shareId */
				$shareId = (string)$row['id'];

				/** @psalm-suppress PossiblyNullReference The share is automatically deleted, when the owner is deleted. */
				if ($ownerInstance === null && !$accessContext->overrideChecks && ($hideInternal || $hideExternal) && !$this->userManager->get(
					$ownerUserId
				)->isEnabled()) {
					// Every recipient would be hidden, so skip the whole share
					if ($hideInternal && $hideExternal) {
						continue;
					}

					// Only the recipients of the hidden kind are skipped, see below.
					$disabledOwnerShareIds[$shareId] = true;
				}

				$lastUpdated = (string)$row['last_updated'];
				$state = (int)$row['state_id'];
				$shares[$shareId] ??= [
					'id' => $shareId,
					'owner' => new ShareUser($ownerUserId, $ownerInstance),
					'last_updated' => $lastUpdated,
					'state' => ShareState::decode($state),
					'user_status' => null,
					'sources' => [],
					'recipients' => [],
					'properties' => [],
					'permissions' => [],
				];
			}
		}

		if ($shares === []) {
			return [];
		}

		// The queries are limited already, but could return more results in total, so discard them here.
		if ($limit !== null) {
			$shares = array_slice($shares, 0, $limit, true);
		}

		/** @var list<list<array-key>> $chunks */
		$chunks = array_chunk(array_keys($shares), IQueryBuilder::MAX_IN_PARAMETERS);

		if ($accessContext->currentUser instanceof IUser) {
			foreach ($chunks as $chunk) {
				// Only set a user status for shares where current user is not the owner and thus a recipient.
				$chunk = array_values(array_filter($chunk, static fn (string|int $id): bool => !$shares[$id]['owner']->isCurrentUser($accessContext)));

				$qb = $this->connection->getQueryBuilder();
				$qb
					->select('share_id', 'status_id')
					->from('sharing_share_user_status')
					->where($qb->expr()->eq('user_id', $qb->createNamedParameter($accessContext->currentUser->getUID())))
					->andWhere($qb->expr()->in('share_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));

				$result = $qb->executeQuery();
				/** @var list<array{share_id: int|string, status_id: int|string}> $rows */
				$rows = $result->fetchAll();
				foreach ($rows as $row) {
					$id = $row['share_id'];
					$userStatus = (int)$row['status_id'];
					$shares[$id]['user_status'] = ShareUserStatus::decode($userStatus);
				}

				foreach ($chunk as $id) {
					$shares[$id]['user_status'] ??= ShareUserStatus::Pending;
				}
			}

			// Filter cannot be applied in the query, because the default pending value might be missing for a user (see above).
			if ($filterUserStatus instanceof \NCU\Sharing\ShareUserStatus) {
				$shares = array_filter($shares, static fn (array $share): bool => $share['user_status'] === $filterUserStatus);

				if ($shares === []) {
					return [];
				}

				/** @var list<list<array-key>> $chunks */
				$chunks = array_chunk(array_keys($shares), IQueryBuilder::MAX_IN_PARAMETERS);
			}
		}

		$registrySourceTypes = $this->registry->getSourceTypes();
		/** @var array<non-empty-string, array<class-string<IShareSourceType>, bool>> $shareSourceTypeClasses */
		$shareSourceTypeClasses = [];
		foreach ($chunks as $chunk) {
			/** @var array<class-string<IShareSourceType>, non-empty-string[]> $shareSourceValues */
			$shareSourceValues = [];
			/** @var array<class-string<IShareSourceType>, array<non-empty-string, IShareSourceMetadata>> $shareSourceMetas */
			$shareSourceMetas = [];

			$qb = $this->connection->getQueryBuilder();
			$qb
				->select(
					'ss.share_id',
					'ss.source_class_id',
					'ss.source_value',
				)
				->from('sharing_share_sources', 'ss')
				->where($qb->expr()->in('ss.share_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));

			$result = $qb->executeQuery();
			/** @var list<array{source_class_id: int|string, source_value: non-empty-string, share_id: int|string}> $rows */
			$rows = $result->fetchAll();

			foreach ($rows as $row) {
				$typeClass = $this->classMapper->getClassName((int)$row['source_class_id']);
				$value = $row['source_value'];

				$shareSourceValues[$typeClass] ??= [];
				$shareSourceValues[$typeClass][] = $value;
			}

			foreach ($shareSourceValues as $typeClass => $values) {
				if (($sourceType = ($this->registry->getSourceTypes()[$typeClass] ?? null)) === null) {
					throw new RuntimeException('The source type is not registered: ' . $typeClass);
				}

				$shareSourceMetas[$typeClass] = $sourceType->getSourcesMetadata($values);
			}

			foreach ($rows as $row) {
				/** @var class-string<IShareSourceType> $typeClass */
				$typeClass = $this->classMapper->getClassName((int)$row['source_class_id']);
				if (!isset($registrySourceTypes[$typeClass])) {
					// Skip sources that are currently not compatible, but don't remove them.
					continue;
				}

				$value = $row['source_value'];
				$shareId = $row['share_id'];
				$shares[$shareId]['sources'][] = new ShareSource(
					$typeClass,
					$value,
					$shareSourceMetas[$typeClass][$value] ?? null,
				);

				$shareSourceTypeClasses[$shareId] ??= [];
				$shareSourceTypeClasses[$shareId][$typeClass] = true;
			}
		}

		$shareCompatiblePermissionTypeClasses = array_map(
			fn (array $shareData): array => array_flip($this->getShareCompatiblePermissionTypeClasses($shareData['sources'])),
			$shares
		);

		$registryRecipientTypes = $this->registry->getRecipientTypes();
		/** @var array<int, array<class-string<IShareRecipientType>, bool>> $shareRecipientTypeClasses */
		$shareRecipientTypeClasses = [];
		$recipientIds = [];
		foreach ($chunks as $chunk) {
			$qb = $this->connection->getQueryBuilder();
			$qb
				->select(
					'sr.id',
					'sr.share_id',
					'sr.recipient_class_id',
					'sr.recipient_value',
					'sr.recipient_instance_id',
					'sr.recipient_secret',
					'sr.initiator_user_id',
					'sr.initiator_instance_id',
				)
				->from('sharing_share_recipients', 'sr')
				->where($qb->expr()->in('sr.share_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));

			/** @var array{id: int|string, share_id: int|string, recipient_class_id: int|string, recipient_value: non-empty-string, recipient_instance_id: int|string|null, recipient_secret: non-empty-string, initiator_user_id: non-empty-string, initiator_instance_id: int|string|null} $row */
			foreach ($qb->executeQuery()->fetchAll() as $row) {
				/** @var class-string<IShareRecipientType> $typeClass */
				$typeClass = $this->classMapper->getClassName((int)$row['recipient_class_id']);
				if (!isset($registryRecipientTypes[$typeClass])) {
					// Skip recipients that are currently not compatible, but don't remove them.
					continue;
				}

				/** @var non-empty-string $recipientId */
				$recipientId = (string)$row['id'];
				/** @var non-empty-string $shareId */
				$shareId = (string)$row['share_id'];
				$initiatorUserId = $row['initiator_user_id'];
				$initiatorInstance = $this->instanceMapper->getInstanceUrl($row['initiator_instance_id']);
				$instance = $this->instanceMapper->getInstanceUrl($row['recipient_instance_id']);

				// Recipients of a kind that is hidden are skipped when the share owner or the account that added them is disabled
				$hideIfDisabledUser = $this->isExternalRecipient($typeClass, $instance) ? $hideExternal : $hideInternal;
				if ($hideIfDisabledUser && !$accessContext->overrideChecks) {
					if (isset($disabledOwnerShareIds[$shareId])) {
						continue;
					}

					// The owner still sees the recipients added by a disabled initiator, to manage them
					/** @psalm-suppress PossiblyNullReference The initiator is automatically promoted to the owner, when the initiator is deleted. */
					if ($initiatorInstance === null && !$shares[$shareId]['owner']->isCurrentUser(
						$accessContext
					) && !$this->userManager->get($initiatorUserId)->isEnabled()) {
						continue;
					}
				}

				$value = $row['recipient_value'];
				// The secret is only removed in the next step, because we still need it to check if the current access context still has access to the share, after the recipients of disabled initiators have been skipped.
				$secret = $row['recipient_secret'];

				$shares[$shareId]['recipients'][$recipientId] = new ShareRecipient(
					$typeClass,
					$value,
					$instance,
					$secret,
					new ShareUser(
						$initiatorUserId,
						$initiatorInstance,
					),
					[],
				);

				$shareRecipientTypeClasses[$shareId] ??= [];
				$shareRecipientTypeClasses[$shareId][$typeClass] = true;

				$recipientIds[] = $recipientId;
			}
		}

		/** @var array<array-key, array<array-key, array<class-string<ISharePermissionType>, SharePermission>>> $shareRecipientPermissions */
		$shareRecipientPermissions = [];
		foreach (array_chunk($recipientIds, IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->connection->getQueryBuilder();
			$result = $qb
				->select(
					'sr.share_id',
					'srp.recipient_id',
					'srp.permission_class_id',
					'srp.permission_enabled',
				)
				->from('sharing_share_recipient_permissions', 'srp')
				->innerJoin('srp', 'sharing_share_recipients', 'sr', $qb->expr()->eq('sr.id', 'srp.recipient_id'))
				->where($qb->expr()->in('srp.recipient_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
				->executeQuery();

			foreach ($result->fetchAll() as $row) {
				/** @var int $shareId */
				$shareId = $row['share_id'];

				/** @var class-string<ISharePermissionType> $permissionTypeClass */
				$permissionTypeClass = $this->classMapper->getClassName((int)$row['permission_class_id']);
				if (!isset($shareCompatiblePermissionTypeClasses[$shareId][$permissionTypeClass])) {
					// Skip permissions that are currently not compatible, but don't remove them.
					continue;
				}

				/** @var non-empty-string $recipientId */
				$recipientId = (string)$row['recipient_id'];

				$shareRecipientPermissions[$shareId] ??= [];
				$shareRecipientPermissions[$shareId][$recipientId] ??= [];
				$shareRecipientPermissions[$shareId][$recipientId][$permissionTypeClass] = new SharePermission(
					$permissionTypeClass, (bool)$row['permission_enabled']
				);
			}
		}

		foreach ($shareRecipientPermissions as $shareId => $recipientPermissions) {
			foreach ($recipientPermissions as $recipientId => $permissions) {
				$recipient = $shares[$shareId]['recipients'][$recipientId];
				$shares[$shareId]['recipients'][$recipientId] = new ShareRecipient(
					$recipient->class,
					$recipient->value,
					$recipient->instance,
					$recipient->secret,
					$recipient->initiator,
					$permissions,
				);
			}
		}

		// Some recipients might have been removed if the initiator was disabled, so check again if this share can be accessed by the current user as a recipient.
		// This logic is a bit duplicated with the SQL logic that selects shares based on the secret and the recipient type values, but neither can be removed.
		/** @var array<string, bool> $hasRecipientAccess */
		$hasRecipientAccess = [];
		if (!$accessContext->overrideChecks) {
			foreach ($shares as &$share) {
				if ($share['owner']->isCurrentUser($accessContext)) {
					continue;
				}

				$isAnyMatchingRecipient = false;
				foreach ($share['recipients'] as $index => $recipient) {
					$isMatchingRecipient = false;
					if (($accessContext->secret !== null && $recipient->secret === $accessContext->secret)
						|| ($recipient->initiator !== null && $recipient->initiator->isCurrentUser($accessContext))) {
						$isMatchingRecipient = true;
					}

					foreach ($recipientTypeValues as $recipientTypeClass => $recipientValues) {
						if ($recipient->instance === null && $recipient->class === $recipientTypeClass && in_array($recipient->value, $recipientValues, true)) {
							$isMatchingRecipient = true;
							break;
						}
					}

					if ($isMatchingRecipient) {
						$isAnyMatchingRecipient = true;
					} else {
						unset($share['recipients'][$index]);
					}
				}

				$hasRecipientAccess[$share['id']] = $isAnyMatchingRecipient && $share['state'] === ShareState::Active;
			}

			unset($share);
		}

		if ($shares === []) {
			return [];
		}

		/** @var list<list<array-key>> $chunks */
		$chunks = array_chunk(array_keys($shares), IQueryBuilder::MAX_IN_PARAMETERS);

		$registryPropertyTypes = $this->registry->getPropertyTypes();
		$registryPropertyTypeCompatibleSourceTypeClasses = $this->registry->getPropertyTypeCompatibleSourceTypeClasses();
		$registryPropertyTypeCompatibleRecipientTypeClasses = $this->registry->getPropertyTypeCompatibleRecipientTypes();

		foreach ($chunks as $chunk) {
			$qb = $this->connection->getQueryBuilder();
			$qb
				->select(
					'sp.share_id',
					'sp.property_class_id',
					'sp.property_value',
				)
				->from('sharing_share_properties', 'sp')
				->where($qb->expr()->in('sp.share_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));

			$result = $qb->executeQuery();
			foreach ($result->fetchAll() as $row) {
				/** @var non-empty-string $shareId */
				$shareId = (string)$row['share_id'];
				if (!isset($shareSourceTypeClasses[$shareId], $shareRecipientTypeClasses[$shareId])) {
					continue;
				}

				/** @var class-string<ISharePropertyType> $propertyTypeClass */
				$propertyTypeClass = $this->classMapper->getClassName((int)$row['property_class_id']);
				if (!isset($registryPropertyTypeCompatibleSourceTypeClasses[$propertyTypeClass], $registryPropertyTypeCompatibleRecipientTypeClasses[$propertyTypeClass])) {
					// Skip properties that are currently not compatible, but don't remove them.
					continue;
				}

				if (array_intersect(
					$registryPropertyTypeCompatibleSourceTypeClasses[$propertyTypeClass], array_keys($shareSourceTypeClasses[$shareId])
				) === []) {
					// Skip properties that are currently not compatible, but don't remove them.
					continue;
				}

				if (array_intersect(
					$registryPropertyTypeCompatibleRecipientTypeClasses[$propertyTypeClass], array_keys($shareRecipientTypeClasses[$shareId])
				) === []) {
					// Skip properties that are currently not compatible, but don't remove them.
					continue;
				}

				/** @var ?string $value */
				$value = $row['property_value'];

				$propertyType = $registryPropertyTypes[$propertyTypeClass];
				if ($propertyType instanceof ISharePropertyTypeModifyValue) {
					$value = $propertyType->modifyValueOnLoad($value);
				}

				$shares[$shareId]['properties'][$propertyTypeClass] = new ShareProperty($propertyTypeClass, $value);
			}
		}

		foreach ($chunks as $chunk) {
			$qb = $this->connection->getQueryBuilder();
			$qb
				->select(
					'sp.share_id',
					'sp.permission_class_id',
					'sp.permission_enabled',
				)
				->from('sharing_share_permissions', 'sp')
				->where($qb->expr()->in('sp.share_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));

			$result = $qb->executeQuery();
			foreach ($result->fetchAll() as $row) {
				$shareId = (string)$row['share_id'];

				/** @var class-string<ISharePermissionType> $permissionTypeClass */
				$permissionTypeClass = $this->classMapper->getClassName((int)$row['permission_class_id']);
				if (!isset($shareCompatiblePermissionTypeClasses[$shareId][$permissionTypeClass])) {
					// Skip permissions that are currently not compatible, but don't remove them.
					continue;
				}

				$enabled = (bool)$row['permission_enabled'];
				$shares[$shareId]['permissions'][$permissionTypeClass] = new SharePermission($permissionTypeClass, $enabled);
			}
		}

		$shares = array_map(static fn (array $share): Share => new Share(
			$share['id'],
			$share['owner'],
			self::parseTimestamp($share['last_updated']),
			$share['state'],
			$share['user_status'],
			$share['sources'],
			array_values($share['recipients']),
			$share['properties'],
			$share['permissions'],
		), $shares);

		// when listing shares for a source, we also return any non-owned share if the user has "direct" access to the source
		// but we do need to validate that the user has "direct" access to *all* of the sources in the share, not just one
		$hasSourceAccess = [];
		if (!$accessContext->overrideChecks && $accessContext->currentUser instanceof IUser) {
			foreach ($shares as $share) {
				if ($share->owner->isCurrentUser($accessContext)) {
					continue;
				}

				if ($hasRecipientAccess[$share->id]) {
					continue;
				}

				if ($share->sources === []) {
					$hasSourceAccess[$share->id] = false;
					continue;
				}

				$hasSourceAccess[$share->id] = true;
				foreach ($share->sources as $source) {
					$sourceType = $this->registry->getSourceTypes()[$source->class];
					if (!$sourceType->userHasDirectSharingAccessToSource($accessContext->currentUser, $source->value)) {
						$hasSourceAccess[$share->id] = false;
					}
				}
			}
		}

		if (!$accessContext->overrideChecks) {
			$shares = array_filter(
				$shares,
				// Source access is only checked for a logged-in user, not for an access by secret
				fn (Share $share): bool => $share->owner->isCurrentUser($accessContext) || $hasRecipientAccess[$share->id] || ($hasSourceAccess[$share->id] ?? false)
			);
		}

		if (!$accessContext->overrideChecks) {
			$filterPropertyTypes = array_filter(
				$registryPropertyTypes, static fn (ISharePropertyType $propertyType): bool => $propertyType instanceof ISharePropertyTypeFilter
			);
			if ($filterPropertyTypes !== []) {
				$shares = array_filter($shares, static function (Share $share) use ($accessContext, $filterPropertyTypes): bool {
					if ($share->owner->isCurrentUser($accessContext)) {
						return true;
					}

					foreach ($filterPropertyTypes as $filterPropertyType) {
						if ($filterPropertyType->isFiltered($accessContext, $share)) {
							return false;
						}
					}

					return true;
				});
			}
		}

		if ($shares !== []) {
			$shares = $this->ensureDefaults($shares);
		}

		return array_values($shares);
	}

	/**
	 * @param ShareSource[] $sources
	 * @return list<class-string<ISharePermissionType>>
	 */
	private function getShareCompatiblePermissionTypeClasses(array $sources): array {
		$shareSourceTypeClasses = array_map(fn (ShareSource $source): string => $source->class, $sources);
		return $this->registry->getCompatiblePermissionTypeClasses($shareSourceTypeClasses);
	}

	#[\Override]
	public function ensureDefaults(array $shares): array {
		$this->assertInTransaction();

		$defaultSet = false;
		foreach ($shares as &$share) {
			if ($share->owner->instance !== null) {
				continue;
			}

			$shareSourceTypeClasses = array_map(fn (ShareSource $source): string => $source->class, $share->sources);
			$shareRecipientTypeClasses = array_map(fn (ShareRecipient $recipient): string => $recipient->class, $share->recipients);
			$shareCompatiblePropertyClasses = $this->registry->getCompatiblePropertyTypeClasses($shareSourceTypeClasses, $shareRecipientTypeClasses);

			foreach ($shareCompatiblePropertyClasses as $propertyTypeClass) {
				if (!isset($share->properties[$propertyTypeClass])) {
					$share = $this->createSharePropertyDefaultValue($share, $propertyTypeClass);
					$defaultSet = true;
				}
			}
		}

		foreach ($shares as &$share) {
			if ($share->owner->instance !== null) {
				continue;
			}

			$shareCompatiblePermissionTypeClasses = $this->getShareCompatiblePermissionTypeClasses($share->sources);

			foreach ($shareCompatiblePermissionTypeClasses as $permissionTypeClass) {
				if (!isset($share->permissions[$permissionTypeClass])) {
					$share = $this->createSharePermissionDefaultValue($share, $permissionTypeClass);
					$defaultSet = true;
				}
			}
		}

		if ($defaultSet) {
			$event = new SharesDefaultSetEvent($shares);
			$this->eventDispatcher->dispatchTyped($event);
			$shares = $event->getShares();
		}

		return $shares;
	}

	/**
	 * @param class-string<ISharePropertyType> $propertyTypeClass
	 */
	public function createSharePropertyDefaultValue(Share $share, string $propertyTypeClass): Share {
		$timestamp = $this->clock->now();
		$this->setLastUpdated([$share->id], $timestamp);

		if (($propertyType = $this->registry->getPropertyTypes()[$propertyTypeClass] ?? null) === null) {
			throw new RuntimeException('The property is not registered: ' . $propertyTypeClass);
		}

		$property = new ShareProperty($propertyTypeClass, $propertyType->getDefaultValue($share));

		$value = $this->updateShareProperty($share->id, $property);
		if ($propertyType instanceof ISharePropertyTypeModifyValue) {
			$value = $propertyType->modifyValueOnLoad($value);
		}

		$property = new ShareProperty(
			$property->class,
			$value,
		);

		$properties = $share->properties;
		$properties[$propertyTypeClass] = $property;

		return new Share(
			$share->id,
			$share->owner,
			$timestamp,
			$share->state,
			$share->userStatus,
			$share->sources,
			$share->recipients,
			$properties,
			$share->permissions,
		);
	}

	/**
	 * @param class-string<ISharePermissionType> $permissionTypeClass
	 */
	public function createSharePermissionDefaultValue(Share $share, string $permissionTypeClass): Share {
		$timestamp = $this->clock->now();
		$this->setLastUpdated([$share->id], $timestamp);

		if (($permissionType = $this->registry->getPermissionTypes()[$permissionTypeClass] ?? null) === null) {
			throw new RuntimeException('The permission is not registered: ' . $permissionTypeClass);
		}

		$permission = new SharePermission($permissionTypeClass, $permissionType->isEnabledByDefault());

		$this->updateSharePermission($share->id, $permission);

		$permissions = $share->permissions;
		$permissions[$permissionTypeClass] = $permission;

		return new Share(
			$share->id,
			$share->owner,
			$timestamp,
			$share->state,
			$share->userStatus,
			$share->sources,
			$share->recipients,
			$share->properties,
			$permissions,
		);
	}

	#[\Override]
	public function getRecommendedRecipients(
		ShareUser $user,
		?array $filterRecipientTypeClasses = null,
		?string $notInShare = null,
		int $count = 5,
		int $offset = 0,
	): array {
		$query = $this->connection->getTypedQueryBuilder();

		$query->selectColumns('recipient_class_id', 'recipient_value', 'recipient_instance_id')
			->selectAlias($query->func()->count('*'), 'count')
			// pgsql requires all fields that aren't in the `group by` clause to have an aggregator function,
			// we don't really care what initiator we pick here, so we just get the "max"
			->selectAlias($query->func()->max('initiator_user_id'), 'initiator_user_id')
			->selectAlias($query->func()->max('initiator_instance_id'), 'initiator_instance_id')
			->from('sharing_share_recipients', 'r')
			->innerJoin('r', 'sharing_share', 's', $query->expr()->eq('r.share_id', 's.id'))
			->where(
				$query->expr()->orX(
					$query->expr()->andX(
						$query->expr()->eq('s.owner_user_id', $query->createNamedParameter($user->userId)),
						$this->isNullOrEqual($query, 's.owner_instance_id', $user->instance),
					),
					$query->expr()->andX(
						$query->expr()->eq('r.initiator_user_id', $query->createNamedParameter($user->userId)),
						$this->isNullOrEqual($query, 'r.initiator_instance_id', $user->instance),
					),
				)
			)
			->groupBy('r.recipient_class_id', 'r.recipient_value', 'r.recipient_instance_id')
			->orderBy('count', \SortDirection::Descending)
			// sort by recipient to get a stable output, and allow "after" to be deterministic
			->addOrderBy('recipient_class_id', \SortDirection::Ascending)
			->addOrderBy(
				'recipient_instance_id', \SortDirection::Ascending
			)
			->addOrderBy(
				'recipient_value', \SortDirection::Ascending
			);

		if ($filterRecipientTypeClasses !== null) {
			$filterRecipientTypeClassIds = array_map($this->classMapper->getClassId(...), $filterRecipientTypeClasses);
			$query = $query->andWhere(
				$query->expr()->in('recipient_class_id', $query->createNamedParameter($filterRecipientTypeClassIds, IQueryBuilder::PARAM_INT_ARRAY))
			);
		}

		if ($notInShare !== null) {
			$subQuery = $this->connection->getTypedQueryBuilder();
			$subQuery->selectColumns('id')
				->from('sharing_share_recipients', 'r2')
				->where($query->expr()->eq('share_id', $query->createNamedParameter($notInShare)))
				->andWhere($query->expr()->eq('r2.recipient_class_id', 'r.recipient_class_id'))
				->andWhere($query->expr()->orX(
					$query->expr()->eq('r2.recipient_instance_id', 'r.recipient_instance_id'),
					$query->expr()->andX(
						$query->expr()->isNull('r2.recipient_instance_id'),
						$query->expr()->isNull('r.recipient_instance_id'),
					)
				))
				->andWhere($query->expr()->eq('r2.recipient_value', 'r.recipient_value'));

			$query = $query->having($query->expr()->notExists($subQuery));
		}

		$query->setMaxResults($count);

		if ($offset) {
			$query = $query->setFirstResult($offset);
		}

		$rows = $query->executeQuery()->fetchAll();

		return array_values(array_filter(array_map(function (array $row): ?ShareRecipient {
			/** @var array{recipient_class_id: int|string, recipient_value: non-empty-string, recipient_instance_id: int|string|null, initiator_user_id: non-empty-string, initiator_instance_id: int|string|null} $row */
			$class = $this->classMapper->getClassName((int)$row['recipient_class_id']);
			if (!isset($this->registry->getRecipientTypes()[$class])) {
				return null;
			}

			/** @var class-string<IShareRecipientType> $class */
			return new ShareRecipient(
				$class,
				$row['recipient_value'],
				$this->instanceMapper->getInstanceUrl($row['recipient_instance_id']),
				null,
				new ShareUser(
					$row['initiator_user_id'],
					$this->instanceMapper->getInstanceUrl($row['initiator_instance_id']),
				)
			);
		}, $rows)));
	}

	private static function parseTimestamp(string $timestampMs): \DateTimeImmutable {
		if (method_exists(\DateTimeImmutable::class, 'createFromTimestamp')) {
			// with php 8.3 the method doesn't exist and psalm doesn't know the return type
			/** @psalm-suppress MixedReturnStatement */
			return \DateTimeImmutable::createFromTimestamp((float)$timestampMs / 1000.0);
		}

		$time = \DateTimeImmutable::createFromFormat('U.u', number_format((float)$timestampMs / 1000.0, 3, '.', ''));
		if ($time === false) {
			throw new \RuntimeException('Invalid timestamp for share: ' . $timestampMs);
		}

		return $time;
	}

	private function assertInTransaction(): void {
		if (!$this->connection->inTransaction()) {
			throw new RuntimeException('The SharingBackend can only be used inside a transaction.');
		}
	}

	private function isNullOrEqual(IQueryBuilder $query, string $field, null|int|string $value): string {
		return ($value === null)
			? $query->expr()->isNull($field)
			: $query->expr()->eq($field, $query->createNamedParameter($value), is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
	}
}
