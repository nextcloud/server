<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Repair;

use OC\Core\BackgroundJobs\AuthTokenExpiryNotificationJob;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Override;

class AddAuthTokenExpiryNotificationJob implements IRepairStep {
	public function __construct(
		private readonly IJobList $jobList,
	) {
	}

	#[Override]
	public function getName(): string {
		return 'Add app password expiry notification background job';
	}

	#[Override]
	public function run(IOutput $output): void {
		$this->jobList->add(AuthTokenExpiryNotificationJob::class);
	}
}
