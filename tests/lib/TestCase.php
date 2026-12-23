<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OC\App\AppStore\Fetcher\AppFetcher;
use OC\Command\QueueBus;
use OC\DB\Connection;
use OC\DB\ConnectionAdapter;
use OC\Files\AppData\Factory;
use OC\Files\Cache\Storage;
use OC\Files\Config\MountProviderCollection;
use OC\Files\Config\UserMountCache;
use OC\Files\Filesystem;
use OC\Files\SetupManager;
use OC\Files\View;
use OC\Installer;
use OC\Updater;
use OC\User\Session;
use OCP\Command\IBus;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory as IL10NFactory;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Security\ISecureRandom;
use OCP\Server;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerExceptionInterface;

abstract class TestCase extends \PHPUnit\Framework\TestCase {
	private QueueBus $commandBus;

	protected array $services = [];
	/** Original values keyed by config key; null means the key was unset. */
	private array $systemConfigValues = [];

	/** @var class-string-map<T, T&MockObject> */
	protected array $mocks = [];
	/** @var array<string, MockObject&ICache> */
	protected array $cacheMocks = [];

	protected static array $homeMountProviders;
	protected static array $mountProviders;
	protected static array $rootMountProviders;

	/**
	 * @template T
	 * @param class-string<T> $class
	 * @return T
	 */
	protected function createInstanceWithMocks(string $class, array $overrides = []): object {
		$reflection = new \ReflectionClass($class);
		$constructor = $reflection->getConstructor();
		if ($constructor === null) {
			/* No constructor, return a instance directly */
			return $reflection->newInstance();
		}
		$params = [];
		foreach ($constructor->getParameters() as $parameter) {
			if (isset($overrides[$parameter->getName()])) {
				$params[] = $overrides[$parameter->getName()];
				continue;
			}
			$type = $parameter->getType();
			if ($type === null) {
				$params[] = null;
				continue;
			}
			if (!($type instanceof \ReflectionNamedType)) {
				throw new \TypeError('Not supported');
			}
			if ($type->isBuiltin()) {
				if ($parameter->isOptional()) {
					$params[] = $parameter->getDefaultValue();
					continue;
				}
				throw new \TypeError('Not supported, please override value');
			}
			$className = $type->getName();
			if (isset($overrides[$className])) {
				$params[] = $overrides[$className];
				continue;
			}
			$params[] = $this->getAutoMock($className);
		}
		return $reflection->newInstanceArgs($params);
	}

	/**
	 * @template T of object
	 * @param class-string<T> $className
	 * @return T&MockObject
	 */
	protected function getAutoMock(string $className): MockObject {
		if (isset($this->mocks[$className])) {
			return $this->mocks[$className];
		} else {
			return $this->createAutoMock($className);
		}
	}

	/**
	 * @template T of object
	 * @param class-string<T> $className
	 * @return T&MockObject
	 */
	protected function createAutoMock(string $className): MockObject {
		$mock = $this->createMock($className);
		switch ($className) {
			case IL10N::class:
				// Return the english string with parameters applied
				$mock
					->method('t')
					->willReturnCallback(
						fn (string $text, array $parameters = []) => vsprintf($text, $parameters)
					);
				$mock
					->method('n')
					->willReturnCallback(function (string $textSingular, string $textPlural, int $count, array $args) {
						$text = $count === 1 ? $textSingular : $textPlural;
						$text = str_replace('%n', (string)$count, $text);
						return vsprintf($text, $args);
					});
				break;
			case IL10NFactory::class:
				$mock->method('get')
					->willReturn($this->getAutoMock(IL10N::class));
				break;
			case ICacheFactory::class:
				$mock->method('isAvailable')->willReturn(true);
				$mock->method('isLocalCacheAvailable')->willReturn(true);
				$mock->method('createLocking')->willReturnCallback($this->getCacheAutoMock(...));
				$mock->method('createDistributed')->willReturnCallback($this->getCacheAutoMock(...));
				$mock->method('createLocal')->willReturnCallback($this->getCacheAutoMock(...));
				$mock->method('createInMemory')->willReturnCallback(
					fn (int $capacity): ICache => $this->getCacheAutoMock('InMemory'),
				);
				break;
		}
		$this->mocks[$className] = $mock;
		return $mock;
	}

