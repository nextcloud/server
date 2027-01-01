<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ShareByMail\Tests;

use OCA\ShareByMail\Activity;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\Contacts\IManager as IContactsManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ActivityTest extends TestCase {
	private IURLGenerator&MockObject $url;
	private IEvent&MockObject $event;
	private Activity $activity;

	protected function setUp(): void {
		parent::setUp();

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);
		$languageFactory = $this->createMock(IFactory::class);
		$languageFactory->method('get')->willReturn($l);
		$this->url = $this->createMock(IURLGenerator::class);
		$contactsManager = $this->createMock(IContactsManager::class);
		$contactsManager->method('search')->willReturn([]);

		$this->event = $this->createMock(IEvent::class);
		$this->event->method('getApp')->willReturn('sharebymail');
		$this->event->method('getObjectId')->willReturn(42);

		$this->activity = new Activity(
			$languageFactory,
			$this->url,
			$this->createMock(IManager::class),
			$this->createMock(IUserManager::class),
			$contactsManager,
		);
	}

	public function testParseUsesStoredPath(): void {
		$this->url->method('linkToRouteAbsolute')->willReturn('https://cloud.example.com/f/42');
		$this->event->method('getSubject')->willReturn(Activity::SUBJECT_UNSHARED_EMAIL_SELF);
		$this->event->method('getSubjectParameters')->willReturn(['/Shared/file.txt', 'guest@example.com']);
		$this->event->expects($this->once())
			->method('setRichSubject')
			->with('You unshared {file} from {email} by mail', $this->callback(function (array $parameters): bool {
				$this->assertSame([
					'type' => 'file',
					'id' => '42',
					'name' => 'file.txt',
					'path' => 'Shared/file.txt',
					'link' => 'https://cloud.example.com/f/42',
				], $parameters['file']);
				return true;
			}))
			->willReturnSelf();

		$this->activity->parse('en', $this->event);
	}

	public static function dataParseWithoutPath(): array {
		return [
			[Activity::SUBJECT_UNSHARED_EMAIL_SELF, [null, 'guest@example.com']],
			[Activity::SUBJECT_UNSHARED_EMAIL_BY, [null, 'guest@example.com', 'resharer']],
			[Activity::SUBJECT_SHARED_EMAIL_PASSWORD_SEND_SELF, []],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataParseWithoutPath')]
	public function testParseWithoutPathThrowsUnknownActivity(string $subject, array $parameters): void {
		$this->event->method('getSubject')->willReturn($subject);
		$this->event->method('getSubjectParameters')->willReturn($parameters);
		$this->event->expects($this->never())->method('setRichSubject');

		$this->expectException(UnknownActivityException::class);
		$this->activity->parse('en', $this->event);
	}
}
