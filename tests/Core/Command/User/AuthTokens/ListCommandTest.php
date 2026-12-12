<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Command\User\AuthTokens;

use OC\Authentication\Token\IProvider;
use OC\Authentication\Token\TokenScopes;
use OC\Core\Command\User\AuthTokens\ListCommand;
use OCA\Files\TokenScopes as FilesTokenScopes;
use OCP\Authentication\Token\IToken;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class ListCommandTest extends TestCase {
	public static function plainScopes(): array {
		return [
			'legacy' => [
				[IToken::SCOPE_FILESYSTEM => true, IToken::SCOPE_SKIP_PASSWORD_VALIDATION => true],
				'filesystem, password-unconfirmable',
			],
			'scoped' => [
				[IToken::SCOPE_FILESYSTEM => true, TokenScopes::KEY => [FilesTokenScopes::FILES_READ, FilesTokenScopes::FILES_WRITE]],
				'filesystem, scopes: files:files:read files:files:write',
			],
			'empty scopes' => [
				[IToken::SCOPE_FILESYSTEM => false, TokenScopes::KEY => []],
				'scopes: none',
			],
		];
	}

	#[DataProvider('plainScopes')]
	public function testPlainOutputShowsScopes(array $scope, string $expected): void {
		$command = new ListCommand($this->createMock(IUserManager::class), $this->createMock(IProvider::class), new TokenScopes());

		$token = $command->formatTokenForPlainOutput([
			'scope' => $scope,
			'lastActivity' => 0,
			'type' => IToken::PERMANENT_TOKEN,
			'expires' => null,
			'maxExpires' => null,
		]);

		$this->assertSame($expected, $token['scope']);
	}

	public static function plainExpires(): array {
		return [
			'never' => [null, ''],
			'zero' => [0, ''],
			'set' => [1767225600, '2026-01-01T00:00:00+00:00'],
		];
	}

	#[DataProvider('plainExpires')]
	public function testPlainOutputShowsExpires(?int $expires, string $expected): void {
		$command = new ListCommand($this->createMock(IUserManager::class), $this->createMock(IProvider::class), new TokenScopes());

		$token = $command->formatTokenForPlainOutput([
			'scope' => [],
			'lastActivity' => 0,
			'type' => IToken::PERMANENT_TOKEN,
			'expires' => $expires,
			'maxExpires' => $expires,
		]);

		$this->assertSame($expected, $token['expires']);
		$this->assertSame($expected, $token['maxExpires']);
	}
}
