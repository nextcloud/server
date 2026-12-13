<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\User\BackgroundJobs;

use OC\Authentication\RememberLogin\RememberLoginTokenMapper;
use OC\User\BackgroundJobs\CleanupLoginTokens;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Test\TestCase;

#[Group(name: 'DB')]
class CleanupLoginTokensDBTest extends TestCase {
	private const NOW = 1790000000;

	private IDBConnection $connection;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->connection = Server::get(IDBConnection::class);
		$this->connection->beginTransaction();
	}

	#[\Override]
	protected function tearDown(): void {
		$this->connection->rollBack();

		parent::tearDown();
	}

	public function testOnlyOutdatedLegacyTokensAreDeleted(): void {
		$this->insertPreference('login_token', 'outdated', '1000000000');
		$this->insertPreference('login_token', 'valid', '1000000001');
		$this->insertPreference('other_app', 'low number', '1');

		$this->runJob(1_000_000_001);

		$this->assertSame(['low number', 'valid'], $this->getPreferenceKeys());
	}

	public function testACutoffWithFewerDigitsKeepsLegacyTokens(): void {
		$this->insertPreference('login_token', 'valid', '1000000000');

		$this->runJob(999_999_999);

		$this->assertSame(['valid'], $this->getPreferenceKeys());
	}

	private function runJob(int $cutoff): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueInt')->willReturn(self::NOW - $cutoff);

		// A job only logs its exceptions
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('error')->willReturnCallback(fn (string $message, array $context) => throw $context['exception']);
		$this->overwriteService(LoggerInterface::class, $logger);

		$job = new CleanupLoginTokens($time, $this->connection, $this->createMock(RememberLoginTokenMapper::class), $config);
		$job->start($this->createMock(IJobList::class));
	}

	private function insertPreference(string $app, string $key, string $value): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('preferences')
			->values([
				'userid' => $qb->createNamedParameter(self::class),
				'appid' => $qb->createNamedParameter($app),
				'configkey' => $qb->createNamedParameter($key),
				'configvalue' => $qb->createNamedParameter($value),
			])
			->executeStatement();
	}

	/**
	 * @return list<string>
	 */
	private function getPreferenceKeys(): array {
		$qb = $this->connection->getQueryBuilder();
		return $qb->select('configkey')
			->from('preferences')
			->where($qb->expr()->eq('userid', $qb->createNamedParameter(self::class)))
			->orderBy('configkey')
			->executeQuery()
			->fetchFirstColumn();
	}
}
