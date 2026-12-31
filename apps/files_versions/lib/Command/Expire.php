<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Versions\Command;

use OCA\Files_Versions\BackgroundJob\ExpireFileVersions;
use OCP\BackgroundJob\IJobList;
use OCP\Command\ICommand;
use OCP\Server;

/**
 * @deprecated 36.0.0 Only moves the expiry commands queued before an upgrade to {@see ExpireFileVersions}
 */
class Expire implements ICommand {
	public function __construct(
		private string $user,
		private string $fileName,
	) {
	}

	#[\Override]
	public function handle(): void {
		Server::get(IJobList::class)->add(ExpireFileVersions::class, ['uid' => $this->user, 'path' => $this->fileName]);
	}
}
