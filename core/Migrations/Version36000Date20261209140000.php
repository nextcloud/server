<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Migrations;

use Closure;
use OC\TaskProcessing\CleanUpTasksOfDeletedUsersBackgroundJob;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Queues a one-off background job that removes the task processing, text
 * processing and text to image tasks of users that no longer exist, together
 * with the files they generated. Rows with allow_cleanup = 0 are never removed
 * by the aging cleanup jobs, so tasks of users deleted before the
 * UserDeletedEvent listener shipped can otherwise persist indefinitely.
 *
 * The cleanup itself runs as a background job and not here because the user
 * backends are not loaded during migrations: userExists() would return false
 * for users of backends like LDAP or SAML and their tasks would be deleted.
 */
class Version36000Date20261209140000 extends SimpleMigrationStep {
	public function __construct(
		private IJobList $jobList,
	) {
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->jobList->add(CleanUpTasksOfDeletedUsersBackgroundJob::class);
	}
}
