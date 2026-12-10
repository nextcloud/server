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
use OC\Repair\Events\RepairWarningEvent;
use OCA\User_LDAP\Mapping\UserMapping;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Copies the LDAP user mapping into the user directory
 */
class Version3000Date20261209120000 extends SimpleMigrationStep {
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

		$source = $this->getSource();
		$source->where($source->expr()->isNotNull('ldap_dn_hash'));
		$this->directory->importFrom(
			UserMapping::BACKEND_ID,
			$source,
			uid: 'owncloud_name',
			externalId: 'directory_uuid',
			externalRef: 'ldap_dn',
			externalRefHash: 'ldap_dn_hash',
		);
		foreach ($this->directory->getUnassigned(UserMapping::BACKEND_ID, $this->getSource(), 'owncloud_name') as $name => $holder) {
			if ($holder !== null && $holder->getUid() === $name && in_array($holder->getBackendId(), self::DELEGATING_BACKENDS, true)) {
				$this->takeOver($output, $holder);
			} else {
				$this->reportSkipped($output, $name, $holder);
			}
		}
	}

	private function getSource(): IQueryBuilder {
		return $this->connection->getQueryBuilder()->from('ldap_user_mapping');
	}

	private function takeOver(IOutput $output, IDirectoryEntry $holder): void {
		$name = $holder->getUid();
		$select = $this->getSource();
		$select->select('directory_uuid', 'ldap_dn')
			->where($select->expr()->eq('owncloud_name', $select->createNamedParameter($name)));
		$result = $select->executeQuery();
		/** @var array{directory_uuid: string, ldap_dn: string} $row */
		$row = $result->fetchAssociative();
		$result->closeCursor();

		$backendId = $holder->getBackendId();
		try {
			$this->directory->reassign($backendId, $holder, UserMapping::BACKEND_ID, $row['directory_uuid'], $row['ldap_dn']);
			$output->info('LDAP user "' . $name . '" took over the account of the ' . $backendId . ' user backend');
		} catch (AlreadyAssignedException $alreadyAssignedException) {
			$this->warn($output, 'LDAP user "' . $name . '" was not copied: ' . $alreadyAssignedException->getMessage());
		}
	}

	/**
	 * @param ?IDirectoryEntry $holder the user having the user id or login name, case-insensitively
	 */
	private function reportSkipped(IOutput $output, string $name, ?IDirectoryEntry $holder): void {
		$reason = match (true) {
			$holder === null => 'its UUID or DN is also used by another LDAP user',
			$holder->getUid() === $name => 'the ' . $holder->getBackendId() . ' user backend owns this user id',
			default => 'it conflicts with user "' . $holder->getUid() . '" of the ' . $holder->getBackendId() . ' user backend',
		};
		$this->warn($output, 'LDAP user "' . $name . '" was not copied: ' . $reason);
	}

	private function warn(IOutput $output, string $message): void {
		$output->warning($message);
		$this->eventDispatcher->dispatchTyped(new RepairWarningEvent($message));
	}
}