	/**
	 * @return ICache&MockObject
	 */
	protected function getCacheAutoMock(string $prefix): MockObject {
		if (!isset($this->cacheMocks[$prefix])) {
			$cache = $this->createMock(ICache::class);
			$this->cacheMocks[$prefix] = $cache;
		}
		return $this->cacheMocks[$prefix];
	}

	#[\Override]
	protected function onNotSuccessfulTest(\Throwable $t): never {
		$this->restoreAllServices();
		$this->restoreAllSystemConfig();

		parent::onNotSuccessfulTest($t);
	}

	public function overwriteService(string $name, mixed $newService): bool {
		if (isset($this->services[$name])) {
			return false;
		}

		try {
			$this->services[$name] = Server::get($name);
		} catch (ContainerExceptionInterface $e) {
			$this->services[$name] = false;
		}
		/** @psalm-suppress InternalMethod */
		$container = \OC::$server->getAppContainerForService($name);
		$container = $container ?? \OC::$server;

		/** @psalm-suppress InternalMethod */
		$container->registerService($name, function () use ($newService) {
			return $newService;
		});

		return true;
	}

	public function restoreService(string $name): bool {
		if (isset($this->services[$name])) {
			$oldService = $this->services[$name];

			/** @psalm-suppress InternalMethod */
			$container = \OC::$server->getAppContainerForService($name);
			$container = $container ?? \OC::$server;

			if ($oldService !== false) {
				/** @psalm-suppress InternalMethod */
				$container->registerService($name, function () use ($oldService) {
					return $oldService;
				});
			} else {
				// The service was not registered before the test override.
				// Remove the test registration so the container returns to its prior state.
				/** @psalm-suppress InternalMethod */
				$container->removeFromInternalContainer($name);
			}

			unset($this->services[$name]);
			return true;
		}

		return false;
	}

	public function restoreAllServices(): void {
		foreach ($this->services as $name => $service) {
			$this->restoreService($name);
		}
	}

	/**
	 * Sets a system config value for the duration of the test, restoring the
	 * previous one in tearDown. System config is persisted to config.php, so a
	 * leaked value would outlive the whole run.
	 */
	protected function overwriteSystemConfig(string $key, mixed $value): void {
		$config = Server::get(IConfig::class);

		if (!array_key_exists($key, $this->systemConfigValues)) {
			$this->systemConfigValues[$key] = $config->getSystemValue($key, null);
		}

		$config->setSystemValue($key, $value);
	}

	public function restoreAllSystemConfig(): void {
		if ($this->systemConfigValues === []) {
			return;
		}

		$config = Server::get(IConfig::class);
		foreach ($this->systemConfigValues as $key => $value) {
			// null reads back as the default, so remove the key instead.
			if ($value === null) {
				$config->deleteSystemValue($key);
			} else {
				$config->setSystemValue($key, $value);
			}
		}

		$this->systemConfigValues = [];
	}

	protected function getTestTraits(): array {
		$traits = [];
		$class = $this;
		do {
			$traits = array_merge(class_uses($class), $traits);
		} while ($class = get_parent_class($class));
		foreach ($traits as $trait => $same) {
			$traits = array_merge(class_uses($trait), $traits);
		}
		$traits = array_unique($traits);
		return array_filter($traits, function ($trait) {
			return substr($trait, 0, 5) === 'Test\\';
		});
	}

	#[Override]
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$mountProviderCollection = Server::get(MountProviderCollection::class);
		self::$homeMountProviders = $mountProviderCollection->getHomeProviders();
		self::$mountProviders = $mountProviderCollection->getProviders();
		self::$rootMountProviders = $mountProviderCollection->getRootProviders();

