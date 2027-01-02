<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Migration;

use OCA\DAV\BackgroundJob\DeleteOutdatedSchedulingObjects;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\Migration\DeleteSchedulingObjects;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class DeleteSchedulingObjectsTest extends TestCase {
	private IJobList&MockObject $jobList;
	private ITimeFactory&MockObject $timeFactory;
	private CalDavBackend&MockObject $calDavBackend;
	private DeleteSchedulingObjects $repairStep;

	protected function setUp(): void {
		parent::setUp();

		$this->jobList = $this->createMock(IJobList::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->calDavBackend = $this->createMock(CalDavBackend::class);

		$this->repairStep = new DeleteSchedulingObjects($this->jobList, $this->timeFactory, $this->calDavBackend);
	}

	public function testRun(): void {
		$this->timeFactory->method('getTime')
			->willReturn(1765000000);
		$this->calDavBackend->expects(self::once())
			->method('deleteOutdatedSchedulingObjects')
			->with(1765000000 - 3600, 50000, 1765000000 - 30 * 24 * 3600);
		$this->jobList->method('has')
			->with(DeleteOutdatedSchedulingObjects::class, null)
			->willReturn(false);
		$this->jobList->expects(self::once())
			->method('add')
			->with(DeleteOutdatedSchedulingObjects::class, null);

		$this->repairStep->run($this->createMock(IOutput::class));
	}
}
