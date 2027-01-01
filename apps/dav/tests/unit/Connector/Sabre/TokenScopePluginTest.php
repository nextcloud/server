<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre;

use OC\Authentication\Token\PublicKeyToken;
use OC\Authentication\Token\TokenScopes as CoreTokenScopes;
use OC\Lockdown\LockdownManager;
use OCA\DAV\AppInfo\PluginManager;
use OCA\DAV\Connector\Sabre\TokenScopePlugin;
use OCA\DAV\TokenScopes;
use OCA\Files\TokenScopes as FilesTokenScopes;
use OCP\ISession;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Server;
use Sabre\DAV\SimpleCollection;
use Sabre\HTTP\Request;
use Test\TestCase;

class TokenScopePluginTest extends TestCase {
	private const FILES = [FilesTokenScopes::FILES_READ, FilesTokenScopes::FILES_WRITE, FilesTokenScopes::DAV_READ, FilesTokenScopes::DAV_WRITE];
	private const FILES_READ_ONLY = [FilesTokenScopes::FILES_READ, FilesTokenScopes::DAV_READ];
	private const CALENDAR = [TokenScopes::CALENDAR_READ, TokenScopes::CALENDAR_WRITE];
	private const CALENDAR_READ = [TokenScopes::CALENDAR_READ];
	private const CONTACTS = [TokenScopes::CONTACTS_READ, TokenScopes::CONTACTS_WRITE];
	private const CONTACTS_READ = [TokenScopes::CONTACTS_READ];

	/**
	 * @param list<string>|null $scopes null for a token without scopes
	 */
	private function plugin(?array $scopes, string $prefix = ''): TokenScopePlugin {
		$lockdownManager = new LockdownManager(fn () => $this->createMock(ISession::class), new CoreTokenScopes());
		$token = new PublicKeyToken();
		$token->setScope($scopes === null ? [] : [CoreTokenScopes::KEY => $scopes]);
		$lockdownManager->setToken($token);
		$pluginManager = $this->createMock(PluginManager::class);
		$pluginManager->method('getCollectionApp')->willReturnMap([
			['trashbin', 'files_trashbin'],
			['versions', 'files_versions'],
			['groupfolders', 'groupfolders'],
			['photos', 'photos'],
			// An app registering core collection names must not take over their scopes
			['calendars', 'evil'],
			['files', 'evil'],
		]);
		return new TokenScopePlugin($lockdownManager, $pluginManager, $prefix);
	}