		// Cached statically on first use, resolve it before setUp() blocks database access
		Server::get(IFilenameValidator::class)->isFilenameValid('warmup.txt');
	}

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		// overwrite the command bus with one we can run ourselves
		$this->commandBus = new QueueBus();
		$this->overwriteService('AsyncCommandBus', $this->commandBus);
		$this->overwriteService(IBus::class, $this->commandBus);

		$urlGenerator = Server::get(IURLGenerator::class);
		$urlGeneratorReflection = new \ReflectionClass($urlGenerator);
		$baseUrlProp = $urlGeneratorReflection->getProperty('baseUrl');
		$baseUrlProp->setValue($urlGenerator, 'http://localhost');

		$traits = $this->getTestTraits();
		foreach ($traits as $trait) {
			$methodName = 'setUp' . basename(str_replace('\\', '/', $trait));
			if (method_exists($this, $methodName)) {
				call_user_func([$this, $methodName]);
			}
		}

		// Something outside of our test might have done something with the database already, but we ignore it.
		$this->resetDatabaseStats();
	}

	#[\Override]
	protected function tearDown(): void {
		$this->restoreAllServices();
		$this->restoreAllSystemConfig();

		$databaseAllowed = $this->IsDatabaseAccessAllowed();
		$databaseUsed = $this->wasDatabaseUsed();
		$this->resetDatabaseStats();
		if ($databaseUsed && !$databaseAllowed) {
			$this->fail('The database was used, but it was not allowed');
		}
		// Some test methods using a data provider generate cases that both use and not use the DB
		// Therefore we can't enable this check all the time.
		// It's useful for manually checking if all tests are using the correct group though.
		// 1. DB_UNUSED=1 ./autotest.sh sqlite | grep -B 1 "The database was not used, but it was allowed" | grep "::" | cut -d ":" -f 1 | cut -d " " -f 2 | sort -u
		// 2. Remove the Group attribute from all classes from the output
		// 3. TEST_SELECTION=NODB ./autotest.sh sqlite | grep -B 1 "The database was used, but it was not allowed" | grep "::" | cut -d " " -f 2 | sort -u
		// 4. Add the Group attribute to all methods from the output
		if (!$databaseUsed && $databaseAllowed && getenv('DB_UNUSED') !== false) {
			$this->fail('The database was not used, but it was allowed');
		}
		if ($databaseUsed) {
			$db = Server::get(ConnectionAdapter::class);
			if ($db->inTransaction()) {
				$backtrace = $db->getTransactionBacktrace();
				$db->rollBack();
				$serverRootLength = strlen(\OC::$SERVERROOT);
				$formattedBacktrace = $backtrace ? join("\n", array_map(function (array $trace) use ($serverRootLength): string {
					$file = substr($trace['file'], $serverRootLength);
					return "$file:{$trace['line']} {$trace['function']}";
				}, $backtrace)) : '';
				self::fail("There was a transaction still in progress and needed to be rolled back. Please fix this in your test.\n" . $formattedBacktrace);
			}
		}

		// further cleanup
		$hookExceptions = \OC_Hook::$thrownExceptions;
		\OC_Hook::$thrownExceptions = [];
		Server::get(ILockingProvider::class)->releaseAll();
		if (!empty($hookExceptions)) {
			throw $hookExceptions[0];
		}

		// fail hard if xml errors have not been cleaned up
		$errors = libxml_get_errors();
		libxml_clear_errors();
		if (!empty($errors)) {
			self::assertEquals([], $errors, 'There have been xml parsing errors');
		}

		if ($this->IsDatabaseAccessAllowed()) {
			Storage::getGlobalCache()->clearCache();
		}

		Server::get(UserMountCache::class)->flush();

		// tearDown the traits
		$traits = $this->getTestTraits();
		foreach ($traits as $trait) {
			$methodName = 'tearDown' . basename(str_replace('\\', '/', $trait));
			if (method_exists($this, $methodName)) {
				call_user_func([$this, $methodName]);
			}
		}

		// Clean up encryption state to prevent test pollution
		// This ensures encryption_enabled is reset after each test, preventing
		// MultiKeyEncryptException failures in subsequent tests when encryption
		// is left enabled but user keys don't exist
		try {
			$appConfig = Server::get(IAppConfig::class);
			$currentValue = $appConfig->getValueBool('core', 'encryption_enabled', false);
			if ($currentValue) {
				$appConfig->setValueBool('core', 'encryption_enabled', false);
				$appConfig->deleteKey('core', 'default_encryption_module');
				$appConfig->deleteKey('encryption', 'useMasterKey');
			}
		} catch (\Throwable $e) {
			// Ignore - may be called before bootstrap completes
		}

		self::logout();

		parent::tearDown();
	}

	/**
	 * Allows us to test private methods/properties
	 *
	 * @param object|class-string $object
	 * @return mixed
	 */
	protected static function invokePrivate($object, string $methodName, array $parameters = []) {
		if (is_string($object)) {
			$className = $object;
		} else {
			$className = get_class($object);
		}
		$reflection = new \ReflectionClass($className);

		if ($reflection->hasMethod($methodName)) {
			$method = $reflection->getMethod($methodName);
			return $method->invokeArgs((is_string($object) ? null : $object), $parameters);
		} elseif ($reflection->hasProperty($methodName)) {
			$property = $reflection->getProperty($methodName);

			if (!empty($parameters)) {
				if ($property->isStatic()) {
					$property->setValue(null, array_pop($parameters));
				} else {
					$property->setValue($object, array_pop($parameters));
				}
			}

			if (is_object($object)) {
				return $property->getValue($object);
			}

			return $property->getValue();
		} elseif ($reflection->hasConstant($methodName)) {
			return $reflection->getConstant($methodName);
		}

		return false;
	}

	/**
	 * Returns a unique identifier as uniqid() is not reliable sometimes
	 *
	 * @param string $prefix
	 * @param int $length
	 * @return string
	 */
	protected static function getUniqueID($prefix = '', $length = 13) {
		return $prefix . Server::get(ISecureRandom::class)->generate(
			$length,
			// Do not use dots and slashes as we use the value for file names
			ISecureRandom::CHAR_DIGITS . ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_UPPER
		);
	}

	/**
	 * Filter methods
	 *
	 * Returns all methods of the given class,
	 * that are public or abstract and not in the ignoreMethods list,
	 * to be able to fill onlyMethods() with an inverted list.
	 *
	 * @param string $className
	 * @param string[] $filterMethods
	 * @return string[]
	 */
	public function filterClassMethods(string $className, array $filterMethods): array {
		$class = new \ReflectionClass($className);

		$methods = [];
		foreach ($class->getMethods() as $method) {
			if (($method->isPublic() || $method->isAbstract()) && !in_array($method->getName(), $filterMethods, true)) {
				$methods[] = $method->getName();
			}
		}

		return $methods;
	}

	#[\Override]
	public static function tearDownAfterClass(): void {
		$dataDir = Server::get(IConfig::class)->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data-autotest');
		$db = Server::get(IDBConnection::class);
		if ($db->inTransaction()) {
			$db->rollBack();
			self::fail('There was a transaction still in progress and needed to be rolled back. Please fix this in your test.');
		}

		$queryBuilder = $db->getQueryBuilder();
		self::tearDownAfterClassCleanShares($queryBuilder);
		self::tearDownAfterClassCleanStorages($queryBuilder);
		self::tearDownAfterClassCleanFileCache($queryBuilder);
		self::tearDownAfterClassCleanStrayDataFiles($dataDir);
		self::tearDownAfterClassCleanStrayHooks();
		self::tearDownAfterClassCleanStrayLocks();

		// Ensure we start with fresh instances of some classes to reduce side-effects between tests
		/** @psalm-suppress InternalMethod */
		\OC::$server->removeFromInternalContainer(Factory::class);
		/** @psalm-suppress InternalMethod */
		\OC::$server->removeFromInternalContainer(AppFetcher::class);
		/** @psalm-suppress InternalMethod */
		\OC::$server->removeFromInternalContainer(Installer::class);
		/** @psalm-suppress InternalMethod */
		\OC::$server->removeFromInternalContainer(Updater::class);

		/** @var SetupManager $setupManager */
		$setupManager = Server::get(SetupManager::class);
		$setupManager->tearDown();

		$mountProviderCollection = Server::get(MountProviderCollection::class);
		$mountProviderCollection->clearProviders();
		foreach (self::$homeMountProviders as $homeMountProvider) {
			$mountProviderCollection->registerHomeProvider($homeMountProvider);
		}
		foreach (self::$mountProviders as $mountProvider) {
			$mountProviderCollection->registerProvider($mountProvider);
		}
		foreach (self::$rootMountProviders as $rootMountProvider) {
			$mountProviderCollection->registerRootProvider($rootMountProvider);
		}

		$setupManager->setupRoot();

		parent::tearDownAfterClass();
	}

	/**
	 * Remove all entries from the share table
	 */
	protected static function tearDownAfterClassCleanShares(IQueryBuilder $queryBuilder): void {
		$queryBuilder->delete('share')
			->executeStatement();
	}

	/**
	 * Remove all entries from the storages table
	 */
	protected static function tearDownAfterClassCleanStorages(IQueryBuilder $queryBuilder): void {
		$queryBuilder->delete('storages')
			->executeStatement();
	}

	/**
	 * Remove all entries from the filecache table
	 */
	protected static function tearDownAfterClassCleanFileCache(IQueryBuilder $queryBuilder): void {
		$queryBuilder->delete('filecache')
			->runAcrossAllShards()
			->executeStatement();
	}

	/**
	 * Remove all unused files from the data dir
	 *
	 * @param string $dataDir
	 */
	protected static function tearDownAfterClassCleanStrayDataFiles(string $dataDir): void {
		$knownEntries = [
			'nextcloud.log' => true,
			'audit.log' => true,
			'owncloud.db' => true,
			'.ncdata' => true,
			'..' => true,
			'.' => true,
		];

		if ($dh = opendir($dataDir)) {
			while (($file = readdir($dh)) !== false) {
				if (!isset($knownEntries[$file])) {
					self::tearDownAfterClassCleanStrayDataUnlinkDir($dataDir . '/' . $file);
				}
			}
			closedir($dh);
		}
	}

	/**
	 * Recursive delete files and folders from a given directory
	 *
	 * @param string $dir
	 */
	protected static function tearDownAfterClassCleanStrayDataUnlinkDir(string $dir): void {
		if ($dh = @opendir($dir)) {
			while (($file = readdir($dh)) !== false) {
				if (Filesystem::isIgnoredDir($file)) {
					continue;
				}
				$path = $dir . '/' . $file;
				if (is_dir($path)) {
					self::tearDownAfterClassCleanStrayDataUnlinkDir($path);
				} else {
					@unlink($path);
				}
			}
			closedir($dh);
		}
		@rmdir($dir);
	}

	/**
	 * Clean up the list of hooks
	 */
	protected static function tearDownAfterClassCleanStrayHooks(): void {
		\OC_Hook::clear();
	}

	/**
	 * Clean up the list of locks
	 */
	protected static function tearDownAfterClassCleanStrayLocks(): void {
		Server::get(ILockingProvider::class)->releaseAll();
	}

	/**
	 * Login and setup FS as a given user,
	 * sets the given user as the current user.
	 *
	 * @param string $user user id or empty for a generic FS
	 */
	protected static function loginAsUser(string $user = ''): void {
		self::logout();
		$setupManager = Server::get(SetupManager::class);
		$setupManager->tearDown();
		$userManager = Server::get(IUserManager::class);
		$userSession = Server::get(IUserSession::class);
		$userObject = $userManager->get($user);
		if (!is_null($userObject)) {
			$userSession->setUser($userObject);
			$userObject->updateLastLoginTimestamp();
			$setupManager->setupForUser($userObject);
			$rootFolder = Server::get(IRootFolder::class);
			$rootFolder->getUserFolder($user);
		}
	}

	/**
	 * Logout the current user and tear down the filesystem.
	 */
	protected static function logout(): void {
		Server::get(SetupManager::class)->tearDown();
		$userSession = Server::get(Session::class);
		$userSession->getSession()->set('user_id', '');
		// needed for fully logout
		$userSession->setUser(null);
	}

	/**
	 * Run all commands pushed to the bus
	 */
	protected function runCommands(): void {
		$setupManager = Server::get(SetupManager::class);
		$session = Server::get(IUserSession::class);
		$user = $session->getUser();

		$setupManager->tearDown(); // commands can't reply on the fs being setup
		$this->commandBus->run();
		$setupManager->tearDown();

		if ($user) {
			$setupManager->setupForUser($user);
		}
	}

	/**
	 * Check if the given path is locked with a given type
	 *
	 * @param View $view view
	 * @param string $path path to check
	 * @param int $type lock type
	 * @param bool $onMountPoint true to check the mount point instead of the
	 *                           mounted storage
	 *
	 * @return boolean true if the file is locked with the
	 *                 given type, false otherwise
	 */
	protected function isFileLocked(View $view, string $path, int $type, bool $onMountPoint = false) {
		// Note: this seems convoluted but is necessary because
		// the format of the lock key depends on the storage implementation
		// (in our case mostly md5)

		if ($type === ILockingProvider::LOCK_SHARED) {
			// to check if the file has a shared lock, try acquiring an exclusive lock
			$checkType = ILockingProvider::LOCK_EXCLUSIVE;
		} else {
			// a shared lock cannot be set if exclusive lock is in place
			$checkType = ILockingProvider::LOCK_SHARED;
		}
		try {
			$view->lockFile($path, $checkType, $onMountPoint);
			// no exception, which means the lock of $type is not set
			// clean up
			$view->unlockFile($path, $checkType, $onMountPoint);
			return false;
		} catch (LockedException $e) {
			// we could not acquire the counter-lock, which means
			// the lock of $type was in place
			return true;
		}
	}

	/**
	 * @return list<string>
	 */
	protected function getGroupAnnotations(): array {
		if (method_exists($this, 'getAnnotations')) {
			$annotations = $this->getAnnotations();
			return $annotations['class']['group'] ?? [];
		}

		$reflectionClass = new \ReflectionClass($this);
		/** @psalm-suppress InternalMethod */
		$reflectionMethod = $reflectionClass->getMethod($this->name());
		$doc = ($reflectionClass->getDocComment() ?: '') . "\n" . ($reflectionMethod->getDocComment() ?: '');

		if (class_exists(Group::class)) {
			$attributes = array_map(function (\ReflectionAttribute $attribute): string {
				/** @var Group $group */
				$group = $attribute->newInstance();
				return $group->name();
			}, array_merge($reflectionClass->getAttributes(Group::class), $reflectionMethod->getAttributes(Group::class)));
			if (count($attributes) > 0) {
				return $attributes;
			}
		}
		preg_match_all('#@group\s+(.*?)\n#s', $doc, $annotations);
		return $annotations[1] ?? [];
	}

	protected function IsDatabaseAccessAllowed(): bool {
		$annotations = $this->getGroupAnnotations();
		return in_array('DB', $annotations, true) || in_array('SLOWDB', $annotations, true);
	}

	private function wasDatabaseUsed(): bool {
		$connection = Server::get(Connection::class);
		$databaseStats = $connection->getStats();
		return $databaseStats['built'] > 0 || $databaseStats['executed'] > 0;
	}

	private function resetDatabaseStats(): void {
		$connection = Server::get(Connection::class);
		self::invokePrivate($connection, 'queriesBuilt', [0]);
		self::invokePrivate($connection, 'queriesExecuted', [0]);
	}
}
