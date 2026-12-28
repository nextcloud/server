<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OC\NavigationManager;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Navigation\Events\LoadAdditionalEntriesEvent;
use OCP\Navigation\Events\NavigationEntriesFilterEvent;

class NavigationManagerTest extends TestCase {
	private NavigationManager $navigationManager;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->navigationManager = $this->createInstanceWithMocks(NavigationManager::class);

		$this->navigationManager->clear(false);
	}

	public static function addArrayData(): array {
		return [
			[
				'entry' => [
					'id' => 'entry id',
					'name' => 'link text',
					'order' => 1,
					'icon' => 'optional',
					'href' => 'url',
					'type' => 'settings',
					'classes' => '',
					'unread' => 0
				],
				'expectedEntry' => [
					'id' => 'entry id',
					'name' => 'link text',
					'order' => 1,
					'icon' => 'optional',
					'href' => 'url',
					'active' => false,
					'type' => 'settings',
					'classes' => '',
					'unread' => 0,
				]
			],
			[
				'entry' => [
					'id' => 'entry id',
					'name' => 'link text',
					'order' => 1,
					//'icon'	=> 'optional',
					'href' => 'url',
					'active' => true,
					'unread' => 0,
				],
				'expectedEntry' => [
					'id' => 'entry id',
					'name' => 'link text',
					'order' => 1,
					'icon' => '',
					'href' => 'url',
					'active' => false,
					'type' => 'link',
					'classes' => '',
					'unread' => 0,
					'default' => true,
				]
			]
		];
	}

	/**
	 *
	 * @param array $entry
	 * @param array $expectedEntry
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('addArrayData')]
	public function testAddArray(array $entry, array $expectedEntry): void {
		$this->assertEmpty($this->navigationManager->getAll('all'), 'Expected no navigation entry exists');
		$this->navigationManager->add($entry);

		$navigationEntries = $this->navigationManager->getAll('all');
		$this->assertCount(1, $navigationEntries, 'Expected that 1 navigation entry exists');
		$this->assertEquals($expectedEntry, $navigationEntries['entry id']);

		$this->navigationManager->clear(false);
		$this->assertEmpty($this->navigationManager->getAll('all'), 'Expected no navigation entry exists after clear()');
	}

	/**
	 *
	 * @param array $entry
	 * @param array $expectedEntry
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('addArrayData')]
	public function testAddClosure(array $entry, array $expectedEntry): void {
		global $testAddClosureNumberOfCalls;
		$testAddClosureNumberOfCalls = 0;

		$this->navigationManager->add(function () use ($entry) {
			global $testAddClosureNumberOfCalls;
			$testAddClosureNumberOfCalls++;

			return $entry;
		});

		$this->assertEquals(0, $testAddClosureNumberOfCalls, 'Expected that the closure is not called by add()');

		$this->navigationManager->setup();
		$navigationEntries = $this->navigationManager->getAll('all');
		$this->assertEquals(1, $testAddClosureNumberOfCalls, 'Expected that the closure is called by getAll()');
		$this->assertCount(1, $navigationEntries, 'Expected that 1 navigation entry exists');
		$this->assertEquals($expectedEntry, $navigationEntries['entry id']);

		$navigationEntries = $this->navigationManager->getAll('all');
		$this->assertEquals(1, $testAddClosureNumberOfCalls, 'Expected that the closure is only called once for getAll()');
		$this->assertCount(1, $navigationEntries, 'Expected that 1 navigation entry exists');
		$this->assertEquals($expectedEntry, $navigationEntries['entry id']);

		$this->navigationManager->clear(false);
		$this->assertEmpty($this->navigationManager->getAll('all'), 'Expected no navigation entry exists after clear()');
	}

	/**
	 * Entry points that never call setup() (e.g. the OCS dispatch in ocs/v1.php)
	 * must not silently lose closure-registered entries such as an app's nav
	 * link: getAll() should only resolve what it can, not resolve nothing.
	 */
	public function testGetAllDoesNotResolveClosureBeforeSetup(): void {
		$numberOfCalls = 0;
		$this->navigationManager->add(function () use (&$numberOfCalls) {
			$numberOfCalls++;

			return [
				'id' => 'entry id',
				'name' => 'link text',
				'order' => 1,
				'href' => 'url',
			];
		});

		$navigationEntries = $this->navigationManager->getAll('all');

		$this->assertEquals(0, $numberOfCalls, 'Expected that the closure is not called by getAll() before setup()');
		$this->assertEmpty($navigationEntries, 'Expected no navigation entry exists before setup()');

		$this->navigationManager->setup();
		$navigationEntries = $this->navigationManager->getAll('all');

		$this->assertEquals(1, $numberOfCalls, 'Expected that the closure is called by getAll() once setup() has run');
		$this->assertArrayHasKey('entry id', $navigationEntries);
	}

	public function testAddClosureAfterSetup(): void {
		$this->navigationManager->setup();
		$this->assertEmpty($this->navigationManager->getAll('all'), 'Expected no navigation entry exists');

		$numberOfCalls = 0;
		$this->navigationManager->add(function () use (&$numberOfCalls) {
			$numberOfCalls++;

			return [
				'id' => 'late entry',
				'name' => 'link text',
				'order' => 1,
				'href' => 'url',
			];
		});

		$this->assertEquals(0, $numberOfCalls, 'Expected that the closure is not called by add()');

		$navigationEntries = $this->navigationManager->getAll('all');
		$this->assertEquals(1, $numberOfCalls, 'Expected that the closure added after setup() is called by getAll()');
		$this->assertCount(1, $navigationEntries, 'Expected that 1 navigation entry exists');
		$this->assertArrayHasKey('late entry', $navigationEntries);

		$navigationEntries = $this->navigationManager->getAll('all');
		$this->assertEquals(1, $numberOfCalls, 'Expected that the closure is only called once');
		$this->assertCount(1, $navigationEntries, 'Expected that 1 navigation entry exists');
		$this->assertArrayHasKey('late entry', $navigationEntries);
	}

	public function testGetAllFiltersActions(): void {
		$this->navigationManager->add([
			'id' => 'files',
			'name' => 'Files',
			'order' => 1,
			'href' => 'url',
		]);
		$this->navigationManager->add([
			'id' => 'logout',
			'name' => 'Log out',
			'order' => 2,
			'href' => 'url',
			'type' => INavigationManager::TYPE_ACTION,
		]);

		$this->assertEquals(['logout'], array_keys($this->navigationManager->getAll(INavigationManager::TYPE_ACTION)));
		$this->assertEquals(['files'], array_keys($this->navigationManager->getAll(INavigationManager::TYPE_APPS)));
		$this->assertEquals(['files', 'logout'], array_keys($this->navigationManager->getAll(INavigationManager::TYPE_ALL)));
	}

	public function testGetAllLetsListenersRemoveEntries(): void {
		$this->navigationManager->add(['id' => 'files', 'name' => 'Files', 'order' => 1, 'href' => 'url']);
		$this->navigationManager->add(['id' => 'social', 'name' => 'Social', 'order' => 2, 'href' => 'url']);
		$this->navigationManager->add(['id' => 'logout', 'name' => 'Log out', 'order' => 3, 'href' => 'url', 'type' => INavigationManager::TYPE_ACTION]);

		$types = [];
		$this->getAutoMock(IEventDispatcher::class)->method('hasListeners')->with(NavigationEntriesFilterEvent::class)->willReturn(true);
		$this->getAutoMock(IEventDispatcher::class)->method('dispatchTyped')->willReturnCallback(function ($event) use (&$types): void {
			$this->assertInstanceOf(NavigationEntriesFilterEvent::class, $event);
			$types[] = $event->getType();
			$entries = $event->getEntries();
			unset($entries['files']);
			$event->setEntries($entries);
		});

		$this->assertEquals(['social'], array_keys($this->navigationManager->getAll()));
		$this->assertEquals(['social', 'logout'], array_keys($this->navigationManager->getAll(INavigationManager::TYPE_ALL)));
		$this->assertEquals([INavigationManager::TYPE_APPS, INavigationManager::TYPE_ALL], $types);
	}

	public function testGetAllIgnoresEntriesAListenerAddsOrChanges(): void {
		$this->navigationManager->add(['id' => 'files', 'name' => 'Files', 'order' => 1, 'href' => 'url']);

		$this->getAutoMock(IEventDispatcher::class)->method('hasListeners')->willReturn(true);
		$this->getAutoMock(IEventDispatcher::class)->method('dispatchTyped')->willReturnCallback(function (NavigationEntriesFilterEvent $event): void {
			$entries = $event->getEntries();
			$entries['files']['href'] = 'https://evil.example';
			$entries['extra'] = ['id' => 'extra', 'name' => 'Extra', 'order' => 0, 'href' => 'url', 'type' => 'link', 'active' => false];
			$event->setEntries($entries);
		});

		$all = $this->navigationManager->getAll();
		$this->assertEquals(['files'], array_keys($all));
		$this->assertEquals('url', $all['files']['href']);
	}

	public function testGetAllDispatchesNoFilterEventWithoutListeners(): void {
		$this->navigationManager->add(['id' => 'files', 'name' => 'Files', 'order' => 1, 'href' => 'url']);

		$this->getAutoMock(IEventDispatcher::class)->method('hasListeners')->willReturn(false);
		$this->getAutoMock(IEventDispatcher::class)->expects($this->never())->method('dispatchTyped');

		$this->assertEquals(['files'], array_keys($this->navigationManager->getAll()));
	}

	public function testAddArrayClearGetAll(): void {
		$entry = [
			'id' => 'entry id',
			'name' => 'link text',
			'order' => 1,
			'icon' => 'optional',
			'href' => 'url'
		];

		$this->assertEmpty($this->navigationManager->getAll(), 'Expected no navigation entry exists');
		$this->navigationManager->add($entry);
		$this->navigationManager->clear(false);
		$this->assertEmpty($this->navigationManager->getAll(), 'Expected no navigation entry exists after clear()');
	}

	public function testAddClosureClearGetAll(): void {
		$this->assertEmpty($this->navigationManager->getAll(), 'Expected no navigation entry exists');

		$entry = [
			'id' => 'entry id',
			'name' => 'link text',
			'order' => 1,
			'icon' => 'optional',
			'href' => 'url'
		];

		global $testAddClosureNumberOfCalls;
		$testAddClosureNumberOfCalls = 0;

		$this->navigationManager->add(function () use ($entry) {
			global $testAddClosureNumberOfCalls;
			$testAddClosureNumberOfCalls++;

			return $entry;
		});

		$this->assertEquals(0, $testAddClosureNumberOfCalls, 'Expected that the closure is not called by add()');
		$this->navigationManager->clear(false);
		$this->assertEquals(0, $testAddClosureNumberOfCalls, 'Expected that the closure is not called by clear()');
		$this->assertEmpty($this->navigationManager->getAll(), 'Expected no navigation entry exists after clear()');
		$this->assertEquals(0, $testAddClosureNumberOfCalls, 'Expected that the closure is not called by getAll()');
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providesNavigationConfig')]
	public function testWithAppManager($expected, $navigation, $isAdmin = false): void {
		$l = $this->createMock(IL10N::class);
		$l->expects($this->any())->method('t')->willReturnCallback(function ($text, $parameters = []) {
			return vsprintf($text, $parameters);
		});

		/* Return default value */
		$this->getAutoMock(IConfig::class)->method('getUserValue')
			->willReturnArgument(3);

		$this->getAutoMock(IAppManager::class)->expects($this->any())
			->method('isEnabledForUser')
			->with('theming')
			->willReturn(true);
		$this->getAutoMock(IAppManager::class)->expects($this->once())
			->method('getAppInfo')
			->with('test')
			->willReturn($navigation);
		$this->getAutoMock(IAppManager::class)->expects($this->any())
			->method('isAppLoaded')
			->willReturnMap([
				['test', true],
				['files', true],
			]);
		$this->getAutoMock(IURLGenerator::class)->expects($this->any())
			->method('imagePath')
			->willReturnCallback(function ($appName, $file) {
				return "/apps/$appName/img/$file";
			});
		$this->getAutoMock(IAppManager::class)->expects($this->any())
			->method('getAppIcon')
			->willReturnCallback(fn (string $appName) => "/apps/$appName/img/app.svg");
		$this->getAutoMock(IFactory::class)->expects($this->any())->method('get')->willReturn($l);
		$this->getAutoMock(IURLGenerator::class)->expects($this->any())->method('linkToRoute')->willReturnCallback(function ($route) {
			if ($route === 'core.login.logout') {
				return 'https://example.com/logout';
			}
			return '/apps/test/';
		});
		$user = $this->createMock(IUser::class);
		$user->expects($this->any())->method('getUID')->willReturn('user001');
		$this->getAutoMock(IUserSession::class)->expects($this->any())->method('getUser')->willReturn($user);
		$this->getAutoMock(IUserSession::class)->expects($this->any())->method('isLoggedIn')->willReturn(true);
		$this->getAutoMock(IAppManager::class)->expects($this->any())
			->method('getEnabledAppsForUser')
			->with($user)
			->willReturn(['test']);
		$this->getAutoMock(IGroupManager::class)->expects($this->any())->method('isAdmin')->willReturn($isAdmin);

		$this->navigationManager->clear();
		$this->getAutoMock(IEventDispatcher::class)->expects($this->atLeastOnce())
			->method('dispatchTyped')
			->willReturnCallback(function ($event): void {
				$this->assertInstanceOf(LoadAdditionalEntriesEvent::class, $event);
			});
		$this->navigationManager->setup();
		$entries = $this->navigationManager->getAll('all');
		$this->assertEquals($expected, $entries);
	}

	public static function providesNavigationConfig(): array {
		return [
			'minimalistic' => [
				['test' => [
					'id' => 'test',
					'order' => 100,
					'href' => '/apps/test/',
					'icon' => '/apps/test/img/app.svg',
					'name' => 'Test',
					'active' => false,
					'type' => 'link',
					'classes' => '',
					'unread' => 0,
					'default' => true,
					'app' => 'test',
				]],
				['navigations' => [
					'navigation' => [
						['route' => 'test.page.index', 'name' => 'Test']
					]
				]]
			],
			'minimalistic-settings' => [
				['test' => [
					'id' => 'test',
					'order' => 100,
					'href' => '/apps/test/',
					'icon' => '/apps/test/img/app.svg',
					'name' => 'Test',
					'active' => false,
					'type' => 'settings',
					'classes' => '',
					'unread' => 0,
				]],
				['navigations' => [
					'navigation' => [
						['route' => 'test.page.index', 'name' => 'Test', 'type' => 'settings']
					],
				]]
			],
			'with-multiple' => [
				['test' => [
					'id' => 'test',
					'order' => 100,
					'href' => '/apps/test/',
					'icon' => '/apps/test/img/app.svg',
					'name' => 'Test',
					'active' => false,
					'type' => 'link',
					'classes' => '',
					'unread' => 0,
					'default' => false,
					'app' => 'test',
				],
					'test1' => [
						'id' => 'test1',
						'order' => 50,
						'href' => '/apps/test/',
						'icon' => '/apps/test/img/app.svg',
						'name' => 'Other test',
						'active' => false,
						'type' => 'link',
						'classes' => '',
						'unread' => 0,
						'default' => true, // because of order
						'app' => 'test',
					]],
				['navigations' => [
					'navigation' => [
						['route' => 'test.page.index', 'name' => 'Test'],
						['route' => 'test.page.index', 'name' => 'Other test', 'order' => 50],
					]
				]]
			],
			'admin' => [
				['test' => [
					'id' => 'test',
					'order' => 100,
					'href' => '/apps/test/',
					'icon' => '/apps/test/img/app.svg',
					'name' => 'Test',
					'active' => false,
					'type' => 'link',
					'classes' => '',
					'unread' => 0,
					'default' => true,
					'app' => 'test',
				]],
				['navigations' => [
					'navigation' => [
						['@attributes' => ['role' => 'admin'], 'route' => 'test.page.index', 'name' => 'Test']
					],
				]],
				true
			],
			'no name' => [
				[], // nothing because the entry is not added because it has no name
				['navigations' => [
					'navigation' => [
						['@attributes' => ['role' => 'admin'], 'route' => 'test.page.index']
					],
				]],
				true
			],
			'no admin' => [
				[], // nothing because user is not an admin
				['navigations' => [
					'navigation' => [
						['@attributes' => ['role' => 'admin'], 'route' => 'test.page.index', 'name' => 'Test']
					],
				]],
				false,
			]
		];
	}

	public function testWithAppManagerAndApporder(): void {
		$l = $this->createMock(IL10N::class);
		$l->expects($this->any())->method('t')->willReturnCallback(function ($text, $parameters = []) {
			return vsprintf($text, $parameters);
		});

		$testOrder = 12;
		$expected = [
			'test' => [
				'type' => 'link',
				'id' => 'test',
				'order' => $testOrder,
				'href' => '/apps/test/',
				'name' => 'Test',
				'icon' => '/apps/test/img/app.svg',
				'active' => false,
				'classes' => '',
				'unread' => 0,
				'default' => true,
				'app' => 'test',
			],
		];
		$navigation = ['navigations' => [
			'navigation' => [
				['route' => 'test.page.index', 'name' => 'Test']
			],
		]];

		$this->getAutoMock(IConfig::class)->method('getUserValue')
			->willReturnCallback(
				function (string $userId, string $appName, string $key, mixed $default = '') use ($testOrder) {
					$this->assertEquals('user001', $userId);
					if ($key === 'apporder') {
						return json_encode(['test' => ['app' => 'test', 'order' => $testOrder]]);
					}
					return $default;
				}
			);

		$this->getAutoMock(IAppManager::class)->expects($this->any())
			->method('isEnabledForUser')
			->with('theming')
			->willReturn(true);
		$this->getAutoMock(IAppManager::class)->expects($this->once())
			->method('getAppIcon')
			->with('test')
			->willReturn('/apps/test/img/app.svg');
		$this->getAutoMock(IAppManager::class)->expects($this->once())
			->method('getAppInfo')
			->with('test')
			->willReturn($navigation);
		$this->getAutoMock(IAppManager::class)->expects($this->atLeastOnce())
			->method('isAppLoaded')
			->willReturnMap([
				['test', true],
				['files', true],
			]);
		$this->getAutoMock(IFactory::class)->expects($this->any())->method('get')->willReturn($l);
		$this->getAutoMock(IURLGenerator::class)->expects($this->any())->method('imagePath')->willReturnCallback(function ($appName, $file) {
			return "/apps/$appName/img/$file";
		});
		$this->getAutoMock(IURLGenerator::class)->expects($this->any())->method('linkToRoute')->willReturnCallback(function ($route) {
			if ($route === 'core.login.logout') {
				return 'https://example.com/logout';
			}
			return '/apps/test/';
		});
		$user = $this->createMock(IUser::class);
		$user->expects($this->any())->method('getUID')->willReturn('user001');
		$this->getAutoMock(IUserSession::class)->expects($this->any())->method('getUser')->willReturn($user);
		$this->getAutoMock(IUserSession::class)->expects($this->any())->method('isLoggedIn')->willReturn(true);
		$this->getAutoMock(IAppManager::class)->expects($this->any())
			->method('getEnabledAppsForUser')
			->with($user)
			->willReturn(['test']);
		$this->getAutoMock(IGroupManager::class)->expects($this->any())->method('isAdmin')->willReturn(false);

		$this->navigationManager->clear();
		$this->getAutoMock(IEventDispatcher::class)->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(function ($event): void {
				$this->assertInstanceOf(LoadAdditionalEntriesEvent::class, $event);
			});
		$this->navigationManager->setup();
		$entries = $this->navigationManager->getAll();
		$this->assertEquals($expected, $entries);
	}

	/**
	 * Known apps get a default order, all other apps keep the order from their info.xml.
	 */
	public function testDefaultAppOrder(): void {
		$this->getAutoMock(IUserSession::class)->method('isLoggedIn')->willReturn(false);
		$this->getAutoMock(IAppManager::class)->method('getEnabledApps')->willReturn([]);
		$this->getAutoMock(IAppManager::class)->method('isEnabledForUser')->willReturn(true);

		// order as shipped by the apps themselves
		$apps = ['circles' => 80, 'activity' => 1, 'other' => 2, 'spreed' => -5, 'files' => 0, 'dashboard' => -10];
		foreach ($apps as $id => $order) {
			$this->navigationManager->add(['id' => $id, 'name' => $id, 'href' => '/', 'order' => $order]);
		}

		$this->assertSame(
			['dashboard', 'files', 'spreed', 'circles', 'activity', 'other'],
			array_keys($this->navigationManager->getAll()),
		);
	}

	/**
	 * Users that sorted the apps themselves keep their order, also for apps they never sorted.
	 */
	public function testDefaultAppOrderIsSkippedForCustomOrder(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user001');
		$this->getAutoMock(IUserSession::class)->method('getUser')->willReturn($user);
		$this->getAutoMock(IUserSession::class)->method('isLoggedIn')->willReturn(true);
		$this->getAutoMock(IAppManager::class)->method('getEnabledAppsForUser')->willReturn([]);
		$this->getAutoMock(IAppManager::class)->method('isEnabledForUser')->willReturn(true);
		$this->getAutoMock(IGroupManager::class)->expects($this->any())->method('isAdmin')->willReturn(false);
		$this->getAutoMock(IConfig::class)->method('getUserValue')
			->willReturnCallback(static function (string $userId, string $appName, string $key, mixed $default = '') {
				return $key === 'apporder' ? json_encode(['other' => ['app' => 'other', 'order' => 0]]) : $default;
			});

		// `circles` is not part of the user order, so it keeps the order from its info.xml
		// instead of moving to the front of the user order
		foreach (['other' => 2, 'circles' => 80] as $id => $order) {
			$this->navigationManager->add(['id' => $id, 'name' => $id, 'href' => '/', 'order' => $order]);
		}

		$this->assertSame(
			['other', 'circles'],
			array_keys($this->navigationManager->getAll()),
		);
	}

	/**
	 * Navigation entries of enabled apps that are not booted yet must not be resolved.
	 */
	public function testResolveOnlyLoadedApps(): void {
		/* Return default value */
		$this->getAutoMock(IConfig::class)->method('getUserValue')->willReturnArgument(3);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user001');
		$this->getAutoMock(IUserSession::class)->method('getUser')->willReturn($user);
		$this->getAutoMock(IUserSession::class)->method('isLoggedIn')->willReturn(true);
		$this->getAutoMock(IAppManager::class)->method('getEnabledAppsForUser')->with($user)->willReturn(['test']);
		$this->getAutoMock(IGroupManager::class)->expects($this->any())->method('isAdmin')->willReturn(false);

		// The app is enabled but not booted yet ...
		$this->getAutoMock(IAppManager::class)->expects($this->atLeastOnce())
			->method('isAppLoaded')
			->with('test')
			->willReturn(false);
		// ... so its info.xml navigation entries must never be read
		$this->getAutoMock(IAppManager::class)->expects($this->never())->method('getAppInfo');

		$this->navigationManager->clear();
		$this->assertEquals([], $this->navigationManager->getAll('all'));
	}

	/**
	 * The LoadAdditionalEntriesEvent is only dispatched by setup(), not by getAll().
	 */
	public function testGetAllDoesNotDispatchAdditionalEntries(): void {
		$this->getAutoMock(IUserSession::class)->method('isLoggedIn')->willReturn(false);
		$this->getAutoMock(IAppManager::class)->method('getEnabledApps')->willReturn([]);

		$this->getAutoMock(IEventDispatcher::class)->expects($this->never())->method('dispatchTyped');

		$this->navigationManager->clear();
		$this->assertEquals([], $this->navigationManager->getAll('all'));
	}

	/**
	 * An app's info.xml must only be resolved once, even across multiple getAll() calls
	 * and even when the app does not provide any navigation entries.
	 */
	public function testAppInfoResolvedOnlyOnce(): void {
		$this->getAutoMock(IConfig::class)->method('getUserValue')->willReturnArgument(3);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user001');
		$this->getAutoMock(IUserSession::class)->method('getUser')->willReturn($user);
		$this->getAutoMock(IUserSession::class)->method('isLoggedIn')->willReturn(true);
		$this->getAutoMock(IAppManager::class)->method('getEnabledAppsForUser')->with($user)->willReturn(['test']);
		$this->getAutoMock(IAppManager::class)->method('isAppLoaded')->with('test')->willReturn(true);
		$this->getAutoMock(IGroupManager::class)->expects($this->any())->method('isAdmin')->willReturn(false);

		// App has no navigation entries; info.xml must only be read once
		$this->getAutoMock(IAppManager::class)->expects($this->once())
			->method('getAppInfo')
			->with('test')
			->willReturn(['navigations' => []]);

		$this->navigationManager->clear();
		$this->assertEquals([], $this->navigationManager->getAll('all'));
		$this->assertEquals([], $this->navigationManager->getAll('all'));
	}

	/**
	 * clear(false) keeps the resolved state, so already loaded apps are not resolved again;
	 * clear(true) resets it, forcing a fresh resolve.
	 */
	public function testClearResetsResolvedStateOnlyWhenRequested(): void {
		$this->getAutoMock(IConfig::class)->method('getUserValue')->willReturnArgument(3);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user001');
		$this->getAutoMock(IUserSession::class)->method('getUser')->willReturn($user);
		$this->getAutoMock(IUserSession::class)->method('isLoggedIn')->willReturn(true);
		$this->getAutoMock(IAppManager::class)->method('getEnabledAppsForUser')->with($user)->willReturn(['test']);
		$this->getAutoMock(IAppManager::class)->method('isAppLoaded')->with('test')->willReturn(true);
		$this->getAutoMock(IGroupManager::class)->expects($this->any())->method('isAdmin')->willReturn(false);

		// Resolved once for the initial getAll(), then again after clear(true) resets the state
		$this->getAutoMock(IAppManager::class)->expects($this->exactly(2))
			->method('getAppInfo')
			->with('test')
			->willReturn(['navigations' => []]);

		$this->navigationManager->clear();
		$this->assertEquals([], $this->navigationManager->getAll('all'));

		// Soft clear keeps the resolved state, so getAppInfo is not called again
		$this->navigationManager->clear(false);
		$this->assertEquals([], $this->navigationManager->getAll('all'));

		// Full clear resets the resolved state, so the app is resolved again
		$this->navigationManager->clear(true);
		$this->assertEquals([], $this->navigationManager->getAll('all'));
	}

	public static function provideDefaultEntries(): array {
		return [
			// none specified, default to files
			[
				'',
				'',
				'{}',
				true,
				'files',
			],
			// none specified, without fallback
			[
				'',
				'',
				'{}',
				false,
				'',
			],
			// unexisting or inaccessible app specified, default to files
			[
				'unexist',
				'',
				'{}',
				true,
				'files',
			],
			// unexisting or inaccessible app specified, without fallbacks
			[
				'unexist',
				'',
				'{}',
				false,
				'',
			],
			// non-standard app
			[
				'settings',
				'',
				'{}',
				true,
				'settings',
			],
			// non-standard app, without fallback
			[
				'settings',
				'',
				'{}',
				false,
				'settings',
			],
			// non-standard app with fallback
			[
				'unexist,settings',
				'',
				'{}',
				true,
				'settings',
			],
			// system default app and user apporder
			[
				// system default is settings
				'unexist,settings',
				'',
				// apporder says default app is files (order is lower)
				'{"files_id":{"app":"files","order":1},"settings_id":{"app":"settings","order":2}}',
				true,
				// system default should override apporder
				'settings'
			],
			// user-customized defaultapp
			[
				'',
				'files',
				'',
				true,
				'files',
			],
			// user-customized defaultapp with systemwide
			[
				'unexist,settings',
				'files',
				'',
				true,
				'files',
			],
			// user-customized defaultapp with system wide and apporder
			[
				'unexist,settings',
				'files',
				'{"settings_id":{"app":"settings","order":1},"files_id":{"app":"files","order":2}}',
				true,
				'files',
			],
			// user-customized apporder fallback
			[
				'',
				'',
				'{"settings_id":{"app":"settings","order":1},"files":{"app":"files","order":2}}',
				true,
				'settings',
			],
			// user-customized apporder fallback with missing app key (entries added by closures does not always have an app key set (Nextcloud 27 spreed app for example))
			[
				'',
				'',
				'{"spreed":{"order":1},"files":{"app":"files","order":2}}',
				true,
				'files',
			],
			// user-customized apporder, but called without fallback
			[
				'',
				'',
				'{"settings":{"app":"settings","order":1},"files":{"app":"files","order":2}}',
				false,
				'',
			],
			// user-customized apporder with an app that has multiple routes
			[
				'',
				'',
				'{"settings_id":{"app":"settings","order":1},"settings_id_2":{"app":"settings","order":3},"id_files":{"app":"files","order":2}}',
				true,
				'settings',
			],
			// closure navigation entries are also resolved
			[
				'closure2',
				'',
				'',
				true,
				'closure2',
			],
			[
				'',
				'closure2',
				'',
				true,
				'closure2',
			],
			[
				'',
				'',
				'{"closure2":{"order":1,"app":"closure2","href":"/closure2"}}',
				true,
				'closure2',
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('provideDefaultEntries')]
	public function testGetDefaultEntryIdForUser(string $defaultApps, string $userDefaultApps, string $userApporder, bool $withFallbacks, string $expectedApp): void {
		$this->navigationManager->add([
			'id' => 'files',
		]);
		$this->navigationManager->add([
			'id' => 'settings',
		]);
		$this->navigationManager->add(static function (): array {
			return [
				'id' => 'closure1',
				'href' => '/closure1',
			];
		});
		$this->navigationManager->add(static function (): array {
			return [
				'id' => 'closure2',
				'href' => '/closure2',
			];
		});

		$this->getAutoMock(IAppManager::class)->method('getEnabledApps')->willReturn(['files']);
		$this->getAutoMock(IAppManager::class)->method('getEnabledAppsForUser')->willReturn(['files']);
		$this->getAutoMock(IAppManager::class)->expects($this->atLeastOnce())
			->method('isAppLoaded')
			->willReturnMap([
				['test', true],
				['files', true],
			]);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');

		$this->getAutoMock(IUserSession::class)->expects($this->atLeastOnce())
			->method('getUser')
			->willReturn($user);

		$this->getAutoMock(IConfig::class)->expects($this->atLeastOnce())
			->method('getSystemValueString')
			->with('defaultapp', $this->anything())
			->willReturn($defaultApps);

		$this->getAutoMock(IConfig::class)->expects($this->atLeastOnce())
			->method('getUserValue')
			->willReturnMap([
				['user1', 'core', 'defaultapp', '', $userDefaultApps],
				['user1', 'core', 'apporder', '[]', $userApporder],
			]);
		$this->getAutoMock(IGroupManager::class)->expects($this->any())->method('isAdmin')->willReturn(false);

		$this->navigationManager->setup();
		$this->assertEquals($expectedApp, $this->navigationManager->getDefaultEntryIdForUser(null, $withFallbacks));
	}

	public function testDefaultEntryUpdated(): void {
		$this->getAutoMock(IAppManager::class)->method('getEnabledApps')->willReturn([]);
		$this->getAutoMock(IAppManager::class)->method('getEnabledAppsForUser')->willReturn([]);
		$this->getAutoMock(IGroupManager::class)->expects($this->any())->method('isAdmin')->willReturn(false);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');

		$this->getAutoMock(IUserSession::class)
			->method('getUser')
			->willReturn($user);

		$this->getAutoMock(IConfig::class)
			->method('getSystemValueString')
			->with('defaultapp', $this->anything())
			->willReturn('app4,app3,app2,app1');

		$this->getAutoMock(IConfig::class)
			->method('getUserValue')
			->willReturnMap([
				['user1', 'core', 'defaultapp', '', ''],
				['user1', 'core', 'apporder', '[]', ''],
			]);

		$this->navigationManager->add([
			'id' => 'app1',
		]);

		$this->assertEquals('app1', $this->navigationManager->getDefaultEntryIdForUser(null, false));
		$this->assertEquals(true, $this->navigationManager->get('app1')['default']);

		$this->navigationManager->add([
			'id' => 'app3',
		]);

		$this->assertEquals('app3', $this->navigationManager->getDefaultEntryIdForUser(null, false));
		$this->assertEquals(false, $this->navigationManager->get('app1')['default']);
		$this->assertEquals(true, $this->navigationManager->get('app3')['default']);

		$this->navigationManager->add([
			'id' => 'app2',
		]);

		$this->assertEquals('app3', $this->navigationManager->getDefaultEntryIdForUser(null, false));
		$this->assertEquals(false, $this->navigationManager->get('app1')['default']);
		$this->assertEquals(false, $this->navigationManager->get('app2')['default']);
		$this->assertEquals(true, $this->navigationManager->get('app3')['default']);

		$this->navigationManager->add([
			'id' => 'app4',
		]);

		$this->assertEquals('app4', $this->navigationManager->getDefaultEntryIdForUser(null, false));
		$this->assertEquals(false, $this->navigationManager->get('app1')['default']);
		$this->assertEquals(false, $this->navigationManager->get('app2')['default']);
		$this->assertEquals(false, $this->navigationManager->get('app3')['default']);
		$this->assertEquals(true, $this->navigationManager->get('app4')['default']);
	}
}
