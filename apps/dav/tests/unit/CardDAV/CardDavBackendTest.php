<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\CardDAV;

use OC\KnownUser\KnownUserService;
use OC\Search\Filter\DateTimeFilter;
use OCA\DAV\CalDAV\Federation\FederationSharingService;
use OCA\DAV\CalDAV\Proxy\ProxyMapper;
use OCA\DAV\CardDAV\AddressBook;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\Sharing\Backend;
use OCA\DAV\CardDAV\Sharing\Service;
use OCA\DAV\Connector\Sabre\Principal;
use OCA\DAV\DAV\CustomPropertiesBackend;
use OCA\DAV\DAV\CustomPropertiesService;
use OCA\DAV\DAV\RemoteUserPrincipalBackend;
use OCA\DAV\DAV\Sharing\SharingMapper;
use OCA\DAV\Exception\UidConflict;
use OCP\Accounts\IAccountManager;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Server;
use OCP\Share\IManager as ShareManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\PropPatch;
use Sabre\DAV\Xml\Property\Complex;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Property\Text;
use Test\TestCase;
use function time;

/**
 * Class CardDavBackendTest
 *
 *
 * @package OCA\DAV\Tests\unit\CardDAV
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class CardDavBackendTest extends TestCase {
	private Principal&MockObject $principal;
	private IUserManager&MockObject $userManager;
	private IGroupManager&MockObject $groupManager;
	private IEventDispatcher&MockObject $dispatcher;
	private IConfig&MockObject $config;
	private IAppConfig&MockObject $appConfig;
	private RemoteUserPrincipalBackend&MockObject $remoteUserPrincipalBackend;
	private FederationSharingService&MockObject $federationSharingService;
	private Backend $sharingBackend;
	private IDBConnection $db;
	private CardDavBackend $backend;
	private string $dbCardsTable = 'cards';
	private string $dbCardsPropertiesTable = 'cards_properties';

	public const UNIT_TEST_USER = 'principals/users/carddav-unit-test';
	public const UNIT_TEST_USER1 = 'principals/users/carddav-unit-test1';
	public const UNIT_TEST_GROUP = 'principals/groups/carddav-unit-test-group';

	private $vcardTest0 = 'BEGIN:VCARD' . PHP_EOL
		. 'VERSION:3.0' . PHP_EOL
		. 'PRODID:-//Sabre//Sabre VObject 4.1.2//EN' . PHP_EOL
		. 'UID:Test' . PHP_EOL
		. 'FN:Test' . PHP_EOL
		. 'N:Test;;;;' . PHP_EOL
		. 'END:VCARD';

	private $vcardTest1 = 'BEGIN:VCARD' . PHP_EOL
		. 'VERSION:3.0' . PHP_EOL
		. 'PRODID:-//Sabre//Sabre VObject 4.1.2//EN' . PHP_EOL
		. 'UID:Test2' . PHP_EOL
		. 'FN:Test2' . PHP_EOL
		. 'N:Test2;;;;' . PHP_EOL
		. 'END:VCARD';

	private $vcardTest2 = 'BEGIN:VCARD' . PHP_EOL
		. 'VERSION:3.0' . PHP_EOL
		. 'PRODID:-//Sabre//Sabre VObject 4.1.2//EN' . PHP_EOL
		. 'UID:Test3' . PHP_EOL
		. 'FN:Test3' . PHP_EOL
		. 'N:Test3;;;;' . PHP_EOL
		. 'END:VCARD';

	private $vcardTestNoUID = 'BEGIN:VCARD' . PHP_EOL
		. 'VERSION:3.0' . PHP_EOL
		. 'PRODID:-//Sabre//Sabre VObject 4.1.2//EN' . PHP_EOL
		. 'FN:TestNoUID' . PHP_EOL
		. 'N:TestNoUID;;;;' . PHP_EOL
		. 'END:VCARD';

	protected function setUp(): void {
		parent::setUp();

		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->principal = $this->getMockBuilder(Principal::class)
			->setConstructorArgs([
				$this->userManager,
				$this->groupManager,
				$this->createMock(IAccountManager::class),
				$this->createMock(ShareManager::class),
				$this->createMock(IUserSession::class),
				$this->createMock(IAppManager::class),
				$this->createMock(ProxyMapper::class),
				$this->createMock(KnownUserService::class),
				$this->config,
				$this->createMock(IFactory::class)
			])
			->onlyMethods(['getPrincipalByPath', 'getPrincipalPropertiesByPath', 'getGroupMembership', 'findByUri'])
			->getMock();
		$this->principal->method('getPrincipalByPath')
			->willReturn([
				'uri' => 'principals/best-friend',
				'{DAV:}displayname' => 'User\'s displayname',
			]);
		$this->principal->method('getPrincipalPropertiesByPath')
			->willReturnCallback(static fn (string $path): array => ['uri' => $path]);
		$this->principal->method('getGroupMembership')
			->withAnyParameters()
			->willReturn([self::UNIT_TEST_GROUP]);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->remoteUserPrincipalBackend = $this->createMock(RemoteUserPrincipalBackend::class);
		$this->federationSharingService = $this->createMock(FederationSharingService::class);

		$this->db = Server::get(IDBConnection::class);
		$this->sharingBackend = new Backend($this->userManager,
			$this->groupManager,
			$this->principal,
			$this->remoteUserPrincipalBackend,
			$this->createMock(ICacheFactory::class),
			new Service(new SharingMapper($this->db)),
			$this->federationSharingService,
			$this->createMock(LoggerInterface::class),
			$this->createConfiguredMock(ShareManager::class, [
				'shareApiEnabled' => true,
				'allowGroupSharing' => true,
			]),
			$this->createMock(IUserSession::class),
		);

		$this->backend = $this->createBackend();
		// start every test with a empty cards_properties and cards table
		$query = $this->db->getQueryBuilder();
		$query->delete('cards_properties')->executeStatement();
		$query = $this->db->getQueryBuilder();
		$query->delete('cards')->executeStatement();

		$this->principal->method('getGroupMembership')
			->withAnyParameters()
			->willReturn([self::UNIT_TEST_GROUP]);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		foreach ($books as $book) {
			$this->backend->deleteAddressBook($book['id']);
		}
	}

	/**
	 * A fresh instance starts with an empty in-memory etag cache, like a
	 * subsequent request or background job would.
	 */
	private function createBackend(): CardDavBackend {
		return new CardDavBackend($this->db,
			$this->principal,
			$this->userManager,
			$this->dispatcher,
			$this->sharingBackend,
			$this->config,
			Server::get(CustomPropertiesService::class),
			$this->appConfig,
		);
	}

	/**
	 * @return \ArrayObject<int, CriticalActionPerformedEvent>
	 */
	private function captureAuditEvents(): \ArrayObject {
		$auditEvents = new \ArrayObject();
		$this->dispatcher->method('dispatchTyped')
			->willReturnCallback(function (object $event) use ($auditEvents): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					$auditEvents[] = $event;
				}
			});
		return $auditEvents;
	}

	private function countChanges(int $addressBookId): int {
		$query = $this->db->getQueryBuilder();
		$query->select($query->func()->count('*'))
			->from('addressbookchanges')
			->where($query->expr()->eq('addressbookid', $query->createNamedParameter($addressBookId)));
		$result = $query->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}

	private function getSyncToken(int $addressBookId): int {
		$query = $this->db->getQueryBuilder();
		$query->select('synctoken')
			->from('addressbooks')
			->where($query->expr()->eq('id', $query->createNamedParameter($addressBookId)));
		$result = $query->executeQuery();
		$syncToken = (int)$result->fetchOne();
		$result->closeCursor();

		return $syncToken;
	}

	protected function tearDown(): void {
		if (is_null($this->backend)) {
			return;
		}

		$this->principal->method('getGroupMembership')
			->withAnyParameters()
			->willReturn([self::UNIT_TEST_GROUP]);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		foreach ($books as $book) {
			$this->backend->deleteAddressBook($book['id']);
		}

		parent::tearDown();
	}

	private function insertProperty(string $userId, string $path, string $name, mixed $value): void {
		$type = CustomPropertiesBackend::PROPERTY_TYPE_STRING;
		if (is_object($value)) {
			$type = CustomPropertiesBackend::PROPERTY_TYPE_OBJECT;
			$value = str_replace(chr(0), '\x00', serialize($value));
		}

		$query = $this->db->getQueryBuilder();
		$query->insert('properties')
			->values([
				'userid' => $query->createNamedParameter($userId),
				'propertypath' => $query->createNamedParameter($path),
				'propertyname' => $query->createNamedParameter($name),
				'propertyvalue' => $query->createNamedParameter($value),
				'valuetype' => $query->createNamedParameter($type, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	private function deleteProperties(string ...$userIds): void {
		$query = $this->db->getQueryBuilder();
		$query->delete('properties')
			->where($query->expr()->in('userid', $query->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)))
			->executeStatement();
	}

	/**
	 * Creates an address book of UNIT_TEST_USER shared with UNIT_TEST_USER1 and one owned by UNIT_TEST_USER1
	 */
	private function createSharedAndOwnAddressBooks(): void {
		$this->userManager->method('userExists')
			->willReturn(true);

		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'sharer-book', ['{DAV:}displayname' => 'Shared']);
		$this->backend->createAddressBook(self::UNIT_TEST_USER1, 'sharee-book', ['{DAV:}displayname' => 'Own']);
		$sharerBook = new AddressBook($this->backend, $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER)[0], $this->createMock(IL10N::class));
		$this->backend->updateShares($sharerBook, [['href' => 'principal:' . self::UNIT_TEST_USER1]], []);
	}

	private function deleteSharedAndOwnAddressBooks(): void {
		foreach ($this->backend->getUsersOwnAddressBooks(self::UNIT_TEST_USER1) as $book) {
			$this->backend->deleteAddressBook($book['id']);
		}
		$this->deleteProperties('carddav-unit-test', 'carddav-unit-test1');
	}

	/**
	 * @param array[] $addressBooks
	 * @return array<string, array>
	 */
	private function indexByUri(array $addressBooks): array {
		$indexed = [];
		foreach ($addressBooks as $addressBook) {
			$indexed[$addressBook['uri']] = $addressBook;
		}
		return $indexed;
	}

	public function testGetAddressBooksAddsAdditionalProperties(): void {
		$enabledKey = '{http://owncloud.org/ns}enabled';
		$displayNameKey = '{DAV:}displayname';
		$sharedPath = 'addressbooks/users/carddav-unit-test1/sharer-book_shared_by_carddav-unit-test';
		$ownPath = 'addressbooks/users/carddav-unit-test1/sharee-book';

		$this->createSharedAndOwnAddressBooks();
		try {
			// a sharee can override the display name, unlisted properties are never applied
			$this->insertProperty('carddav-unit-test1', $sharedPath, $enabledKey, '0');
			$this->insertProperty('carddav-unit-test1', $sharedPath, $displayNameKey, 'Renamed');
			$this->insertProperty('carddav-unit-test1', $sharedPath, '{abc}def', 'unlisted');
			// on own address books, stored properties never override the display name
			$this->insertProperty('carddav-unit-test1', $ownPath, $enabledKey, '0');
			$this->insertProperty('carddav-unit-test1', $ownPath, $displayNameKey, 'Stored');
			// properties stored by other users or on cards are not applied
			$this->insertProperty('carddav-unit-test', $ownPath, $enabledKey, '1');
			$this->insertProperty('carddav-unit-test1', $sharedPath . '/card.vcf', $enabledKey, '1');

			$books = $this->indexByUri($this->backend->getAddressBooksForUser(self::UNIT_TEST_USER1));
			$this->assertCount(2, $books);

			$shared = $books['sharer-book_shared_by_carddav-unit-test'];
			$this->assertSame('0', $shared[$enabledKey]);
			$this->assertSame('Renamed', $shared[$displayNameKey]);
			$this->assertArrayNotHasKey('{abc}def', $shared);

			$own = $books['sharee-book'];
			$this->assertSame('0', $own[$enabledKey]);
			$this->assertSame('Own', $own[$displayNameKey]);

			$ownBooks = $this->backend->getUsersOwnAddressBooks(self::UNIT_TEST_USER1);
			$this->assertCount(1, $ownBooks);
			$this->assertSame('0', $ownBooks[0][$enabledKey]);
			$this->assertSame('0', $this->backend->getAddressBooksByUri(self::UNIT_TEST_USER1, 'sharee-book')[$enabledKey]);

			// the sharer's view of the address book is not affected
			$sharerBooks = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
			$this->assertArrayNotHasKey($enabledKey, $sharerBooks[0]);
			$this->assertSame('Shared', $sharerBooks[0][$displayNameKey]);
		} finally {
			$this->deleteSharedAndOwnAddressBooks();
		}
	}

	public function testGetAddressBooksIgnoresInvalidAdditionalProperties(): void {
		$enabledKey = '{http://owncloud.org/ns}enabled';
		$displayNameKey = '{DAV:}displayname';
		$sharedPath = 'addressbooks/users/carddav-unit-test1/sharer-book_shared_by_carddav-unit-test';
		$ownPath = 'addressbooks/users/carddav-unit-test1/sharee-book';

		$this->createSharedAndOwnAddressBooks();
		try {
			$this->insertProperty('carddav-unit-test1', $sharedPath, $displayNameKey, new Complex('<x/>'));
			$this->insertProperty('carddav-unit-test1', $ownPath, $enabledKey, new Complex('<x/>'));

			$books = $this->indexByUri($this->backend->getAddressBooksForUser(self::UNIT_TEST_USER1));

			$this->assertStringStartsWith('Shared', $books['sharer-book_shared_by_carddav-unit-test'][$displayNameKey]);
			$this->assertArrayNotHasKey($enabledKey, $books['sharee-book']);
		} finally {
			$this->deleteSharedAndOwnAddressBooks();
		}
	}

	public function testGetSystemAddressBookForUserAppliesUsersEnabledState(): void {
		$enabledKey = '{http://owncloud.org/ns}enabled';
		$createdId = null;
		if ($this->backend->getAddressBooksByUri('principals/system/system', 'system') === null) {
			$createdId = $this->backend->createAddressBook('principals/system/system', 'system', []);
		}

		try {
			$this->insertProperty('carddav-unit-test', 'addressbooks/users/carddav-unit-test/z-server-generated--system', $enabledKey, '0');
			$this->insertProperty('carddav-unit-test1', 'addressbooks/users/carddav-unit-test1/z-server-generated--system', $enabledKey, '1');
			$this->insertProperty('carddav-unit-test2', 'addressbooks/users/carddav-unit-test2/z-server-generated--system', $enabledKey, new Complex('<x/>'));

			$addressBook = $this->backend->getSystemAddressBookForUser(self::UNIT_TEST_USER);
			$this->assertSame('system', $addressBook['uri']);
			$this->assertSame('0', $addressBook[$enabledKey]);

			$this->assertSame('1', $this->backend->getSystemAddressBookForUser(self::UNIT_TEST_USER1)[$enabledKey]);
			$this->assertArrayNotHasKey($enabledKey, $this->backend->getSystemAddressBookForUser('principals/users/carddav-unit-test2'));
			$this->assertArrayNotHasKey($enabledKey, $this->backend->getSystemAddressBookForUser('principals/users/carddav-unit-test3'));
		} finally {
			$this->deleteProperties('carddav-unit-test', 'carddav-unit-test1', 'carddav-unit-test2');
			if ($createdId !== null) {
				$this->backend->deleteAddressBook($createdId);
			}
		}
	}

	public function testGetAdditionalPropertiesForCards(): void {
		$favorite = '{http://nextcloud.com/ns}favorite';
		$path = 'addressbooks/users/carddav-unit-test/contacts';
		$longUri = str_repeat('a', 250) . '.vcf';
		try {
			$this->insertProperty('carddav-unit-test', $path . '/a.vcf', $favorite, '1');
			// stored, but not readable
			$this->insertProperty('carddav-unit-test', $path . '/a.vcf', '{http://owncloud.org/ns}foo', '1');
			$this->insertProperty('carddav-unit-test', sha1($path . '/' . $longUri), $favorite, '1');
			// properties of other users, other address books and the address book itself are not loaded
			$this->insertProperty('carddav-unit-test1', $path . '/b.vcf', $favorite, '1');
			$this->insertProperty('carddav-unit-test', $path . '-other/b.vcf', $favorite, '1');
			$this->insertProperty('carddav-unit-test', $path, '{http://owncloud.org/ns}enabled', '0');

			$properties = $this->backend->getAdditionalPropertiesForCards('carddav-unit-test', $path, ['a.vcf', 'b.vcf', $longUri]);
			ksort($properties);

			$this->assertSame([
				'a.vcf' => [$favorite => '1'],
				$longUri => [$favorite => '1'],
			], $properties);
		} finally {
			$this->deleteProperties('carddav-unit-test', 'carddav-unit-test1');
		}
	}

	private static function propFilter(string $name, array $textMatches = [], bool $isNotDefined = false, string $test = 'anyof', array $paramFilters = []): array {
		return [
			'name' => $name,
			'test' => $test,
			'is-not-defined' => $isNotDefined,
			'param-filters' => $paramFilters,
			'text-matches' => $textMatches,
		];
	}

	private static function textMatch(string $value, string $matchType = 'contains', bool $negate = false): array {
		return [
			'negate-condition' => $negate,
			'collation' => 'i;unicode-casemap',
			'value' => $value,
			'match-type' => $matchType,
		];
	}

	private function createQueryCards(): int {
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'query', []);
		$bookId = (int)$this->backend->getAddressBooksByUri(self::UNIT_TEST_USER, 'query')['id'];
		$this->backend->createCard($bookId, 'alice.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:alice\r\nFN:Alice Müller\r\nEMAIL:alice@example.com\r\nTEL;TYPE=CELL:+491234\r\nEND:VCARD\r\n");
		$this->backend->createCard($bookId, 'bob.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:bob\r\nFN:Bob Builder\r\nEMAIL:bob@example.org\r\nNOTE:" . str_repeat('x', 300) . "needle\r\nX-CUSTOM:custom-value\r\nEND:VCARD\r\n");
		$this->backend->createCard($bookId, 'carol.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:carol\r\nFN:Carol\r\nTEL;TYPE=HOME:+499876\r\nEND:VCARD\r\n");
		return $bookId;
	}

	public static function addressBookQueryProvider(): array {
		return [
			'no filters' => [[], 'anyof', ['alice.vcf', 'bob.vcf', 'carol.vcf']],
			'contains' => [[self::propFilter('EMAIL', [self::textMatch('example.com')])], 'anyof', ['alice.vcf']],
			'case-insensitive' => [[self::propFilter('EMAIL', [self::textMatch('EXAMPLE')])], 'anyof', ['alice.vcf', 'bob.vcf']],
			'case-insensitive non-ascii' => [[self::propFilter('FN', [self::textMatch('MÜLLER')])], 'anyof', ['alice.vcf']],
			'starts-with' => [[self::propFilter('FN', [self::textMatch('bob', 'starts-with')])], 'anyof', ['bob.vcf']],
			'equals' => [[self::propFilter('FN', [self::textMatch('carol', 'equals')])], 'anyof', ['carol.vcf']],
			'ends-with' => [[self::propFilter('EMAIL', [self::textMatch('.org', 'ends-with')])], 'anyof', ['bob.vcf']],
			'match after the cut of the index' => [[self::propFilter('NOTE', [self::textMatch('needle', 'ends-with')])], 'anyof', ['bob.vcf']],
			'defined' => [[self::propFilter('EMAIL')], 'anyof', ['alice.vcf', 'bob.vcf']],
			'not defined' => [[self::propFilter('EMAIL', [], true)], 'anyof', ['carol.vcf']],
			'negated' => [[self::propFilter('FN', [self::textMatch('o', 'contains', true)])], 'anyof', ['alice.vcf']],
			'not indexed property' => [[self::propFilter('X-CUSTOM', [self::textMatch('custom')])], 'anyof', ['bob.vcf']],
			'param-filter' => [[self::propFilter('TEL', [], false, 'anyof', [['name' => 'TYPE', 'is-not-defined' => false, 'text-match' => self::textMatch('cell')]])], 'anyof', ['alice.vcf']],
			'text-matches all of' => [[self::propFilter('EMAIL', [self::textMatch('bob'), self::textMatch('.org', 'ends-with')], false, 'allof')], 'anyof', ['bob.vcf']],
			'any of' => [[self::propFilter('EMAIL', [self::textMatch('example.com')]), self::propFilter('FN', [self::textMatch('carol', 'equals')])], 'anyof', ['alice.vcf', 'carol.vcf']],
			'any of with a not indexed filter' => [[self::propFilter('EMAIL', [self::textMatch('example.com')]), self::propFilter('X-CUSTOM')], 'anyof', ['alice.vcf', 'bob.vcf']],
			'all of' => [[self::propFilter('EMAIL', [self::textMatch('example')]), self::propFilter('FN', [self::textMatch('alice', 'starts-with')])], 'allof', ['alice.vcf']],
			'all of with a not indexed filter' => [[self::propFilter('EMAIL'), self::propFilter('X-CUSTOM', [], true)], 'allof', ['alice.vcf']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'addressBookQueryProvider')]
	public function testAddressBookQuery(array $filters, string $test, array $expected): void {
		$bookId = $this->createQueryCards();

		$this->assertSame($expected, $this->backend->addressBookQuery($bookId, $filters, $test));
	}

	public function testAddressBookQueryLimit(): void {
		$bookId = $this->createQueryCards();

		$this->assertSame(['alice.vcf'], $this->backend->addressBookQuery($bookId, [self::propFilter('EMAIL')], 'anyof', 1));
	}

	public function testAddressBookQueryUsesPropertyIndex(): void {
		$bookId = $this->createQueryCards();
		$query = $this->db->getQueryBuilder();
		$query->delete('cards_properties')
			->where($query->expr()->eq('addressbookid', $query->createNamedParameter($bookId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('name', $query->createNamedParameter('EMAIL')))
			->executeStatement();

		// bob's vCard still matches, but the index no longer lists the card as a candidate
		$this->assertSame([], $this->backend->addressBookQuery($bookId, [self::propFilter('EMAIL', [self::textMatch('bob')])]));
	}

	public function testAddressBookQueryReadsAllBatches(): void {
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'query', []);
		$bookId = (int)$this->backend->getAddressBooksByUri(self::UNIT_TEST_USER, 'query')['id'];
		$expected = [];
		for ($i = 0; $i < 501; $i++) {
			$uri = sprintf('card%03d.vcf', $i);
			$this->backend->createCard($bookId, $uri, "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:$i\r\nFN:Card $i\r\nEND:VCARD\r\n");
			$expected[] = $uri;
		}

		$this->assertSame($expected, $this->backend->addressBookQuery($bookId, [self::propFilter('FN', [self::textMatch('card', 'starts-with')])]));
	}

	public function testAddressBookOperations(): void {
		// create a new address book
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);

		$this->assertEquals(1, $this->backend->getAddressBooksForUserCount(self::UNIT_TEST_USER));
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$this->assertEquals(1, count($books));
		$this->assertEquals('Example', $books[0]['{DAV:}displayname']);
		$this->assertEquals('User\'s displayname', $books[0]['{http://nextcloud.com/ns}owner-displayname']);

		// update its display name
		$patch = new PropPatch([
			'{DAV:}displayname' => 'Unit test',
			'{urn:ietf:params:xml:ns:carddav}addressbook-description' => 'Addressbook used for unit testing'
		]);
		$this->backend->updateAddressBook($books[0]['id'], $patch);
		$patch->commit();
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$this->assertEquals(1, count($books));
		$this->assertEquals('Unit test', $books[0]['{DAV:}displayname']);
		$this->assertEquals('Addressbook used for unit testing', $books[0]['{urn:ietf:params:xml:ns:carddav}addressbook-description']);

		// delete the address book
		$this->backend->deleteAddressBook($books[0]['id']);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$this->assertEquals(0, count($books));
	}

	public function testAddressBookSharing(): void {
		$this->userManager->expects($this->any())
			->method('userExists')
			->willReturn(true);
		$this->groupManager->expects($this->any())
			->method('groupExists')
			->willReturn(true);
		$auditEvents = $this->captureAuditEvents();

		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$this->assertEquals(1, count($books));
		$addressBookId = (int)$books[0]['id'];
		$l = $this->createMock(IL10N::class);
		$addressBook = new AddressBook($this->backend, $books[0], $l);
		$this->backend->updateShares($addressBook, [
			[
				'href' => 'principal:' . self::UNIT_TEST_USER1,
			],
			[
				'href' => 'principal:' . self::UNIT_TEST_GROUP,
			]
		], []);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER1);
		$this->assertEquals(1, count($books));

		// delete the address book
		$this->backend->deleteAddressBook($books[0]['id']);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$this->assertEquals(0, count($books));

		$this->assertSame(['dav.addressbook.created', 'dav.addressbook_share.updated', 'dav.addressbook.deleted'], array_map(
			static fn (CriticalActionPerformedEvent $event): string => $event->getOperation(),
			$auditEvents->getArrayCopy(),
		));
		$this->assertSame([
			'addressBookId' => $addressBookId,
			'owner' => self::UNIT_TEST_USER,
			'uri' => 'Example',
		], $auditEvents[0]->getParameters());
		$this->assertSame([
			'addressBookId' => $addressBookId,
			'owner' => self::UNIT_TEST_USER,
			'added' => 'principal:' . self::UNIT_TEST_USER1 . ', principal:' . self::UNIT_TEST_GROUP,
			'removed' => '',
		], $auditEvents[1]->getParameters());
		$deletedParameters = $auditEvents[2]->getParameters();
		$sharees = explode(', ', $deletedParameters['sharees']);
		sort($sharees);
		$this->assertSame(['principal:' . self::UNIT_TEST_GROUP, 'principal:' . self::UNIT_TEST_USER1], $sharees);
		$this->assertSame($addressBookId, $deletedParameters['addressBookId']);
		$this->assertSame(self::UNIT_TEST_USER, $deletedParameters['owner']);
	}

	public function testSystemAddressBookSharesAreIgnored(): void {
		$this->userManager->method('userExists')
			->willReturn(true);
		$this->principal->method('findByUri')
			->willReturn(self::UNIT_TEST_USER1);
		$uri = $this->getUniqueID('system');
		$addressBookId = $this->backend->createAddressBook('principals/system/system', $uri, []);
		$addressBookInfo = $this->backend->getAddressBooksByUri('principals/system/system', $uri);
		$addressBook = new AddressBook($this->backend, $addressBookInfo, $this->createMock(IL10N::class));
		$this->backend->updateShares($addressBook, [['href' => 'principal:' . self::UNIT_TEST_USER1]], []);

		try {
			$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER1);
		} finally {
			$this->backend->deleteAddressBook($addressBookId);
		}

		$this->assertNotContains($addressBookId, array_map('intval', array_column($books, 'id')));
	}

	public function testCardOperations(): void {
		/** @var CardDavBackend&MockObject $backend */
		$backend = $this->getMockBuilder(CardDavBackend::class)
			->setConstructorArgs([$this->db, $this->principal, $this->userManager, $this->dispatcher, $this->sharingBackend, $this->config, Server::get(CustomPropertiesService::class), $this->appConfig])
			->onlyMethods(['updateProperties', 'purgeProperties'])
			->getMock();

		// create a new address book
		$backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$this->assertEquals(1, count($books));
		$bookId = (int)$books[0]['id'];

		$uri = $this->getUniqueID('card');
		// updateProperties is expected twice, once for createCard and once for updateCard
		$calls = [
			[$bookId, $uri, $this->vcardTest0],
			[$bookId, $uri, $this->vcardTest1],
		];
		$backend->expects($this->exactly(count($calls)))
			->method('updateProperties')
			->willReturnCallback(function () use (&$calls): void {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
			});

		$auditEvents = $this->captureAuditEvents();

		// create a card
		$backend->createCard($bookId, $uri, $this->vcardTest0);

		// get all the cards
		$cards = $backend->getCards($bookId);
		$this->assertEquals(1, count($cards));
		$this->assertEquals($this->vcardTest0, $cards[0]['carddata']);

		// get the cards
		$card = $backend->getCard($bookId, $uri);
		$this->assertNotNull($card);
		$this->assertArrayHasKey('id', $card);
		$this->assertArrayHasKey('uri', $card);
		$this->assertArrayHasKey('lastmodified', $card);
		$this->assertArrayHasKey('etag', $card);
		$this->assertArrayHasKey('size', $card);
		$this->assertEquals($this->vcardTest0, $card['carddata']);

		// update the card
		$backend->updateCard($bookId, $uri, $this->vcardTest1);
		$card = $backend->getCard($bookId, $uri);
		$this->assertEquals($this->vcardTest1, $card['carddata']);

		// delete the card
		$backend->expects($this->once())->method('purgeProperties')->with($bookId, $card['id']);
		$backend->deleteCard($bookId, $uri);
		$cards = $backend->getCards($bookId);
		$this->assertEquals(0, count($cards));

		$this->assertCount(3, $auditEvents);
		foreach (['created', 'updated', 'deleted'] as $i => $change) {
			$this->assertSame('dav.card.' . $change, $auditEvents[$i]->getOperation());
			$this->assertSame('Card "%s" in address book "%s" of "%s" was ' . $change, $auditEvents[$i]->getLogMessage());
			$this->assertSame([
				'cardUri' => $uri,
				'addressBookId' => $bookId,
				'owner' => self::UNIT_TEST_USER,
			], $auditEvents[$i]->getParameters());
		}
	}

	public function testCardsOfSystemAddressBookAreNotAuditLogged(): void {
		$bookId = $this->backend->createAddressBook('principals/system/system', 'system-test', []);
		$auditEvents = $this->captureAuditEvents();

		try {
			$this->backend->createCard($bookId, 'card.vcf', $this->vcardTest0);
			$this->backend->updateCard($bookId, 'card.vcf', $this->vcardTest1);
			$this->backend->deleteCard($bookId, 'card.vcf');
		} finally {
			$this->backend->deleteAddressBook($bookId);
		}

		$this->assertSame(['dav.addressbook.deleted'], array_map(
			static fn (CriticalActionPerformedEvent $event): string => $event->getOperation(),
			$auditEvents->getArrayCopy(),
		));
	}

	public function testMoveCardIsAuditLogged(): void {
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Source', []);
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Target', []);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$sourceBookId = (int)$books[0]['id'];
		$targetBookId = (int)$books[1]['id'];
		$this->backend->createCard($sourceBookId, 'card.vcf', $this->vcardTest0);
		$auditEvents = $this->captureAuditEvents();

		$this->assertTrue($this->backend->moveCard($sourceBookId, 'card.vcf', $targetBookId, 'moved.vcf'));

		$this->assertCount(1, $auditEvents);
		$this->assertSame('dav.card.moved', $auditEvents[0]->getOperation());
		$this->assertSame([
			'cardUri' => 'moved.vcf',
			'sourceAddressBookId' => $sourceBookId,
			'targetAddressBookId' => $targetBookId,
			'owner' => self::UNIT_TEST_USER,
		], $auditEvents[0]->getParameters());
	}

	public function testMultiCard(): void {
		$this->backend = $this->getMockBuilder(CardDavBackend::class)
			->setConstructorArgs([$this->db, $this->principal, $this->userManager, $this->dispatcher, $this->sharingBackend, $this->config, Server::get(CustomPropertiesService::class), $this->appConfig])
			->onlyMethods(['updateProperties'])
			->getMock();

		// create a new address book
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$this->assertEquals(1, count($books));
		$bookId = $books[0]['id'];

		// create a card
		$uri0 = self::getUniqueID('card');
		$this->backend->createCard($bookId, $uri0, $this->vcardTest0);
		$uri1 = self::getUniqueID('card');
		$this->backend->createCard($bookId, $uri1, $this->vcardTest1);
		$uri2 = self::getUniqueID('card');
		$this->backend->createCard($bookId, $uri2, $this->vcardTest2);

		// get all the cards
		$cards = $this->backend->getCards($bookId);
		$this->assertEquals(3, count($cards));
		usort($cards, function ($a, $b) {
			return $a['id'] < $b['id'] ? -1 : 1;
		});

		$this->assertEquals($this->vcardTest0, $cards[0]['carddata']);
		$this->assertEquals($this->vcardTest1, $cards[1]['carddata']);
		$this->assertEquals($this->vcardTest2, $cards[2]['carddata']);

		// get the cards 1 & 2 (not 0)
		$cards = $this->backend->getMultipleCards($bookId, [$uri1, $uri2]);
		$this->assertEquals(2, count($cards));
		usort($cards, function ($a, $b) {
			return $a['id'] < $b['id'] ? -1 : 1;
		});
		foreach ($cards as $index => $card) {
			$this->assertArrayHasKey('id', $card);
			$this->assertArrayHasKey('uri', $card);
			$this->assertArrayHasKey('lastmodified', $card);
			$this->assertArrayHasKey('etag', $card);
			$this->assertArrayHasKey('size', $card);
			$this->assertEquals($this->{ 'vcardTest' . ($index + 1) }, $card['carddata']);
		}

		// delete the card
		$this->backend->deleteCard($bookId, $uri0);
		$this->backend->deleteCard($bookId, $uri1);
		$this->backend->deleteCard($bookId, $uri2);
		$cards = $this->backend->getCards($bookId);
		$this->assertEquals(0, count($cards));
	}

	public function testMultipleUIDOnDifferentAddressbooks(): void {
		$this->backend = $this->getMockBuilder(CardDavBackend::class)
			->setConstructorArgs([$this->db, $this->principal, $this->userManager, $this->dispatcher, $this->sharingBackend, $this->config, Server::get(CustomPropertiesService::class), $this->appConfig])
			->onlyMethods(['updateProperties'])
			->getMock();

		// create 2 new address books
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example2', []);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$this->assertEquals(2, count($books));
		$bookId0 = $books[0]['id'];
		$bookId1 = $books[1]['id'];

		// create a card
		$uri0 = $this->getUniqueID('card');
		$this->backend->createCard($bookId0, $uri0, $this->vcardTest0);

		// create another card with same uid but in second address book
		$uri1 = $this->getUniqueID('card');
		$this->backend->createCard($bookId1, $uri1, $this->vcardTest0);
	}

	public function testMoveCardToCollectionWithSameUID(): void {
		$this->backend = $this->getMockBuilder(CardDavBackend::class)
			->setConstructorArgs([$this->db, $this->principal, $this->userManager, $this->dispatcher, $this->sharingBackend, $this->config, Server::get(CustomPropertiesService::class), $this->appConfig])
			->onlyMethods(['updateProperties'])
			->getMock();

		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Source', []);
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Target', []);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$sourceBookId = (int)$books[0]['id'];
		$targetBookId = (int)$books[1]['id'];

		// Same UID in two different collections is allowed; moving the source
		// into the target must then be rejected with the no-uid-conflict error.
		$this->backend->createCard($sourceBookId, 'source.vcf', $this->vcardTest0);
		$this->backend->createCard($targetBookId, 'target.vcf', $this->vcardTest0);

		$this->expectException(UidConflict::class);
		$this->expectExceptionMessage('VCard object with uid already exists in this addressbook collection.');
		$this->backend->moveCard($sourceBookId, 'source.vcf', $targetBookId, 'moved.vcf');
	}

	public function testMultipleUIDDenied(): void {
		$this->backend = $this->getMockBuilder(CardDavBackend::class)
			->setConstructorArgs([$this->db, $this->principal, $this->userManager, $this->dispatcher, $this->sharingBackend, $this->config, Server::get(CustomPropertiesService::class), $this->appConfig])
			->onlyMethods(['updateProperties'])
			->getMock();

		// create a new address book
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$this->assertEquals(1, count($books));
		$bookId = $books[0]['id'];

		// create a card
		$uri0 = $this->getUniqueID('card');
		$this->backend->createCard($bookId, $uri0, $this->vcardTest0);

		// create another card with same uid
		$uri1 = $this->getUniqueID('card');
		$this->expectException(UidConflict::class);
		$this->expectExceptionMessage('VCard object with uid already exists in this addressbook collection.');
		$test = $this->backend->createCard($bookId, $uri1, $this->vcardTest0);
	}

	public function testNoValidUID(): void {
		$this->backend = $this->getMockBuilder(CardDavBackend::class)
			->setConstructorArgs([$this->db, $this->principal, $this->userManager, $this->dispatcher, $this->sharingBackend, $this->config, Server::get(CustomPropertiesService::class), $this->appConfig])
			->onlyMethods(['updateProperties'])
			->getMock();

		// create a new address book
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$this->assertEquals(1, count($books));
		$bookId = $books[0]['id'];

		// create a card without uid
		$uri1 = $this->getUniqueID('card');
		$this->expectException(BadRequest::class);
		$test = $this->backend->createCard($bookId, $uri1, $this->vcardTestNoUID);
	}

	public function testDeleteWithoutCard(): void {
		$this->backend = $this->getMockBuilder(CardDavBackend::class)
			->setConstructorArgs([$this->db, $this->principal, $this->userManager, $this->dispatcher, $this->sharingBackend, $this->config, Server::get(CustomPropertiesService::class), $this->appConfig])
			->onlyMethods([
				'getCardId',
				'addChange',
				'purgeProperties',
				'updateProperties',
			])
			->getMock();

		// create a new address book
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $this->backend->getUsersOwnAddressBooks(self::UNIT_TEST_USER);
		$this->assertEquals(1, count($books));

		$bookId = $books[0]['id'];
		$uri = $this->getUniqueID('card');

		// create a new address book
		$this->backend->expects($this->once())
			->method('getCardId')
			->with($bookId, $uri)
			->willThrowException(new \InvalidArgumentException());

		$calls = [
			[$bookId, $uri, 1],
			[$bookId, $uri, 3],
		];
		$this->backend->expects($this->exactly(count($calls)))
			->method('addChange')
			->willReturnCallback(function () use (&$calls): void {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
			});
		$this->backend->expects($this->never())
			->method('purgeProperties');

		// create a card
		$this->backend->createCard($bookId, $uri, $this->vcardTest0);

		// delete the card
		$this->assertTrue($this->backend->deleteCard($bookId, $uri));
	}

	public function testDeleteCardWithoutMatchingRowRecordsNoChange(): void {
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $this->backend->getUsersOwnAddressBooks(self::UNIT_TEST_USER);
		$bookId = (int)$books[0]['id'];

		$this->assertFalse($this->backend->deleteCard($bookId, 'does-not-exist.vcf'));

		$this->assertSame(0, $this->countChanges($bookId));
		$this->assertSame(1, $this->getSyncToken($bookId));
	}

	public function testUpdateCardWithUnchangedDataRecordsNoChange(): void {
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $this->backend->getUsersOwnAddressBooks(self::UNIT_TEST_USER);
		$bookId = (int)$books[0]['id'];

		$uri = $this->getUniqueID('card');
		$this->backend->createCard($bookId, $uri, $this->vcardTest0);
		$changesAfterCreate = $this->countChanges($bookId);
		$syncTokenAfterCreate = $this->getSyncToken($bookId);

		$etag = $this->createBackend()->updateCard($bookId, $uri, $this->vcardTest0);

		$this->assertEquals('"' . md5($this->vcardTest0) . '"', $etag);
		$this->assertSame($changesAfterCreate, $this->countChanges($bookId));
		$this->assertSame($syncTokenAfterCreate, $this->getSyncToken($bookId));
	}

	public function testUpdateCardWithChangedDataRecordsChange(): void {
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $this->backend->getUsersOwnAddressBooks(self::UNIT_TEST_USER);
		$bookId = (int)$books[0]['id'];

		$uri = $this->getUniqueID('card');
		$this->backend->createCard($bookId, $uri, $this->vcardTest0);
		$changesAfterCreate = $this->countChanges($bookId);
		$syncTokenAfterCreate = $this->getSyncToken($bookId);

		$this->createBackend()->updateCard($bookId, $uri, $this->vcardTest1);

		$this->assertSame($changesAfterCreate + 1, $this->countChanges($bookId));
		$this->assertSame($syncTokenAfterCreate + 1, $this->getSyncToken($bookId));
	}

	/**
	 * Federated full syncs null `lastmodified` up front and delete whatever is
	 * still null afterwards, so an unchanged card must still refresh the column.
	 */
	public function testUpdateCardWithUnchangedDataClearsPendingState(): void {
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $this->backend->getUsersOwnAddressBooks(self::UNIT_TEST_USER);
		$bookId = (int)$books[0]['id'];

		$uri = $this->getUniqueID('card');
		$this->backend->createCard($bookId, $uri, $this->vcardTest0);
		$this->backend->markCardsAsPending($bookId);
		$this->assertCount(1, $this->backend->getPendingCards($bookId));

		$this->createBackend()->updateCard($bookId, $uri, $this->vcardTest0);

		$this->assertEmpty($this->backend->getPendingCards($bookId));
	}

	public function testGetCardsAfterGoesThroughAnAddressBookInBatches(): void {
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Other', []);
		$books = $this->backend->getUsersOwnAddressBooks(self::UNIT_TEST_USER);
		$bookId = (int)$books[0]['id'];
		foreach ([$this->vcardTest0, $this->vcardTest1, $this->vcardTest2] as $vcard) {
			$this->backend->createCard($bookId, $this->getUniqueID('card'), $vcard);
		}
		$this->backend->createCard((int)$books[1]['id'], $this->getUniqueID('card'), $this->vcardTest0);

		$first = $this->backend->getCardsAfter($bookId, 0, 2);
		$rest = $this->backend->getCardsAfter($bookId, (int)$first[1]['id'], 2);

		$this->assertSame(['Test', 'Test2'], array_column($first, 'uid'));
		$this->assertSame(['Test3'], array_column($rest, 'uid'));
	}

	public function testSyncSupport(): void {
		$this->backend = $this->getMockBuilder(CardDavBackend::class)
			->setConstructorArgs([$this->db, $this->principal, $this->userManager, $this->dispatcher, $this->sharingBackend, $this->config, Server::get(CustomPropertiesService::class), $this->appConfig])
			->onlyMethods(['updateProperties'])
			->getMock();

		// create a new address book
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$this->assertEquals(1, count($books));
		$bookId = $books[0]['id'];

		// fist call without synctoken
		$changes = $this->backend->getChangesForAddressBook($bookId, '', 1);
		$syncToken = $changes['syncToken'];

		// add a change
		$uri0 = $this->getUniqueID('card');
		$this->backend->createCard($bookId, $uri0, $this->vcardTest0);

		// look for changes
		$changes = $this->backend->getChangesForAddressBook($bookId, $syncToken, 1);
		$this->assertEquals($uri0, $changes['added'][0]);
	}

	public function testSyncSupportTruncatesIncrementalChanges(): void {
		$this->config->method('getSystemValueInt')
			->willReturnCallback(fn (string $key, int $default) => $key === 'carddav_sync_request_truncation' ? 2 : $default);

		$bookId = $this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$syncToken = $this->backend->getChangesForAddressBook($bookId, '', 1)['syncToken'];

		$uris = [];
		for ($i = 0; $i < 3; $i++) {
			$uri = $this->getUniqueID('card');
			$this->backend->createCard($bookId, $uri, str_replace('UID:Test', 'UID:Test' . $i, $this->vcardTest0));
			$uris[] = $uri;
		}

		$changes = $this->backend->getChangesForAddressBook($bookId, (string)$syncToken, 1, null);
		$this->assertTrue($changes['result_truncated']);
		$this->assertSame([$uris[0], $uris[1]], $changes['added']);

		$changes = $this->backend->getChangesForAddressBook($bookId, (string)$changes['syncToken'], 1, null);
		$this->assertTrue($changes['result_truncated']);
		$this->assertSame([$uris[1], $uris[2]], $changes['added']);

		$changes = $this->backend->getChangesForAddressBook($bookId, (string)$changes['syncToken'], 1, null);
		$this->assertArrayNotHasKey('result_truncated', $changes);
		$this->assertSame([$uris[2]], $changes['added']);
	}

	public function testSharing(): void {
		$this->userManager->expects($this->any())
			->method('userExists')
			->willReturn(true);
		$this->groupManager->expects($this->any())
			->method('groupExists')
			->willReturn(true);
		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$this->assertEquals(1, count($books));

		$l = $this->createMock(IL10N::class);
		$exampleBook = new AddressBook($this->backend, $books[0], $l);
		$this->backend->updateShares($exampleBook, [['href' => 'principal:' . self::UNIT_TEST_USER1]], []);

		$shares = $this->backend->getShares($exampleBook->getResourceId());
		$this->assertEquals(1, count($shares));

		// adding the same sharee again has no effect
		$this->backend->updateShares($exampleBook, [['href' => 'principal:' . self::UNIT_TEST_USER1]], []);

		$shares = $this->backend->getShares($exampleBook->getResourceId());
		$this->assertEquals(1, count($shares));

		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER1);
		$this->assertEquals(1, count($books));

		$this->backend->updateShares($exampleBook, [], ['principal:' . self::UNIT_TEST_USER1]);

		$shares = $this->backend->getShares($exampleBook->getResourceId());
		$this->assertEquals(0, count($shares));

		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER1);
		$this->assertEquals(0, count($books));
	}

	public static function dataSharingWithDisabledOwner(): array {
		return [
			'owner enabled' => [true, true, 1],
			'owner disabled' => [false, true, 0],
			'owner disabled, hiding turned off' => [false, false, 1],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataSharingWithDisabledOwner')]
	public function testSharingWithDisabledOwner(bool $ownerEnabled, bool $hideDisabledUserShares, int $expectedSharedBooks): void {
		$this->userManager->method('userExists')
			->willReturn(true);
		$this->principal->method('findByUri')
			->willReturn(self::UNIT_TEST_USER1);
		$owner = $this->createMock(IUser::class);
		$owner->method('isEnabled')
			->willReturn($ownerEnabled);
		$this->userManager->method('get')
			->willReturnMap([['carddav-unit-test', $owner]]);
		$this->appConfig->method('getValueBool')
			->willReturnMap([['files_sharing', 'hide_disabled_user_shares', true, false, $hideDisabledUserShares]]);

		$this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$books = $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER);
		$exampleBook = new AddressBook($this->backend, $books[0], $this->createMock(IL10N::class));
		$this->backend->updateShares($exampleBook, [['href' => 'principal:' . self::UNIT_TEST_USER1]], []);

		$this->assertCount($expectedSharedBooks, $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER1));
		// the owner keeps their own address book
		$this->assertCount(1, $this->backend->getAddressBooksForUser(self::UNIT_TEST_USER));
	}

	public function testUpdateProperties(): void {
		$bookId = 42;
		$cardUri = 'card-uri';
		$cardId = 2;

		$backend = $this->getMockBuilder(CardDavBackend::class)
			->setConstructorArgs([$this->db, $this->principal, $this->userManager, $this->dispatcher, $this->sharingBackend, $this->config, Server::get(CustomPropertiesService::class), $this->appConfig])
			->onlyMethods(['getCardId'])->getMock();

		$backend->expects($this->any())->method('getCardId')->willReturn($cardId);

		// add properties for new vCard
		$vCard = new VCard();
		$vCard->UID = $cardUri;
		$vCard->FN = 'John Doe';
		$this->invokePrivate($backend, 'updateProperties', [$bookId, $cardUri, $vCard->serialize()]);

		$query = $this->db->getQueryBuilder();
		$query->select('*')
			->from('cards_properties')
			->orderBy('name');

		$qResult = $query->executeQuery();
		$result = $qResult->fetchAllAssociative();
		$qResult->closeCursor();

		$this->assertSame(2, count($result));

		$this->assertSame('FN', $result[0]['name']);
		$this->assertSame('John Doe', $result[0]['value']);
		$this->assertSame($bookId, (int)$result[0]['addressbookid']);
		$this->assertSame($cardId, (int)$result[0]['cardid']);

		$this->assertSame('UID', $result[1]['name']);
		$this->assertSame($cardUri, $result[1]['value']);
		$this->assertSame($bookId, (int)$result[1]['addressbookid']);
		$this->assertSame($cardId, (int)$result[1]['cardid']);

		// update properties for existing vCard
		$vCard = new VCard();
		$vCard->UID = $cardUri;
		$this->invokePrivate($backend, 'updateProperties', [$bookId, $cardUri, $vCard->serialize()]);

		$query = $this->db->getQueryBuilder();
		$query->select('*')
			->from('cards_properties');

		$qResult = $query->executeQuery();
		$result = $qResult->fetchAllAssociative();
		$qResult->closeCursor();

		$this->assertSame(1, count($result));

		$this->assertSame('UID', $result[0]['name']);
		$this->assertSame($cardUri, $result[0]['value']);
		$this->assertSame($bookId, (int)$result[0]['addressbookid']);
		$this->assertSame($cardId, (int)$result[0]['cardid']);
	}

	public function testPurgeProperties(): void {
		$query = $this->db->getQueryBuilder();
		$query->insert('cards_properties')
			->values(
				[
					'addressbookid' => $query->createNamedParameter(1),
					'cardid' => $query->createNamedParameter(1),
					'name' => $query->createNamedParameter('name1'),
					'value' => $query->createNamedParameter('value1'),
					'preferred' => $query->createNamedParameter(0)
				]
			);
		$query->executeStatement();

		$query = $this->db->getQueryBuilder();
		$query->insert('cards_properties')
			->values(
				[
					'addressbookid' => $query->createNamedParameter(1),
					'cardid' => $query->createNamedParameter(2),
					'name' => $query->createNamedParameter('name2'),
					'value' => $query->createNamedParameter('value2'),
					'preferred' => $query->createNamedParameter(0)
				]
			);
		$query->executeStatement();

		$this->invokePrivate($this->backend, 'purgeProperties', [1, 1]);

		$query = $this->db->getQueryBuilder();
		$query->select('*')
			->from('cards_properties');

		$qResult = $query->executeQuery();
		$result = $qResult->fetchAllAssociative();
		$qResult->closeCursor();

		$this->assertSame(1, count($result));
		$this->assertSame(1, (int)$result[0]['addressbookid']);
		$this->assertSame(2, (int)$result[0]['cardid']);
	}

	public function testGetCardId(): void {
		$query = $this->db->getQueryBuilder();

		$query->insert('cards')
			->values(
				[
					'addressbookid' => $query->createNamedParameter(1),
					'carddata' => $query->createNamedParameter(''),
					'uri' => $query->createNamedParameter('uri'),
					'lastmodified' => $query->createNamedParameter(4738743),
					'etag' => $query->createNamedParameter('etag'),
					'size' => $query->createNamedParameter(120)
				]
			);
		$query->executeStatement();
		$id = $query->getLastInsertId();

		$this->assertSame($id,
			$this->invokePrivate($this->backend, 'getCardId', [1, 'uri']));
	}

	public function testGetCardIdFailed(): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->invokePrivate($this->backend, 'getCardId', [1, 'uri']);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestSearch')]
	public function testSearch(string $pattern, array $properties, array $options, array $expectedUris, array $expectedNeedles): void {
		$this->seedSearchCards();

		$result = $this->backend->search(0, $pattern, $properties, $options);

		$this->assertCount(count($expectedUris), $result);

		$actualUris = array_map(static fn (array $row): string => $row['uri'], $result);
		sort($actualUris);
		$expectedSortedUris = $expectedUris;
		sort($expectedSortedUris);

		$this->assertSame($expectedSortedUris, $actualUris, 'Search returned unexpected URIs');

		$expectedByUri = array_combine($expectedUris, $expectedNeedles);
		$this->assertIsArray($expectedByUri);

		foreach ($result as $row) {
			$this->assertArrayHasKey($row['uri'], $expectedByUri, 'Unexpected URI in search result');
			$this->assertNotFalse(
				strpos($row['carddata'], $expectedByUri[$row['uri']]),
				'Returned carddata does not contain expected fragment for ' . $row['uri']
			);
		}
	}

	public function testSearchPaginationUsesCardIdOrder(): void {
		$this->seedSearchCards();

		$firstPage = $this->backend->search(0, 'john', ['FN'], [
			'limit' => 1,
			'offset' => 0,
		]);
		$secondPage = $this->backend->search(0, 'john', ['FN'], [
			'limit' => 1,
			'offset' => 1,
		]);
		$twoResults = $this->backend->search(0, 'john', ['FN'], [
			'limit' => 2,
		]);

		self::assertSame(['uri0'], array_column($firstPage, 'uri'));
		self::assertSame(['uri1'], array_column($secondPage, 'uri'));
		self::assertSame(['uri0', 'uri1'], array_column($twoResults, 'uri'));
	}

	private function seedSearchCards(): void {
		$vCards = [];

		$vCards[0] = new VCard();
		$vCards[0]->add(new Text($vCards[0], 'UID', 'uid-0'));
		$vCards[0]->add(new Text($vCards[0], 'FN', 'John Doe'));
		$vCards[0]->add(new Text($vCards[0], 'CLOUD', 'john@nextcloud.com'));

		$vCards[1] = new VCard();
		$vCards[1]->add(new Text($vCards[1], 'UID', 'uid-1'));
		$vCards[1]->add(new Text($vCards[1], 'FN', 'John M. Doe'));

		$vCards[2] = new VCard();
		$vCards[2]->add(new Text($vCards[2], 'UID', 'uid-2'));
		$vCards[2]->add(new Text($vCards[2], 'FN', 'find without options'));
		$vCards[2]->add(new Text($vCards[2], 'CLOUD', 'peter_pan@nextcloud.com'));

		$vCardIds = [];
		$query = $this->db->getQueryBuilder();
		for ($i = 0; $i < 3; $i++) {
			$query->insert($this->dbCardsTable)
				->values([
					'addressbookid' => $query->createNamedParameter(0),
					'carddata' => $query->createNamedParameter($vCards[$i]->serialize(), IQueryBuilder::PARAM_LOB),
					'uri' => $query->createNamedParameter('uri' . $i),
					'lastmodified' => $query->createNamedParameter(time()),
					'etag' => $query->createNamedParameter('etag' . $i),
					'size' => $query->createNamedParameter(120),
				]);
			$query->executeStatement();
			$vCardIds[] = $query->getLastInsertId();
		}

		$propertyRows = [
			[$vCardIds[0], 'FN', 'John Doe'],
			[$vCardIds[0], 'CLOUD', 'John@nextcloud.com'],
			[$vCardIds[1], 'FN', 'John M. Doe'],
			[$vCardIds[2], 'FN', 'find without options'],
			[$vCardIds[2], 'CLOUD', 'peter_pan@nextcloud.com'],
		];

		foreach ($propertyRows as [$cardId, $name, $value]) {
			$query = $this->db->getQueryBuilder();
			$query->insert($this->dbCardsPropertiesTable)
				->values([
					'addressbookid' => $query->createNamedParameter(0),
					'cardid' => $query->createNamedParameter($cardId),
					'name' => $query->createNamedParameter($name),
					'value' => $query->createNamedParameter($value),
					'preferred' => $query->createNamedParameter(0),
				]);
			$query->executeStatement();
		}
	}

	public static function dataTestSearch(): array {
		return [
			'basic FN match' => [
				'pattern' => 'John',
				'properties' => ['FN'],
				'options' => [],
				'expectedUris' => ['uri0', 'uri1'],
				'expectedNeedles' => ['John Doe', 'John M. Doe'],
			],
			'partial FN match' => [
				'pattern' => 'M. Doe',
				'properties' => ['FN'],
				'options' => [],
				'expectedUris' => ['uri1'],
				'expectedNeedles' => ['John M. Doe'],
			],
			'substring FN match' => [
				'pattern' => 'Do',
				'properties' => ['FN'],
				'options' => [],
				'expectedUris' => ['uri0', 'uri1'],
				'expectedNeedles' => ['John Doe', 'John M. Doe'],
			],
			'search across multiple properties returns one result per card' => [
				'pattern' => 'John',
				'properties' => ['FN', 'CLOUD'],
				'options' => [],
				'expectedUris' => ['uri0', 'uri1'],
				'expectedNeedles' => ['John Doe', 'John M. Doe'],
			],
			'case-insensitive search' => [
				'pattern' => 'john',
				'properties' => ['FN'],
				'options' => [],
				'expectedUris' => ['uri0', 'uri1'],
				'expectedNeedles' => ['John Doe', 'John M. Doe'],
			],
			'limit' => [
				'pattern' => 'john',
				'properties' => ['FN'],
				'options' => ['limit' => 1],
				'expectedUris' => ['uri0'],
				'expectedNeedles' => ['John Doe'],
			],
			'limit with offset' => [
				'pattern' => 'john',
				'properties' => ['FN'],
				'options' => ['limit' => 1, 'offset' => 1],
				'expectedUris' => ['uri1'],
				'expectedNeedles' => ['John M. Doe'],
			],
			'underscore is escaped by default' => [
				'pattern' => '_',
				'properties' => ['CLOUD'],
				'options' => [],
				'expectedUris' => ['uri2'],
				'expectedNeedles' => ['find without options'],
			],
			'underscore wildcard search when escape_like_param is false' => [
				'pattern' => '%_%',
				'properties' => ['CLOUD'],
				'options' => ['escape_like_param' => false],
				'expectedUris' => ['uri0', 'uri2'],
				'expectedNeedles' => ['John Doe', 'find without options'],
			],
		];
	}

	public static function dataSearchPrincipalUriWithDateFilter(): array {
		$since = new DateTimeFilter('1960-01-01');
		$until = new DateTimeFilter('1980-12-31');

		return [
			'no date filter' => [
				'options' => ['since' => null, 'until' => null],
				'expectedUris' => ['birthday.vcf', 'no-birthday.vcf'],
			],
			'since' => [
				'options' => ['since' => $since, 'until' => null],
				'expectedUris' => ['birthday.vcf'],
			],
			'until' => [
				'options' => ['since' => null, 'until' => $until],
				'expectedUris' => ['birthday.vcf'],
			],
			'since and until' => [
				'options' => ['since' => $since, 'until' => $until],
				'expectedUris' => ['birthday.vcf'],
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataSearchPrincipalUriWithDateFilter')]
	public function testSearchPrincipalUriWithDateFilter(array $options, array $expectedUris): void {
		$bookId = $this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$vCard = new VCard(['UID' => 'birthday', 'FN' => 'Test Birthday', 'BDAY' => '19700101']);
		$this->backend->createCard($bookId, 'birthday.vcf', $vCard->serialize());
		$this->backend->createCard($bookId, 'no-birthday.vcf', $this->vcardTest0);

		$result = $this->backend->searchPrincipalUri(self::UNIT_TEST_USER, 'Test', ['FN'], $options);

		$this->assertEqualsCanonicalizing($expectedUris, array_column($result, 'uri'));
	}

	public function testGetCardUri(): void {
		$query = $this->db->getQueryBuilder();
		$query->insert($this->dbCardsTable)
			->values(
				[
					'addressbookid' => $query->createNamedParameter(1),
					'carddata' => $query->createNamedParameter('carddata', IQueryBuilder::PARAM_LOB),
					'uri' => $query->createNamedParameter('uri'),
					'lastmodified' => $query->createNamedParameter(5489543),
					'etag' => $query->createNamedParameter('etag'),
					'size' => $query->createNamedParameter(120),
				]
			);
		$query->executeStatement();

		$id = $query->getLastInsertId();

		$this->assertSame('uri', $this->backend->getCardUri($id));
	}

	public function testGetCardUriFailed(): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->backend->getCardUri(1);
	}

	public function testGetContact(): void {
		$query = $this->db->getQueryBuilder();
		for ($i = 0; $i < 2; $i++) {
			$query->insert($this->dbCardsTable)
				->values(
					[
						'addressbookid' => $query->createNamedParameter($i),
						'carddata' => $query->createNamedParameter('carddata' . $i, IQueryBuilder::PARAM_LOB),
						'uri' => $query->createNamedParameter('uri' . $i),
						'lastmodified' => $query->createNamedParameter(5489543),
						'etag' => $query->createNamedParameter('etag' . $i),
						'size' => $query->createNamedParameter(120),
					]
				);
			$query->executeStatement();
		}

		$result = $this->backend->getContact(0, 'uri0');
		$this->assertSame(8, count($result));
		$this->assertSame(0, (int)$result['addressbookid']);
		$this->assertSame('uri0', $result['uri']);
		$this->assertSame(5489543, (int)$result['lastmodified']);
		$this->assertSame('"etag0"', $result['etag']);
		$this->assertSame(120, (int)$result['size']);

		// this shouldn't return any result because 'uri1' is in address book 1
		// see https://github.com/nextcloud/server/issues/229
		$result = $this->backend->getContact(0, 'uri1');
		$this->assertEmpty($result);
	}

	public function testGetContactFail(): void {
		$this->assertEmpty($this->backend->getContact(0, 'uri'));
	}

	public function testCollectCardProperties(): void {
		$query = $this->db->getQueryBuilder();
		$query->insert($this->dbCardsPropertiesTable)
			->values(
				[
					'addressbookid' => $query->createNamedParameter(666),
					'cardid' => $query->createNamedParameter(777),
					'name' => $query->createNamedParameter('FN'),
					'value' => $query->createNamedParameter('John Doe'),
					'preferred' => $query->createNamedParameter(0)
				]
			)
			->executeStatement();

		$result = $this->backend->collectCardProperties(666, 'FN');
		$this->assertEquals(['John Doe'], $result);
	}

	/**
	 * @throws \OCP\DB\Exception
	 * @throws \Sabre\DAV\Exception\BadRequest
	 */
	public function testPruneOutdatedSyncTokens(): void {
		$addressBookId = $this->backend->createAddressBook(self::UNIT_TEST_USER, 'Example', []);
		$changes = $this->backend->getChangesForAddressBook($addressBookId, '', 1);
		$syncToken = $changes['syncToken'];

		$uri = $this->getUniqueID('card');
		$this->backend->createCard($addressBookId, $uri, $this->vcardTest0);
		$this->backend->updateCard($addressBookId, $uri, $this->vcardTest1);

		// Keep everything by using a retention duration larger than the row age
		$deleted = $this->backend->pruneOutdatedSyncTokens(0, time());
		self::assertSame(0, $deleted);

		// A retention duration of 0 means everything older than "now" is eligible
		$deleted = $this->backend->pruneOutdatedSyncTokens(0, 0);
		// At least one from the object creation and one from the object update
		$this->assertGreaterThanOrEqual(2, $deleted);
		$changes = $this->backend->getChangesForAddressBook($addressBookId, $syncToken, 1);
		$this->assertEmpty($changes['added']);
		$this->assertEmpty($changes['modified']);
		$this->assertEmpty($changes['deleted']);

		// Test that objects remain

		// Currently changes are empty
		$changes = $this->backend->getChangesForAddressBook($addressBookId, $syncToken, 100);
		$this->assertEquals(0, count($changes['added'] + $changes['modified'] + $changes['deleted']));

		// Create card
		$uri = $this->getUniqueID('card');
		$this->backend->createCard($addressBookId, $uri, $this->vcardTest0);
		// We now have one add
		$changes = $this->backend->getChangesForAddressBook($addressBookId, $syncToken, 100);
		$this->assertEquals(1, count($changes['added']));
		$this->assertEmpty($changes['modified']);
		$this->assertEmpty($changes['deleted']);

		// Update card
		$this->backend->updateCard($addressBookId, $uri, $this->vcardTest1);
		// One add, one modify, but shortened to modify
		$changes = $this->backend->getChangesForAddressBook($addressBookId, $syncToken, 100);
		$this->assertEmpty($changes['added']);
		$this->assertEquals(1, count($changes['modified']));
		$this->assertEmpty($changes['deleted']);

		// Delete all but last change
		$deleted = $this->backend->pruneOutdatedSyncTokens(1, 0);
		$this->assertEquals(1, $deleted); // We had two changes before, now one

		// Only update should remain
		$changes = $this->backend->getChangesForAddressBook($addressBookId, $syncToken, 100);
		$this->assertEmpty($changes['added']);
		$this->assertEquals(1, count($changes['modified']));
		$this->assertEmpty($changes['deleted']);

		// Check that no crash occurs when prune is called without current changes
		$deleted = $this->backend->pruneOutdatedSyncTokens(1, 0);
	}
}
