<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\OpenMetrics\Exporters;

use OC\Authentication\Token\PublicKeyToken;
use OC\Authentication\Token\PublicKeyTokenMapper;
use OC\OpenMetrics\Exporters\ActiveSessions;
use OCP\Authentication\Token\IToken;
use OCP\IDBConnection;
use OCP\OpenMetrics\IMetricFamily;
use OCP\OpenMetrics\Metric;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
class ActiveSessionsTest extends ExporterTestCase {
	#[\Override]
	protected function getExporter():IMetricFamily {
		return new ActiveSessions(Server::get(IDBConnection::class));
	}

	public function testMetricsLabel(): void {
		$this->assertLabelsAre([
			['time' => 'Last 5 minutes'],
			['time' => 'Last 15 minutes'],
			['time' => 'Last hour'],
			['time' => 'Last day'],
		]);
	}

	public function testTheSessionTokensOfALoginAreOneSession(): void {
		$mapper = Server::get(PublicKeyTokenMapper::class);
		$before = $this->countSessions();

		$first = $mapper->insert($this->createToken(null));
		// Replaced its first token, which is gone or kept for the grace period
		$tokens = [
			$first,
			$mapper->insert($this->createToken($first->getId())),
			$mapper->insert($this->createToken($first->getId())),
			$mapper->insert($this->createToken(null)),
		];

		try {
			$this->assertSame(array_map(fn (int $count): int => $count + 2, $before), $this->countSessions());
			$mapper->delete(array_shift($tokens));
			$this->assertSame(array_map(fn (int $count): int => $count + 2, $before), $this->countSessions());
		} finally {
			array_map($mapper->delete(...), $tokens);
		}
	}

	public function testOnlySessionsOfTheTimeFrameAreCounted(): void {
		$mapper = Server::get(PublicKeyTokenMapper::class);
		$before = $this->countSessions();
		$token = $this->createToken(null);
		$token->setLastActivity(time() - 30 * 60);
		$token = $mapper->insert($token);

		try {
			$this->assertSame([$before[0], $before[1], $before[2] + 1, $before[3] + 1], $this->countSessions());
		} finally {
			$mapper->delete($token);
		}
	}

	private function createToken(?int $loginId): PublicKeyToken {
		$token = new PublicKeyToken();
		$token->setUid('active-sessions-test');
		$token->setLoginName('active-sessions-test');
		$token->setName('Firefox');
		$token->setToken(hash('sha512', random_bytes(16)));
		$token->setType(IToken::TEMPORARY_TOKEN);
		$token->setRemember(IToken::REMEMBER);
		$token->setLastActivity(time());
		$token->setLastCheck(time());
		$token->setVersion(PublicKeyToken::VERSION);
		$token->setLoginId($loginId);
		return $token;
	}

	/**
	 * @return list<int> The active sessions per time frame
	 */
	private function countSessions(): array {
		return array_map(fn (Metric $metric): int => (int)$metric->value, iterator_to_array($this->getExporter()->metrics(), false));
	}
}
