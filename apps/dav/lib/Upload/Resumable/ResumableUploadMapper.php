<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\ORM\Repository;

/**
 * @template-extends Repository<ResumableUpload>
 */
final class ResumableUploadMapper extends Repository {
	public const string entityClass = ResumableUpload::class;

	/**
	 * @param ?string $shareToken Token of the public share the upload was created through, null for uploads of the user
	 */
	public function findByToken(string $userId, ?string $shareToken, string $token): ?ResumableUpload {
		try {
			return $this->findOneBy([
				'userId' => $userId,
				'shareToken' => $shareToken,
				'token' => $token,
			]);
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