	public static function dataAllows(): array {
		return [
			'root, any key' => ['', 'PROPFIND', [], true],
			'root write' => ['', 'PROPPATCH', self::FILES, false],
			'files' => ['files/user0/a.txt', 'GET', self::FILES, true],
			'files write' => ['files/user0/a.txt', 'PUT', self::FILES, true],
			'files write without dav write' => ['files/user0/a.txt', 'PUT', [FilesTokenScopes::DAV_READ], false],
			'read-only files' => ['files/user0/a.txt', 'GET', self::FILES_READ_ONLY, true],
			'read-only delete of a share root' => ['files/user0/Shared', 'DELETE', self::FILES_READ_ONLY, false],
			'read-only move of a mount root' => ['files/user0/Shared', 'MOVE', self::FILES_READ_ONLY, false],
			'read-only favorite or ACL change' => ['files/user0/Group folder', 'PROPPATCH', self::FILES_READ_ONLY, false],
			'files without dav' => ['files/user0/a.txt', 'GET', [FilesTokenScopes::FILES_READ, FilesTokenScopes::FILES_WRITE], false],
			'files without files' => ['files/user0', 'PROPFIND', self::CALENDAR, false],
			'uploads' => ['uploads/user0/1', 'MKCOL', self::FILES, true],
			'bulk upload' => ['bulk', 'POST', self::FILES, true],
			'bulk upload without files' => ['bulk', 'POST', self::CALENDAR, false],
			'trash with files only' => ['trashbin/user0/trash', 'PROPFIND', self::FILES, false],
			'trash' => ['trashbin/user0/trash', 'PROPFIND', [...self::FILES, 'files_trashbin:dav:read'], true],
			'trash restore without write' => ['trashbin/user0/trash/a.txt', 'MOVE', [...self::FILES, 'files_trashbin:dav:read'], false],
			'versions' => ['versions/user0/versions/1', 'PROPFIND', [...self::FILES, 'files_versions:dav:read'], true],
			'groupfolders with files only' => ['groupfolders/user0', 'PROPFIND', self::FILES, false],
			'groupfolders, whole app' => ['groupfolders/user0', 'PROPFIND', ['groupfolders'], true],
			'groupfolders write with read-only files' => ['groupfolders/user0/Team', 'PROPPATCH', [...self::FILES_READ_ONLY, 'groupfolders'], false],
			'app claiming the files collection' => ['files/user0/a.txt', 'GET', ['evil'], false],
			'app claiming the calendars collection' => ['calendars/user0/personal', 'PROPFIND', ['evil'], false],
			'another app\'s scope' => ['groupfolders/user0', 'PROPFIND', ['files_trashbin:dav:read'], false],
			'tag definitions' => ['systemtags/1', 'PROPFIND', self::FILES, false],
			'tag assignment' => ['systemtags-relations/files/1/2', 'PUT', self::FILES, false],
			'assigned tags' => ['systemtags-assigned/files', 'PROPFIND', self::FILES, false],
			'comments' => ['comments/files/1', 'PROPFIND', self::FILES, false],
			'calendar read' => ['calendars/user0/personal', 'REPORT', self::CALENDAR_READ, true],
			'calendar write without write' => ['calendars/user0/personal/a.ics', 'PUT', self::CALENDAR_READ, false],
			'calendar write' => ['calendars/user0/personal/a.ics', 'PUT', self::CALENDAR, true],
			'calendar without calendar' => ['calendars/user0/personal', 'PROPFIND', self::FILES, false],
			'calendar sharing' => ['calendars/user0/personal', 'POST', self::CALENDAR, false],
			'scheduling outbox' => ['calendars/user0/outbox', 'POST', self::CALENDAR, true],
			'scheduling outbox, doubled slashes' => ['calendars//user0//outbox', 'POST', self::CALENDAR, true],
			'scheduling outbox without write' => ['calendars/user0/outbox', 'POST', self::CALENDAR_READ, false],
			'room calendars' => ['system-calendars/calendar-rooms/room1', 'REPORT', self::CALENDAR, true],
			'address book read' => ['addressbooks/users/user0/contacts', 'PROPFIND', self::CONTACTS_READ, true],
			'address book write without write' => ['addressbooks/users/user0/contacts/a.vcf', 'PUT', self::CONTACTS_READ, false],
			'address book write' => ['addressbooks/users/user0/contacts/a.vcf', 'PUT', self::CONTACTS, true],
			'address book sharing' => ['addressbooks/users/user0/contacts', 'POST', self::CONTACTS, false],
			'principals without groupware' => ['principals/users/user0', 'PROPFIND', self::FILES, false],
			'principals with contacts' => ['principals/users/user0', 'PROPFIND', self::CONTACTS_READ, true],
			'principals with calendar' => ['principals/users/user0', 'PROPFIND', self::CALENDAR_READ, true],
			'principal write with contacts' => ['principals/users/user0', 'PROPPATCH', self::CONTACTS, false],
			'principal write with calendar' => ['principals/users/user0', 'PROPPATCH', self::CALENDAR, false],
			'proxy write' => ['principals/users/user0/calendar-proxy-write', 'PROPPATCH', self::CALENDAR, false],
			'proxy read' => ['principals/users/user0/calendar-proxy-read/', 'PROPPATCH', self::CALENDAR, false],
			'proxy listing' => ['principals/users/user0/calendar-proxy-write', 'PROPFIND', self::CALENDAR_READ, true],
			'avatar' => ['avatars/user0/96.png', 'GET', self::FILES, false],
			'provisioning' => ['provisioning/apple-provisioning.mobileconfig', 'GET', self::CALENDAR, false],
			'public calendars' => ['public-calendars/abc', 'GET', self::CALENDAR, false],
			'remote calendars' => ['remote-calendars/abc', 'PROPFIND', self::CALENDAR, false],
			'app collection' => ['photos/user0/albums', 'PROPFIND', self::FILES, false],
			'app collection with its scope' => ['photos/user0/albums', 'PROPFIND', ['photos:dav:read'], true],
			'app collection write without files' => ['photos/user0/albums/a', 'MKCOL', ['photos'], true],
			'unknown collection' => ['nope/user0', 'PROPFIND', ['nope'], false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataAllows')]
	public function testAllows(string $path, string $method, array $scopes, bool $expected): void {
		$this->assertSame($expected, $this->plugin($scopes)->allows($path, $method));
	}

	public function testLegacyWebdavIsFiles(): void {
		$this->assertTrue($this->plugin(self::FILES, 'files/')->allows('Documents', 'PROPFIND'));
		$this->assertFalse($this->plugin(self::CALENDAR, 'files/')->allows('Documents', 'PROPFIND'));
	}

	private function initialize(TokenScopePlugin $plugin): Server {
		$server = new Server(new SimpleCollection('root', [
			new SimpleCollection('calendars', [new SimpleCollection('user0', [new SimpleCollection('personal')])]),
			new SimpleCollection('comments', [new SimpleCollection('files')]),
		]));
		$server->setBaseUri('/');
		$plugin->initialize($server);
		return $server;
	}

	public function testRefusesRequest(): void {
		$server = $this->initialize($this->plugin(self::FILES));

		$this->expectException(Forbidden::class);
		$server->emit('beforeMethod:PROPFIND', [new Request('PROPFIND', '/calendars/user0/personal'), $server->httpResponse]);
	}

	public function testRefusesEncodedSegment(): void {
		$server = $this->initialize($this->plugin(self::FILES));

		$this->expectException(Forbidden::class);
		$server->emit('beforeMethod:GET', [new Request('GET', '/%63alendars/user0/personal'), $server->httpResponse]);
	}

	public function testRefusesCopyIntoCalendar(): void {
		$server = $this->initialize($this->plugin(self::FILES));
		$request = new Request('COPY', '/files/user0/a.ics', ['Destination' => '/calendars/user0/personal/a.ics']);

		$this->expectException(Forbidden::class);
		$server->emit('beforeMethod:COPY', [$request, $server->httpResponse]);
	}

	public function testCopyOnlyReadsItsSource(): void {
		$server = $this->initialize($this->plugin([...self::CALENDAR_READ, ...self::FILES]));
		$request = new Request('COPY', '/calendars/user0/personal/a.ics', ['Destination' => '/files/user0/a.ics']);

		$this->assertTrue($server->emit('beforeMethod:COPY', [$request, $server->httpResponse]));
	}

	public function testHidesNodesInMultistatus(): void {
		$server = $this->initialize($this->plugin(self::CALENDAR));
		$server->emit('beforeMethod:REPORT', [new Request('REPORT', '/calendars/user0/personal'), $server->httpResponse]);

		$result = $server->getPropertiesForMultiplePaths(['calendars/user0/personal', 'comments/files'], ['{DAV:}resourcetype']);

		$this->assertSame(['calendars/user0/personal'], array_keys($result));
	}

	public function testUnscopedTokenPasses(): void {
		$server = $this->initialize($this->plugin(null));

		$this->assertTrue($server->emit('beforeMethod:PROPFIND', [new Request('PROPFIND', '/comments/files'), $server->httpResponse]));
		$result = $server->getPropertiesForMultiplePaths(['calendars/user0/personal', 'comments/files'], ['{DAV:}resourcetype']);
		$this->assertCount(2, $result);
	}
}
