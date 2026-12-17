<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CardDAV;

use OCA\DAV\CardDAV\AddressBook;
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
		$card = $this->createCard('card.vcf', self::VCARD);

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

	public function testAddressBookQueryLoadsOnlyMatchingCards(): void {
		$card = $this->createCard('b.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:b\r\nFN:Bob\r\nEMAIL:bob@example.com\r\nEND:VCARD\r\n");

		$addressBook = $this->createMock(AddressBook::class);
		$addressBook->method('getName')->willReturn('book');
		$addressBook->expects($this->once())
			->method('addressBookQuery')
			->with($this->callback(fn (array $filters): bool => $filters[0]['name'] === 'EMAIL'), 'anyof', 10)
			->willReturn(['b.vcf']);
		$addressBook->expects($this->once())
			->method('getMultipleChildren')
			->with(['b.vcf'])
			->willReturn([$card]);
		$addressBook->expects($this->never())
			->method('getChildren');

		$server = new Server(new SimpleCollection('root', [$addressBook]));
		$server->setBaseUri('/');
		$server->addPlugin(new Plugin());

		$request = new Request('REPORT', '/book', ['Depth' => '1', 'Content-Type' => 'application/xml'],
			'<?xml version="1.0"?>'
			. '<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">'
			. '<d:prop><d:getetag/><c:address-data/></d:prop>'
			. '<c:filter><c:prop-filter name="EMAIL"><c:text-match>bob</c:text-match></c:prop-filter></c:filter>'
			. '<c:limit><c:nresults>10</c:nresults></c:limit>'
			. '</c:addressbook-query>');
		$response = new Response();
		$server->httpRequest = $request;
		$server->httpResponse = $response;
		$server->invokeMethod($request, $response, false);

		$this->assertSame(207, $response->getStatus());
		$body = $response->getBodyAsString();
		$this->assertStringContainsString('<d:href>/book/b.vcf</d:href>', $body);
		$this->assertStringContainsString('EMAIL:bob@example.com', $body);
	}

	public function testAddressBookQueryFiltersCardsOfOtherCollections(): void {
		$alice = $this->createCard('a.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:a\r\nFN:Alice\r\nEMAIL:alice@example.com\r\nEND:VCARD\r\n");
		$bob = $this->createCard('b.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:b\r\nFN:Bob\r\nEMAIL:bob@example.com\r\nEND:VCARD\r\n");

		$server = new Server(new SimpleCollection('root', [new SimpleCollection('book', [$alice, $bob])]));
		$server->setBaseUri('/');
		$server->addPlugin(new Plugin());

		$request = new Request('REPORT', '/book', ['Depth' => '1', 'Content-Type' => 'application/xml'],
			'<?xml version="1.0"?>'
			. '<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">'
			. '<d:prop><d:getetag/><c:address-data/></d:prop>'
			. '<c:filter><c:prop-filter name="EMAIL"><c:text-match>BOB</c:text-match></c:prop-filter></c:filter>'
			. '</c:addressbook-query>');
		$response = new Response();
		$server->httpRequest = $request;
		$server->httpResponse = $response;
		$server->invokeMethod($request, $response, false);

		$this->assertSame(207, $response->getStatus());
		$body = $response->getBodyAsString();
		$this->assertStringContainsString('<d:href>/book/b.vcf</d:href>', $body);
		$this->assertStringNotContainsString('/book/a.vcf', $body);
	}

	private function createCard(string $name, string $data): Card {
		$card = $this->createMock(Card::class);
		$card->method('getName')->willReturn($name);
		$card->method('get')->willReturn($data);
		$card->method('getETag')->willReturn('"etag"');
		$card->method('getVersion')->willReturn('3.0');
		$card->method('getProperties')->willReturn([]);
		return $card;
	}
}
