<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Authentication\Token;

use OC\Authentication\Token\PublicKeyToken;
use OC\Authentication\Token\TokenScopes;
use OCP\Authentication\Token\IToken;
use Test\TestCase;

class PublicKeyTokenTest extends TestCase {
	public function testSetScopeAsArray(): void {
		$scope = [IToken::SCOPE_FILESYSTEM => false];
		$token = new PublicKeyToken();
		$token->setScope($scope);
		$this->assertEquals(json_encode($scope), $token->getScope());
		$this->assertEquals($scope, $token->getScopeAsArray());
	}

	public function testDefaultScope(): void {
		$scope = [IToken::SCOPE_FILESYSTEM => true];
		$token = new PublicKeyToken();
		$this->assertEquals($scope, $token->getScopeAsArray());
	}

	public function testUnreadableScopeIsNotFullAccess(): void {
		$token = PublicKeyToken::fromRow(['scope' => '{"scopes":["dav:cal']);

		$this->assertSame([IToken::SCOPE_FILESYSTEM => false, TokenScopes::KEY => []], $token->getScopeAsArray());
	}

	public function testUnencodableScopeIsNotStored(): void {
		$token = new PublicKeyToken();

		$this->expectException(\JsonException::class);
		$token->setScope([TokenScopes::KEY => ["x:\xff"]]);
	}

	public function testSetNameScrubsInvalidUtf8(): void {
		$token = new PublicKeyToken();
		$token->setName("Spy\xff");

		$this->assertTrue(mb_check_encoding($token->getName(), 'UTF-8'));
		$this->assertStringStartsWith('Spy', $token->getName());
	}

	public function testSetNameKeepsValidUtf8(): void {
		$token = new PublicKeyToken();
		$token->setName('Müller’s iPhone');

		$this->assertSame('Müller’s iPhone', $token->getName());
	}

	public function testStoredInvalidNameSerializesToJson(): void {
		$token = PublicKeyToken::fromRow(['id' => 1, 'name' => "Spy\xff", 'type' => IToken::PERMANENT_TOKEN]);

		$this->assertIsString(json_encode($token->jsonSerialize(), JSON_THROW_ON_ERROR));
	}
}
