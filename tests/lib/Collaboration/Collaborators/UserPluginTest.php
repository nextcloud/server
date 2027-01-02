<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Collaboration\Collaborators;

use OC\Collaboration\Collaborators\SearchResult;
use OC\Collaboration\Collaborators\UserPlugin;
use OC\Config\UserConfig;
use OC\DB\Connection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use Test\TestCase;
use Test\Util\User\Dummy;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class UserPluginTest extends TestCase {
	/** @var list<IUser> */
	private array $users = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$userManager = Server::get(IUserManager::class);
		foreach (['searcher', 'small1', 'small2', 'large1', 'large2', 'large3', 'large4', 'large5'] as $name) {
			$user = $userManager->createUser('sharee-' . $name, 'sharee-password-' . $name);
			$this->assertInstanceOf(IUser::class, $user);
			$this->users[] = $user;
		}
		self::loginAsUser('sharee-searcher');
	}

	#[\Override]
	protected function tearDown(): void {
		self::logout();
		foreach ($this->users as $user) {
			$user->delete();
		}
		parent::tearDown();
	}

	/**
	 * @return array{list<string>, int} the ids of the found users and the number of queries
	 */
	private function search(string $search, int $limit = 25): array {
		Server::get(UserConfig::class)->clearCacheAll();
		$connection = Server::get(Connection::class);
		$result = new SearchResult();

		$queries = $connection->getStats()['executed'];
		Server::get(UserPlugin::class)->search($search, $limit, 0, $result);
		$queries = $connection->getStats()['executed'] - $queries;

		return [array_map(static fn (array $match): string => $match['value']['shareWith'], $result->asArray()['users']), $queries];
	}

	public function testSearchDoesNotQueryConfigOfEachUser(): void {
		// The first search also loads data that is kept for the next one
		$this->search('sharee-');

		[$smallResult, $smallQueries] = $this->search('sharee-small');
		[$largeResult, $largeQueries] = $this->search('sharee-large');

		$this->assertSame(['sharee-small1', 'sharee-small2'], $smallResult);
		$this->assertSame(['sharee-large1', 'sharee-large2', 'sharee-large3', 'sharee-large4', 'sharee-large5'], $largeResult);
		$this->assertSame($smallQueries, $largeQueries);
	}

	public function testSearchWithMoreUsersThanCached(): void {
		$backend = new Dummy();
		for ($i = 0; $i < 600; $i++) {
			$backend->createUser('sharee-many' . $i, 'password');
		}
		$userManager = Server::get(IUserManager::class);
		$userManager->registerBackend($backend);

		try {
			[$result, $queries] = $this->search('sharee-many', 600);
		} finally {
			$userManager->removeBackend($backend);
		}

		$this->assertCount(600, $result);
		$this->assertLessThan(100, $queries);
	}

	public function testSearchHidesDisabledUsers(): void {
		$this->users[1]->setEnabled(false);

		[$result] = $this->search('sharee-small');

		$this->assertSame(['sharee-small2'], $result);
	}
}
