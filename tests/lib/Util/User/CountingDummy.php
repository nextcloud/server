<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Util\User;

/**
 * Dummy user backend that records how often passwords were checked against it
 */
class CountingDummy extends Dummy {
	public int $passwordChecks = 0;

	#[\Override]
	public function checkPassword($uid, $password): string|false {
		$this->passwordChecks++;
		return parent::checkPassword($uid, $password);
	}
}
