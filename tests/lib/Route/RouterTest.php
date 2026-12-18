<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Route;

use OC\Lockdown\LockdownManager;
use OC\Route\Router;
use OCP\App\IAppManager;
use OCP\Diagnostics\IEventLogger;
use OCP\IConfig;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Class RouterTest
 *
 *
 * @package Test\Route
 */
#[\PHPUnit\Framework\Attributes\Group('RoutingWeirdness')]
class RouterTest extends TestCase {
	private Router $router;
	private IAppManager&MockObject $appManager;
	public static bool $ran = false;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		/** @var LoggerInterface $logger */
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('info')
			->willReturnCallback(
				function (string $message, array $data): void {
					$this->fail('Unexpected info log: ' . (string)($data['exception'] ?? $message));
				}
			);

		$this->appManager = $this->createMock(IAppManager::class);

		$this->router = new Router(
			$logger,
			$this->createMock(IRequest::class),
			$this->createMock(IConfig::class),
			$this->createMock(IEventLogger::class),
			$this->createMock(ContainerInterface::class),
			$this->appManager,
		);
	}

	public function testHeartbeat(): void {
		$this->assertEquals('/index.php/heartbeat', $this->router->generate('heartbeat'));
	}

	public function testGenerateConsecutively(): void {
		$this->appManager->expects(self::atLeastOnce())
			->method('cleanAppId')
			->willReturnArgument(0);
		$this->appManager->expects(self::atLeastOnce())
			->method('getAppPath')
			->willReturnCallback(fn (string $appid): string => \OC::$SERVERROOT . '/apps/' . $appid);
		$this->appManager->expects(self::atLeastOnce())
			->method('isAppLoaded')
			->willReturn(true);

		$this->assertEquals('/index.php/apps/files/', $this->router->generate('files.view.index'));

		// the OCS route is the prefixed one for the AppFramework - see /ocs/v1.php for routing details
		$this->assertEquals('/index.php/ocsapp/apps/dav/api/v1/direct', $this->router->generate('ocs.dav.direct.getUrl'));

		// test caching
		$this->assertEquals('/index.php/apps/files/', $this->router->generate('files.view.index'));
	}

	public static function legacyRoutes(): array {
		return [
			'action route, limited token' => ['action', true, false],
			'file route, limited token' => ['file', true, false],
			'action route, normal login' => ['action', false, true],
		];
	}

	#[DataProvider('legacyRoutes')]
	public function testLegacyRoutesRefuseLimitedTokens(string $type, bool $scoped, bool $runs): void {
		$lockdownManager = $this->createMock(LockdownManager::class);
		$lockdownManager->method('isScoped')->willReturn($scoped);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(LockdownManager::class)->willReturn($lockdownManager);
		$router = $this->getMockBuilder(Router::class)
			->setConstructorArgs([
				$this->createMock(LoggerInterface::class),
				$this->createMock(IRequest::class),
				$this->createMock(IConfig::class),
				$this->createMock(IEventLogger::class),
				$container,
				$this->appManager,
			])
			->onlyMethods(['findMatchingRoute'])
			->getMock();

		$file = tempnam(sys_get_temp_dir(), 'legacy-route');
		file_put_contents($file, '<?php \\' . self::class . '::$ran = true;');
		$router->method('findMatchingRoute')
			->willReturn($type === 'action' ? ['action' => static fn () => self::$ran = true] : ['file' => $file]);
		self::$ran = false;

		$router->match('/legacy');
		unlink($file);

		$this->assertSame($runs, self::$ran);
	}
}
