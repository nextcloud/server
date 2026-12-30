<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Sharing\Migration;

use OC\Sharing\InstanceMapper;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

final readonly class EnsureLocalInstanceMapping implements IRepairStep {
	public function __construct(
		private InstanceMapper $instanceMapper,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Create mapping for local sharing instance';
	}

	#[\Override]
	public function run(IOutput $output): void {
		$this->instanceMapper->ensureLocalMapping();
	}

}
