<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

use OCP\IUserSession;
use Override;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAVACL\AbstractPrincipalCollection;
use Sabre\DAVACL\PrincipalBackend;

/**
 * Collection of the upload resources of resumable uploads, at resumable-uploads/<user>/<token>.
 */
final class RootCollection extends AbstractPrincipalCollection {
	public const string NAME = 'resumable-uploads';

	public function __construct(
		PrincipalBackend\BackendInterface $principalBackend,
		string $principalPrefix,
		private readonly ResumableUploadService $resumableUploadService,
		private readonly IUserSession $userSession,
	) {
		parent::__construct($principalBackend, $principalPrefix);
		$this->disableListing = true;
	}

	#[Override]
	public function getChildForPrincipal(array $principalInfo): UploadHome {
		$name = isset($principalInfo['uri']) && is_string($principalInfo['uri']) ? basename($principalInfo['uri']) : null;
		if ($name === null || $this->userSession->getUser()?->getUID() !== $name) {
			throw new Forbidden('Not allowed');
		}

		return new UploadHome($name, $this->resumableUploadService);
	}

	#[Override]
	public function getName(): string {
		return self::NAME;
	}
}
