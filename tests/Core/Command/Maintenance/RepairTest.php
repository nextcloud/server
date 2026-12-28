<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Command\Maintenance;

use OC\Core\Command\Maintenance\Repair;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

/**
 * Runs all core and app repair steps against the real database,
 * so database specific query issues show up on every supported database.
 */
#[Group('DB')]
class RepairTest extends TestCase {
	public function testRunAllRepairSteps(): void {
		$commandTester = new CommandTester(Server::get(Repair::class));

		$exitCode = $commandTester->execute(['--include-expensive' => true]);

		$this->assertSame(0, $exitCode, $commandTester->getDisplay());
	}
}
