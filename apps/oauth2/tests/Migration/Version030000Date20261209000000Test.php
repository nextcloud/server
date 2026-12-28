<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OAuth2\Tests\Migration;

use OC\Authentication\Token\IProvider;
use OC\Authentication\Token\PublicKeyTokenMapper;
use OC\Authentication\Token\TokenOrigin;
use OCA\OAuth2\Db\AccessToken;
use OCA\OAuth2\Db\AccessTokenMapper;
use OCA\OAuth2\Migration\Version030000Date20261209000000;
use OCP\Authentication\Token\IToken;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
final class Version030000Date20261209000000Test extends TestCase {
	private const int CLIENT_ID = 4242;

	private IProvider $tokenProvider;

	private PublicKeyTokenMapper $tokenMapper;

	private AccessTokenMapper $accessTokenMapper;

	/** @var list<int> */
	private array $tokenIds = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->tokenProvider = Server::get(IProvider::class);
		$this->tokenMapper = Server::get(PublicKeyTokenMapper::class);
		$this->accessTokenMapper = Server::get(AccessTokenMapper::class);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->accessTokenMapper->deleteByClientId(self::CLIENT_ID);
		foreach ($this->tokenIds as $tokenId) {
			$this->tokenProvider->invalidateTokenById('origin-test-user', $tokenId);
		}
		parent::tearDown();
	}

	public function testSetsOriginOfOAuthTokensOnly(): void {
		$oauth = $this->createToken('oauthtokentokentokentoken', null);
		$known = $this->createToken('knowntokentokentokentoken', TokenOrigin::Client);
		$other = $this->createToken('othertokentokentokentoken', null);
		$this->linkToClient($oauth->getId(), 'oauthcode');
		$this->linkToClient($known->getId(), 'knowncode');

		$migration = new Version030000Date20261209000000(Server::get(IDBConnection::class));
		$migration->postSchemaChange($this->createMock(IOutput::class), fn (): ISchemaWrapper => $this->createMock(ISchemaWrapper::class), []);

		$this->assertSame(TokenOrigin::OAuth2->value, $this->tokenMapper->getTokenById($oauth->getId())->getOrigin());
		$this->assertSame(TokenOrigin::Client->value, $this->tokenMapper->getTokenById($known->getId())->getOrigin());
		$this->assertNull($this->tokenMapper->getTokenById($other->getId())->getOrigin());
	}

	private function createToken(string $token, ?TokenOrigin $origin): IToken {
		$created = $this->tokenProvider->generateToken($token, 'origin-test-user', 'origin-test-user', null, 'test', IToken::PERMANENT_TOKEN, origin: $origin);
		$this->tokenIds[] = $created->getId();
		return $created;
	}

	private function linkToClient(int $tokenId, string $code): void {
		$accessToken = new AccessToken();
		$accessToken->clientId = self::CLIENT_ID;
		$accessToken->tokenId = $tokenId;
		$accessToken->encryptedToken = 'encrypted';
		$accessToken->hashedCode = hash('sha512', $code);

		$this->accessTokenMapper->insert($accessToken);
	}
}
