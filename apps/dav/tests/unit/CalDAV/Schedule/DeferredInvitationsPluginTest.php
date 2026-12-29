<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Schedule;

use OCA\DAV\CalDAV\Calendar;
use OCA\DAV\CalDAV\Schedule\DeferredInvitationsPlugin;
use OCA\DAV\CalDAV\Schedule\InvitationSender;
use OCA\DAV\CalDAV\Schedule\InvitationTaskInput;
use OCA\DAV\TaskProcessing\SendInvitationsTaskType;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\TaskProcessing\Exception\PreConditionNotMetException;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Server;
use Sabre\DAV\Tree;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\ITip\Message;
use Test\TestCase;

class DeferredInvitationsPluginTest extends TestCase {
	private IManager&MockObject $manager;
	private InvitationTaskInput&MockObject $taskInput;
	private InvitationSender&MockObject $sender;
	private IConfig&MockObject $config;
	private Server $server;
	private DeferredInvitationsPlugin&MockObject $plugin;

	/** @var list<array> */
	private array $encoded = [];

	protected function setUp(): void {
		parent::setUp();

		$this->manager = $this->createMock(IManager::class);
		$this->taskInput = $this->createMock(InvitationTaskInput::class);
		$this->taskInput->method('encode')->willReturnCallback(function (array $data): string {
			$this->encoded[] = $data;
			return 'encoded';
		});
		$this->sender = $this->createMock(InvitationSender::class);
		$this->config = $this->createMock(IConfig::class);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnMap([
			[IManager::class, $this->manager],
			[InvitationTaskInput::class, $this->taskInput],
			[InvitationSender::class, $this->sender],
		]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$this->plugin = $this->getMockBuilder(DeferredInvitationsPlugin::class)
			->setConstructorArgs([$container, $userSession, $this->config, $this->createMock(LoggerInterface::class)])
			->onlyMethods(['canFinishRequest'])
			->getMock();

		$calendar = $this->createMock(Calendar::class);
		$calendar->method('getResourceId')->willReturn(42);
		$tree = $this->createMock(Tree::class);
		$tree->method('getNodeForPath')->with('calendars/alice/personal')->willReturn($calendar);
		$this->server = new Server($tree);
		$this->server->addPlugin($this->plugin);
	}

	private function addMessage(string $recipient): void {
		$message = new Message();
		$message->uid = 'uid-1';
		$message->component = 'VEVENT';
		$message->method = 'REQUEST';
		$message->sequence = 3;
		$message->sender = 'mailto:alice@example.com';
		$message->senderName = 'Alice';
		$message->recipient = $recipient;
		$message->message = new VCalendar(['VEVENT' => ['UID' => 'uid-1']]);
		$this->plugin->add($message, new VCalendar(['VEVENT' => ['UID' => 'uid-1', 'SUMMARY' => 'Old']]));
	}

	private function finishRequest(string $method = 'PUT'): void {
		$this->server->emit('afterMethod:' . $method, [new Request($method, '/calendars/alice/personal/event.ics'), new Response()]);
	}

	public function testSchedulesOneDeferredTask(): void {
		$this->manager->expects($this->once())
			->method('scheduleTask')
			->with($this->callback(static fn (Task $task): bool => $task->getTaskTypeId() === SendInvitationsTaskType::ID
				&& $task->getInput() === ['invitations' => 'encoded']), true);
		$this->sender->expects($this->never())->method('send');

		$this->addMessage('mailto:bob@example.com');
		$this->addMessage('mailto:carol@example.com');
		$this->finishRequest();
		$this->finishRequest();

		$this->assertCount(1, $this->encoded);
		$this->assertSame('alice', $this->encoded[0]['userId']);
		$this->assertSame(42, $this->encoded[0]['calendarId']);
		$this->assertSame('event.ics', $this->encoded[0]['objectUri']);
		$this->assertStringContainsString('SUMMARY:Old', $this->encoded[0]['oldObject']);
		$this->assertSame(['mailto:bob@example.com', 'mailto:carol@example.com'], array_column($this->encoded[0]['messages'], 'recipient'));
		$this->assertSame(3, $this->encoded[0]['messages'][0]['sequence']);
	}

	public function testDeletedEventHasNoObjectToUpdate(): void {
		$this->manager->expects($this->once())->method('scheduleTask');

		$this->addMessage('mailto:bob@example.com');
		$this->finishRequest('DELETE');

		$this->assertNull($this->encoded[0]['calendarId']);
		$this->assertNull($this->encoded[0]['objectUri']);
	}

	public function testDoesNothingWithoutInvitations(): void {
		$this->manager->expects($this->never())->method('scheduleTask');

		$this->finishRequest();
	}

	public function testSendsDirectlyWhenTheTaskIsRefused(): void {
		$this->manager->method('scheduleTask')->willThrowException(new PreConditionNotMetException());
		$this->sender->expects($this->once())
			->method('send')
			->with($this->callback(static fn (array $data): bool => count($data['messages']) === 1));

		$this->addMessage('mailto:bob@example.com');
		$this->finishRequest();
	}

	public static function dataIsAvailable(): array {
		return [
			'available' => [true, true, 60, true],
			'SAPI cannot finish the request' => [false, true, 60, false],
			'early flush disabled' => [true, false, 60, false],
			'deferred tasks disabled' => [true, true, 0, false],
		];
	}

	#[DataProvider('dataIsAvailable')]
	public function testIsAvailable(bool $canFinish, bool $flushEarly, int $timeLimit, bool $expected): void {
		$this->plugin->method('canFinishRequest')->willReturn($canFinish);
		$this->config->method('getSystemValueBool')->willReturn($flushEarly);
		$this->config->method('getSystemValueInt')->willReturn($timeLimit);

		$this->assertSame($expected, $this->plugin->isAvailable());
	}
}
