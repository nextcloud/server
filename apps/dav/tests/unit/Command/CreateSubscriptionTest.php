<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Command;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\Command\CreateSubscription;
use OCA\Theming\ThemingDefaults;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class CreateSubscriptionTest extends TestCase {
	private CalDavBackend&MockObject $calDav;
	private CommandTester $commandTester;

	protected function setUp(): void {
		parent::setUp();

		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('userExists')->with('alice')->willReturn(true);
		$this->calDav = $this->createMock(CalDavBackend::class);
		$this->calDav->method('getSubscriptionsForUser')
			->with('principals/users/alice')
			->willReturn([['source' => 'https://user@example.com/cal.ics']]);

		$this->commandTester = new CommandTester(new CreateSubscription(
			$userManager,
			$this->calDav,
			$this->createMock(ThemingDefaults::class),
		));
	}

	private function createSubscription(string $url): int {
		return $this->commandTester->execute([
			'user' => 'alice',
			'name' => 'Feed',
			'url' => $url,
			'color' => '#000000',
		]);
	}

	public static function existingUrlProvider(): array {
		return [
			'without password' => ['https://user@example.com/cal.ics'],
			'with password' => ['https://user:secret@example.com/cal.ics'],
		];
	}

	#[DataProvider('existingUrlProvider')]
	public function testExistingSubscription(string $url): void {
		$this->calDav->expects($this->never())->method('createSubscription');

		$this->assertSame(Command::FAILURE, $this->createSubscription($url));
		$this->assertStringContainsString('https://user@example.com/cal.ics', $this->commandTester->getDisplay());
		$this->assertStringNotContainsString('secret', $this->commandTester->getDisplay());
	}

	public function testNewSubscription(): void {
		$this->calDav->expects($this->once())
			->method('createSubscription')
			->with('principals/users/alice', 'Feed', $this->callback(
				fn (array $properties): bool => $properties['{http://calendarserver.org/ns/}source']->getHref() === 'https://user:secret@example.com/new.ics'
			));

		$this->assertSame(Command::SUCCESS, $this->createSubscription('https://user:secret@example.com/new.ics'));
	}
}
