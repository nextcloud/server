<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\User_LDAP\Migration;

use Closure;
use NCU\User\Directory\AlreadyAssignedException;
use NCU\User\Directory\IDirectoryEntry;
use NCU\User\Directory\IUserDirectory;
use NCU\User\Directory\NewDirectoryEntry;
use OC\Repair\Events\RepairWarningEvent;
use OCA\User_LDAP\Mapping\UserMapping;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Copies the LDAP user mapping into the user directory
 */
class Version3000Date20261209120000 extends SimpleMigrationStep {
	private const int BATCH_SIZE = 1000;

	/**
	 * Backends that let LDAP answer for the users it knows, so LDAP takes their entries over
	 */
	private const array DELEGATING_BACKENDS = ['user_saml', 'user_oidc'];

	public function __construct(
		private readonly IDBConnection $connection,
		private readonly IUserDirectory $directory,
		private readonly IEventDispatcher $eventDispatcher,
	) {
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$schema = $schemaClosure();
		if (!$schema->hasTable('ldap_user_mapping')) {
			return;
		}

		$lastName = null;
		do {
			$rows = $this->getMappingsAfter($lastName);
			if ($rows !== []) {
				$lastName = $rows[array_key_last($rows)]['owncloud_name'];
				$this->copyBatch($output, $rows);
			}
		} while (count($rows) === self::BATCH_SIZE);
	}

	/**
	 * @param list<array{owncloud_name: string, directory_uuid: string, ldap_dn: string}> $rows
	 */
	private function copyBatch(IOutput $output, array $rows): void {
		$entries = [];
		$names = [];
		foreach ($rows as $row) {
			$uuid = $row['directory_uuid'];
			if (array_key_exists($uuid, $names)) {
				$this->warn($output, 'LDAP user "' . $row['owncloud_name'] . '" was not copied: its UUID is also used by LDAP user "' . $names[$uuid] . '"');
				continue;
			}
			$names[$uuid] = $row['owncloud_name'];
			$entries[] = new NewDirectoryEntry($uuid, $row['owncloud_name'], externalRef: $row['ldap_dn']);
		}

		$result = $this->directory->import(UserMapping::BACKEND_ID, $entries);
		$conflicts = $result->getConflicts();
		foreach ($entries as $entry) {
			if (array_key_exists($entry->externalId, $conflicts)) {
				$this->resolveConflict($output, $entry, $conflicts[$entry->externalId]);
			}
		}
		foreach ($result->getRenamed() as $renamed) {
			$this->reportRenamed($output, $renamed);
		}
	}

	/**
	 * Warns about a user whose user id only differs by case from another user's,
	 * and who got a login name with a suffix for that reason
	 */
	private function reportRenamed(IOutput $output, IDirectoryEntry $entry): void {
		$name = $entry->getLegacyUid();
		$other = $this->directory->getByIdentifier($name);
		$otherUser = $other instanceof IDirectoryEntry && $other->getId() !== $entry->getId()
			? 'user "' . $other->getLegacyUid() . '" of the ' . $other->getBackendId() . ' user backend'
			: 'another user';
		$this->warn($output, 'LDAP user "' . $name . '" only differs by case from ' . $otherUser . ' and now has the login name "' . $entry->getIdentifier() . '"');
	}

	/**
	 * @param ?IDirectoryEntry $holder the stored user holding the user id, UUID or DN,
	 *                                 or null when another LDAP user of the batch holds it
	 */
	private function resolveConflict(IOutput $output, NewDirectoryEntry $entry, ?IDirectoryEntry $holder): void {
		$name = $entry->legacyUid;
		if (!$holder instanceof IDirectoryEntry) {
			$this->warn($output, 'LDAP user "' . $name . '" was not copied: another LDAP user has the same user id or DN');
			return;
		}

		$backendId = $holder->getBackendId();
		if ($backendId === UserMapping::BACKEND_ID && $holder->getExternalId() === $entry->externalId && $holder->getLegacyUid() === $name) {
			return;
		}
		if ($holder->getLegacyUid() !== $name) {
			$this->warn($output, 'LDAP user "' . $name . '" was not copied: it conflicts with user "' . $holder->getLegacyUid() . '" of the ' . $backendId . ' user backend');
			return;
		}
		if (!in_array($backendId, self::DELEGATING_BACKENDS, true)) {
			$this->warn($output, 'LDAP user "' . $name . '" was not copied: the ' . $backendId . ' user backend owns this user id');
			return;
		}

		try {
			$this->directory->reassign($holder, UserMapping::BACKEND_ID, $entry->externalId, $entry->externalRef);
			$output->info('LDAP user "' . $name . '" took over the account of the ' . $backendId . ' user backend');
		} catch (AlreadyAssignedException $alreadyAssignedException) {
			$this->warn($output, 'LDAP user "' . $name . '" was not copied: ' . $alreadyAssignedException->getMessage());
		}
	}

	private function warn(IOutput $output, string $message): void {
		$output->warning($message);
		$this->eventDispatcher->dispatchTyped(new RepairWarningEvent($message));
	}

	/**
	 * @return list<array{owncloud_name: string, directory_uuid: string, ldap_dn: string}>
	 */
	private function getMappingsAfter(?string $lastName): array {
		$select = $this->connection->getQueryBuilder();
		$select->select('owncloud_name', 'directory_uuid', 'ldap_dn')
			->from('ldap_user_mapping')
			->orderBy('owncloud_name', 'ASC')
			->setMaxResults(self::BATCH_SIZE);
		if ($lastName !== null) {
			$select->where($select->expr()->gt('owncloud_name', $select->createNamedParameter($lastName)));
		}

		$result = $select->executeQuery();
		/** @var list<array{owncloud_name: string, directory_uuid: string, ldap_dn: string}> $rows */
		$rows = $result->fetchAllAssociative();
		$result->closeCursor();
		return $rows;
	}
}
