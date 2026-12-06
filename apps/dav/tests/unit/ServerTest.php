<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit;

use OC\Files\Filesystem;
use OC\Files\Storage\Temporary;
use OC\Files\View;
use OCA\DAV\Connector\Sabre\Server as SabreServer;
use OCA\DAV\Server;
use OCP\IRequest;
use Sabre\DAV\Exception\PreconditionFailed;
use Sabre\HTTP\Request;

/**
 * Class ServerTest
 *
 *
 * @package OCA\DAV\Tests\Unit
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class ServerTest extends \Test\TestCase {

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesUris')]
	public function test(string $uri, array $plugins): void {
		/** @var IRequest | \PHPUnit\Framework\MockObject\MockObject $r */
		$r = $this->createMock(IRequest::class);
		$r->expects($this->any())->method('getRequestUri')->willReturn($uri);
		$this->loginAsUser('admin');
		$s = new Server($r, '/');
		$this->assertNotNull($s->server);
		foreach ($plugins as $plugin) {
			$this->assertNotNull($s->server->getPlugin($plugin));
		}
	}
	public static function providesUris(): array {
		return [
			'principals' => ['principals/users/admin', ['caldav', 'oc-resource-sharing', 'carddav']],
			'calendars' => ['calendars/admin', ['caldav', 'oc-resource-sharing']],
			'addressbooks' => ['addressbooks/admin', ['carddav', 'oc-resource-sharing']],
		];
	}

	public static function overwriteProvider(): array {
		return [
			'move refuses a late destination' => ['MOVE', 'F', true, true],
			'copy refuses a late destination' => ['COPY', 'F', true, true],
			'copy into a free path' => ['COPY', 'F', false, false],
			'explicit replace is preserved' => ['COPY', 'T', true, false],
			'native default is preserved' => ['COPY', null, true, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('overwriteProvider')]
	public function testFileOperationOverwriteGuard(string $method, ?string $overwrite, bool $destinationExists, bool $conflict): void {
		$this->loginAsUser('admin');
		$storage = new Temporary();
		Filesystem::initMountManager();
		Filesystem::mount($storage, [], '/admin/files');
		$storage->file_put_contents('source.txt', 'source contents');
		$storage->getScanner()->scan('');
		$view = new View('/admin/files');

		$base = '/remote.php/dav/';
		$uri = $base . 'files/admin/source.txt';
		$headers = ['Destination' => 'https://example.com' . $base . 'files/admin/destination.txt'];
		if ($overwrite !== null) {
			$headers['Overwrite'] = $overwrite;
		}
		$request = $this->createStub(IRequest::class);
		$request->method('getRequestUri')->willReturn($uri);

		$dav = new Server($request, $base);
		$dav->server = $this->createPartialMock(SabreServer::class, ['start']);
		$dav->server->httpRequest = new Request($method, $uri, $headers);
		$dav->server->setBaseUri($base);
		$sabre = $dav->server;
		$sabre->expects(self::once())->method('start')->willReturnCallback(function () use ($method, $destinationExists, $view, $sabre): void {
			// Sabre sets the request base URL in start() before parsing DAV paths.
			$sabre->httpRequest->setBaseUrl($sabre->getBaseUri());
			// Model a destination appearing after Sabre has checked the overwrite condition.
			if ($destinationExists) {
				$view->file_put_contents('destination.txt', 'destination contents');
			}
			$result = $method === 'MOVE'
				? $view->rename('source.txt', 'destination.txt')
				: $view->copy('source.txt', 'destination.txt');
			self::assertTrue($result);
		});

		try {
			self::invokePrivate($dav, 'startWithDestinationGuard');
			self::assertFalse($conflict);
		} catch (PreconditionFailed $exception) {
			self::assertTrue($conflict);
			self::assertSame(412, $exception->getHTTPCode());
		}
		self::assertSame('source contents', $storage->file_get_contents('source.txt'));
		self::assertSame($conflict ? 'destination contents' : 'source contents', $storage->file_get_contents('destination.txt'));
	}
}
