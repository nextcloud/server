<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Authentication\RememberLogin;

use OC\Authentication\RememberLogin\RememberLoginToken;
use OC\Authentication\RememberLogin\RememberLoginTokenMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Server;
use OCP\Snowflake\ISnowflakeGenerator;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class RememberLoginTokenMapperTest extends TestCase {
	private const UID = 'remember-login-token-mapper-test';

	private RememberLoginTokenMapper $mapper;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->mapper = Server::get(RememberLoginTokenMapper::class);
		$this->mapper->deleteByUid(self::UID);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->mapper->deleteByUid(self::UID);
		parent::tearDown();
	}

	private function createToken(string $token, ?int $supersededAt = null): void {
		$rememberLoginToken = new RememberLoginToken();
		$rememberLoginToken->uid = self::UID;
		$rememberLoginToken->token = $token;
		$rememberLoginToken->supersededAt = $supersededAt;
		$this->mapper->insert($rememberLoginToken);
	}

	public function testDeleteByToken(): void {
		$this->createToken('token');
		$this->createToken('otherToken');

		$this->assertSame(1, $this->mapper->deleteByToken('token'));
		$this->assertSame(0, $this->mapper->deleteByToken('token'));
		$this->assertSame(self::UID, $this->mapper->findByToken('otherToken')->uid);

		$this->expectException(DoesNotExistException::class);
		$this->mapper->findByToken('token');
	}

	public function testGetIssuedAt(): void {
		$before = time();
		$this->createToken('token');

		$issuedAt = $this->mapper->getIssuedAt($this->mapper->findByToken('token'));
		$this->assertGreaterThanOrEqual($before, $issuedAt);
		$this->assertLessThanOrEqual(time(), $issuedAt);
	}

	public function testMarkSuperseded(): void {
		$this->createToken('token');
		$this->createToken('otherToken');
		$token = $this->mapper->findByToken('token');
		$this->assertNull($token->supersededAt);

		$this->mapper->markSuperseded($token, 1000);
		// a concurrent request with the same token must not extend the grace period
		$this->mapper->markSuperseded($token, 2000);

		$this->assertSame(1000, $this->mapper->findByToken('token')->supersededAt);
		$this->assertNull($this->mapper->findByToken('otherToken')->supersededAt);
	}

	public function testDeleteSupersededBefore(): void {
		$this->createToken('current');
		$this->createToken('replaced', 1000);
		$this->createToken('replacedInGrace', 1001);

		$this->assertSame(1, $this->mapper->deleteSupersededBefore(1001));
		$this->assertSame(self::UID, $this->mapper->findByToken('current')->uid);
		$this->assertSame(self::UID, $this->mapper->findByToken('replacedInGrace')->uid);

		$this->expectException(DoesNotExistException::class);
		$this->mapper->findByToken('replaced');
	}

	public function testDeleteOlderThanBeforeSnowflakeEpoch(): void {
		$this->createToken('token');

		$this->assertSame(0, $this->mapper->deleteOlderThan(ISnowflakeGenerator::TS_OFFSET - 1));
		$this->assertSame(0, $this->mapper->deleteOlderThan(0));
		$this->assertSame(self::UID, $this->mapper->findByToken('token')->uid);
	}

	public function testDeleteOlderThan(): void {
		$this->createToken('token');

		$this->mapper->deleteOlderThan(time() - 60);
		$this->assertSame(self::UID, $this->mapper->findByToken('token')->uid);

		$this->assertGreaterThanOrEqual(1, $this->mapper->deleteOlderThan(time() + 60));
		$this->expectException(DoesNotExistException::class);
		$this->mapper->findByToken('token');
	}
}
