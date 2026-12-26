<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Sharing\Federation;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\ORM\Repository;

/**
 * @template-extends Repository<ShareSourceRemote>
 */
final class ShareSourceRemoteMapper extends Repository {
	public const string entityClass = ShareSourceRemote::class;

	/**
	 * @param list<string> $sourceValues
	 * @return list<ShareSourceRemote>
	 */
	public function findBySourceValues(array $sourceValues): array {
		return iterator_to_array($this->findBy(['sourceValue' => $sourceValues]), false);
	}

	/**
	 * @return list<ShareSourceRemote>
	 */
	public function findBySharedSecret(string $sharedSecret): array {
		return iterator_to_array($this->findBy(['sharedSecret' => $sharedSecret]), false);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findBySharedSecretAndProviderId(string $sharedSecret, string $providerId): ShareSourceRemote {
		return $this->findOneBy(['sharedSecret' => $sharedSecret, 'providerId' => $providerId]);
	}

	public function existsByProviderId(string $providerId): bool {
		try {
			$this->findOneBy(['providerId' => $providerId]);
			return true;
		} catch (DoesNotExistException) {
			return false;
		}
	}
}
