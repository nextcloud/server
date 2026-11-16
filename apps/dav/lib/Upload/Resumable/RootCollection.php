<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use OCP\IUserSession;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use Override;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAVACL\AbstractPrincipalCollection;
use Sabre\DAVACL\PrincipalBackend;

/**
 * Collection of the upload resources of resumable uploads, at resumable-uploads/<user>/<token> for users
 * and at resumable-uploads/<share token>/<token> for public shares.
 */
final class RootCollection extends AbstractPrincipalCollection {
	public const string NAME = 'resumable-uploads';

	private const string SHARE_PRINCIPAL_PREFIX = 'principals/shares';

	public function __construct(
		PrincipalBackend\BackendInterface $principalBackend,
		string $principalPrefix,
		private readonly ResumableUploadService $resumableUploadService,
		private readonly IUserSession $userSession,
		private readonly IManager $shareManager,
	) {
		parent::__construct($principalBackend, $principalPrefix);
		$this->disableListing = true;
	}

	#[Override]
	public function getChildForPrincipal(array $principalInfo): UploadHome {
		$uri = isset($principalInfo['uri']) && is_string($principalInfo['uri']) ? $principalInfo['uri'] : '';
		$name = basename($uri);

		// The share of the token in the path is the one the request was authenticated for
		if ($this->principalPrefix === self::SHARE_PRINCIPAL_PREFIX) {
			try {
				$share = $this->shareManager->getShareByToken($name);
			} catch (ShareNotFound $shareNotFound) {
				throw new NotFound('Share not found', 0, $shareNotFound);
			}

			return new UploadHome($share->getSharedBy(), $share->getToken(), $this->resumableUploadService);
		}

		if ($name === '' || $this->userSession->getUser()?->getUID() !== $name) {
			throw new Forbidden('Not allowed');
		}

		return new UploadHome($name, null, $this->resumableUploadService);
	}

	#[Override]
	public function getName(): string {
		return self::NAME;
	}
}
