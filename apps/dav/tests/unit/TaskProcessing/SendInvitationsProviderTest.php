<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\TaskProcessing;

use OCA\DAV\CalDAV\Schedule\InvitationSender;
use OCA\DAV\CalDAV\Schedule\InvitationTaskInput;
use OCA\DAV\TaskProcessing\SendInvitationsProvider;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Security\ICrypto;
use OCP\Server;
use OCP\TaskProcessing\Exception\ProcessingException;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Test\TestCase;

class SendInvitationsProviderTest extends TestCase {
	private const DATA = ['userId' => 'alice', 'calendarId' => 1, 'objectUri' => 'a.ics', 'oldObject' => null, 'messages' => []];

	private ICrypto $crypto;
	private InvitationTaskInput $taskInput;
	private InvitationSender&MockObject $sender;
	private SendInvitationsProvider $provider;

	protected function setUp(): void {
		parent::setUp();

		$this->crypto = Server::get(ICrypto::class);
		$this->taskInput = new InvitationTaskInput($this->crypto, Server::get(IConfig::class));
		$this->sender = $this->createMock(InvitationSender::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(InvitationSender::class)->willReturn($this->sender);
		$this->provider = new SendInvitationsProvider($this->createMock(IL10N::class), $this->taskInput, $container);
	}

	public function testSendsInvitations(): void {
		$this->sender->expects($this->once())->method('send')->with(self::DATA)->willReturn(2);

		$output = $this->provider->process(null, ['invitations' => $this->taskInput->encode(self::DATA)], static fn () => true);

		$this->assertSame(['failed' => 2], $output);
	}

	public function testRejectsPlainInput(): void {
		$this->sender->expects($this->never())->method('send');
		$this->expectException(ProcessingException::class);

		$this->provider->process('mallory', ['invitations' => json_encode(self::DATA)], static fn () => true);
	}

	public function testRejectsInputEncryptedForAnotherPurpose(): void {
		$this->sender->expects($this->never())->method('send');
		$this->expectException(ProcessingException::class);

		$this->provider->process('mallory', ['invitations' => $this->crypto->encrypt(json_encode(self::DATA))], static fn () => true);
	}
}
