<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CardDAV;

use OCA\DAV\CardDAV\Card;
use OCA\DAV\CardDAV\Plugin;
use Sabre\DAV\Server;
use Sabre\DAV\SimpleCollection;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Test\TestCase;

class PluginTest extends TestCase {
	private const VCARD = "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:test\r\nFN:Test\r\nEND:VCARD\r\n";

	private function sendAddressBookQuery(string $prop): Response {
		$card = $this->createMock(Card::class);
		$card->method('getName')->willReturn('card.vcf');
		$card->method('get')->willReturn(self::VCARD);
		$card->method('getETag')->willReturn('"etag"');
		$card->method('getVersion')->willReturn('3.0');

		$server = new Server(new SimpleCollection('root', [new SimpleCollection('book', [$card])]));
		$server->setBaseUri('/');
		$server->addPlugin(new Plugin());

		$request = new Request('REPORT', '/book', ['Depth' => '1', 'Content-Type' => 'application/xml'],
			'<?xml version="1.0"?><c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav"><d:prop><d:getetag/>' . $prop . '</d:prop></c:addressbook-query>');
		$response = new Response();
		$server->httpRequest = $request;
		$server->httpResponse = $response;
		$server->invokeMethod($request, $response, false);

		return $response;
	}

	public function testAddressBookQueryWithoutAddressData(): void {
		$response = $this->sendAddressBookQuery('');

		$this->assertSame(207, $response->getStatus());
		$this->assertStringContainsString('<d:href>/book/card.vcf</d:href>', $response->getBodyAsString());
		$this->assertStringContainsString('<d:getetag>&quot;etag&quot;</d:getetag>', $response->getBodyAsString());
		$this->assertStringNotContainsString('address-data', $response->getBodyAsString());
	}

	public function testAddressBookQueryWithAddressData(): void {
		$response = $this->sendAddressBookQuery('<c:address-data/>');

		$this->assertSame(207, $response->getStatus());
		$this->assertStringContainsString('FN:Test', $response->getBodyAsString());
	}
}
