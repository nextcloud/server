<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OAuth2\Tests\Command;

use OCA\OAuth2\Command\ListClients;
use OCA\OAuth2\Db\Client;
use OCA\OAuth2\Db\ClientMapper;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

final class ListClientsTest extends TestCase {
	private ClientMapper&MockObject $clientMapper;

	private CommandTester $commandTester;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->clientMapper = $this->createMock(ClientMapper::class);
		$this->commandTester = new CommandTester(new ListClients($this->clientMapper));
	}

	private static function createClient(int $id, string $name, string $redirectUri, string $clientIdentifier): Client {
		$client = new Client();
		$client->id = $id;
		$client->name = $name;
		$client->redirectUri = $redirectUri;
		$client->clientIdentifier = $clientIdentifier;
		$client->secret = 'hashed-secret-' . $id;
		return $client;
	}

	private function mockClients(Client ...$clients): void {
		$this->clientMapper->method('getClients')
			->willReturnCallback(static function () use ($clients): \Generator {
				yield from $clients;
			});
	}

	public function testListClientsAsJson(): void {
		$this->mockClients(
			self::createClient(1, 'Desktop', 'https://desktop.example.com/callback', 'identifier-one'),
			self::createClient(2, 'Mobile', 'https://mobile.example.com/callback', 'identifier-two'),
		);

		$status = $this->commandTester->execute(['--output' => 'json']);

		$this->assertSame(Command::SUCCESS, $status);
		$this->assertSame([
			['id' => 1, 'name' => 'Desktop', 'redirectUri' => 'https://desktop.example.com/callback', 'clientId' => 'identifier-one'],
			['id' => 2, 'name' => 'Mobile', 'redirectUri' => 'https://mobile.example.com/callback', 'clientId' => 'identifier-two'],
		], json_decode($this->commandTester->getDisplay(), true));
	}

	public function testListClientsAsTable(): void {
		$this->mockClients(
			self::createClient(1, 'Desktop', 'https://desktop.example.com/callback', 'identifier-one'),
		);

		$status = $this->commandTester->execute([]);
		$display = $this->commandTester->getDisplay();

		$this->assertSame(Command::SUCCESS, $status);
		$this->assertMatchedRow(['id', 'name', 'redirectUri', 'clientId'], $display);
		$this->assertMatchedRow(['1', 'Desktop', 'https://desktop.example.com/callback', 'identifier-one'], $display);
		$this->assertStringNotContainsString('hashed-secret-1', $display);
	}

	public function testListNoClients(): void {
		$this->mockClients();

		$status = $this->commandTester->execute([]);

		$this->assertSame(Command::SUCCESS, $status);
		$this->assertSame("No OAuth 2.0 clients registered.\n", $this->commandTester->getDisplay());
	}

	public function testListNoClientsAsJson(): void {
		$this->mockClients();

		$status = $this->commandTester->execute(['--output' => 'json']);

		$this->assertSame(Command::SUCCESS, $status);
		$this->assertSame("[]\n", $this->commandTester->getDisplay());
	}

	/**
	 * @param list<string> $cells
	 */
	private function assertMatchedRow(array $cells, string $display): void {
		$pattern = '/^\|\s*' . implode('\s*\|\s*', array_map(static fn (string $cell): string => preg_quote($cell, '/'), $cells)) . '\s*\|$/m';
		$this->assertMatchesRegularExpression($pattern, $display);
	}
}
