<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\BackgroundJob;

use OCA\DAV\BackgroundJob\DeleteOutdatedSchedulingObjects;
use OCA\DAV\CalDAV\CalDavBackend;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class DeleteOutdatedSchedulingObjectsTest extends TestCase {
	private CalDavBackend&MockObject $calDavBackend;
	private ITimeFactory&MockObject $timeFactory;
	private DeleteOutdatedSchedulingObjects $backgroundJob;

	protected function setUp(): void {
		parent::setUp();

		$this->calDavBackend = $this->createMock(CalDavBackend::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);

		$this->backgroundJob = new DeleteOutdatedSchedulingObjects(
			$this->calDavBackend,
			$this->createMock(LoggerInterface::class),
			$this->timeFactory,
		);
	}

	public function testRun(): void {
		$this->timeFactory->method('getTime')
			->willReturn(1765000000);
		$this->calDavBackend->expects(self::once())
			->method('deleteOutdatedSchedulingObjects')
			->with(1765000000 - 3600, 50000, 1765000000 - 30 * 24 * 3600);

		self::invokePrivate($this->backgroundJob, 'run', [null]);
	}
}
