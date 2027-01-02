<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Test\Config;

use OC\Config\ConfigManager;
use OC\Config\PresetManager;
use OC\Config\UserConfig;
use OC\Config\UserConfigEntry;
use OC\DB\Connection;
use OCP\Config\Exceptions\TypeConflictException;
use OCP\Config\Exceptions\UnknownKeyException;
use OCP\Config\IUserConfig;
use OCP\Config\ValueType;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Security\ICrypto;
use OCP\Server;
use OCP\User\Events\UserConfigChangedEvent;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Class UserPreferencesTest
 *
 *
 * @package Test
 */
#[\PHPUnit\Framework\Attributes\Group('DB')]
class UserConfigTest extends TestCase {
	protected IDBConnection $connection;
	private IConfig $config;
	private ConfigManager $configManager;
	private PresetManager $presetManager;
	private LoggerInterface $logger;
	private ICrypto $crypto;
	private IEventDispatcher $dispatcher;
	private static array $originalPreferences;

	/**
	 * @var array<string, array<string, array<array<string, string, int, bool, bool>>> [userId => [appId => prefKey, prefValue, valueType, lazy, sensitive]]]
	 */
	private static array $basePreferences
		= [
			'user1'
				=> [
					'app1' => [
						'key1' => ['key1', 'value1'],
						'key22' => ['key22', '31'],
						'fast_string' => ['fast_string', 'f_value', ValueType::STRING],
						'lazy_string' => ['lazy_string', 'l_value', ValueType::STRING, true],
						'fast_string_sensitive' => [
							'fast_string_sensitive', 'fs_value', ValueType::STRING, false, UserConfig::FLAG_SENSITIVE
						],
						'lazy_string_sensitive' => [
							'lazy_string_sensitive', 'ls_value', ValueType::STRING, true, UserConfig::FLAG_SENSITIVE
						],
						'fast_int' => ['fast_int', 11, ValueType::INT],
						'lazy_int' => ['lazy_int', 12, ValueType::INT, true],
						'fast_int_sensitive' => ['fast_int_sensitive', 2024, ValueType::INT, false, UserConfig::FLAG_SENSITIVE],
						'lazy_int_sensitive' => ['lazy_int_sensitive', 2048, ValueType::INT, true, UserConfig::FLAG_SENSITIVE],
						'fast_float' => ['fast_float', 3.14, ValueType::FLOAT],
						'lazy_float' => ['lazy_float', 3.14159, ValueType::FLOAT, true],
						'fast_float_sensitive' => [
							'fast_float_sensitive', 1.41, ValueType::FLOAT, false, UserConfig::FLAG_SENSITIVE
						],
						'lazy_float_sensitive' => [
							'lazy_float_sensitive', 1.4142, ValueType::FLOAT, true, UserConfig::FLAG_SENSITIVE
						],
						'fast_array' => ['fast_array', ['year' => 2024], ValueType::ARRAY],
						'lazy_array' => ['lazy_array', ['month' => 'October'], ValueType::ARRAY, true],
						'fast_array_sensitive' => [
							'fast_array_sensitive', ['password' => 'pwd'], ValueType::ARRAY, false, UserConfig::FLAG_SENSITIVE
						],
						'lazy_array_sensitive' => [
							'lazy_array_sensitive', ['password' => 'qwerty'], ValueType::ARRAY, true, UserConfig::FLAG_SENSITIVE
						],
						'fast_boolean' => ['fast_boolean', true, ValueType::BOOL],
						'fast_boolean_0' => ['fast_boolean_0', false, ValueType::BOOL],
						'lazy_boolean' => ['lazy_boolean', true, ValueType::BOOL, true],
						'lazy_boolean_0' => ['lazy_boolean_0', false, ValueType::BOOL, true],
					],
					'app2' => [
						'key2' => ['key2', 'value2a', ValueType::STRING, false, 0, true],
						'key3' => ['key3', 'value3', ValueType::STRING, true],
						'key4' => ['key4', 'value4', ValueType::STRING, false, UserConfig::FLAG_SENSITIVE],
						'key8' => ['key8', 11, ValueType::INT, false, 0, true],
						'key9' => ['key9', 'value9a', ValueType::STRING],
					],
					'app3' => [
						'key1' => ['key1', 'value123'],
						'key3' => ['key3', 'value3'],
						'key8' => ['key8', 12, ValueType::INT, false, UserConfig::FLAG_SENSITIVE, true],
						'key9' => ['key9', 'value9b', ValueType::STRING, false, UserConfig::FLAG_SENSITIVE],
						'key10' => ['key10', true, ValueType::BOOL, false, 0, true],
					],
					'only-lazy' => [
						'key1' => ['key1', 'value456', ValueType::STRING, true, 0, true],
						'key2' => ['key2', 'value2c', ValueType::STRING, true, UserConfig::FLAG_SENSITIVE],
						'key3' => ['key3', 42, ValueType::INT, true],
						'key4' => ['key4', 17.42, ValueType::FLOAT, true],
						'key5' => ['key5', true, ValueType::BOOL, true],
					]
				],
			'user2'
				=> [
					'app1' => [
						'1' => ['1', 'value1'],
						'2' => ['2', 'value2', ValueType::STRING, true, UserConfig::FLAG_SENSITIVE],
						'3' => ['3', 17, ValueType::INT, true],
						'4' => ['4', 42, ValueType::INT, false, UserConfig::FLAG_SENSITIVE],
						'5' => ['5', 17.42, ValueType::FLOAT, false],
						'6' => ['6', true, ValueType::BOOL, false],
					],
					'app2' => [
						'key2' => ['key2', 'value2b', ValueType::STRING, false, 0, true],
						'key3' => ['key3', 'value3', ValueType::STRING, true],
						'key4' => ['key4', 'value4', ValueType::STRING, false, UserConfig::FLAG_SENSITIVE],
						'key8' => ['key8', 12, ValueType::INT, false, 0, true],
					],
					'app3' => [
						'key10' => ['key10', false, ValueType::BOOL, false, 0, true],
					],
					'only-lazy' => [
						'key1' => ['key1', 'value1', ValueType::STRING, true, 0, true]
					]
				],
			'user3'
				=> [
					'app2' => [
						'key2' => ['key2', 'value2c', ValueType::MIXED, false, 0, true],
						'key3' => ['key3', 'value3', ValueType::STRING, true, ],
						'key4' => ['key4', 'value4', ValueType::STRING, false, UserConfig::FLAG_SENSITIVE],
						'fast_string_sensitive' => [
							'fast_string_sensitive', 'fs_value', ValueType::STRING, false, UserConfig::FLAG_SENSITIVE
						],
						'lazy_string_sensitive' => [
							'lazy_string_sensitive', 'ls_value', ValueType::STRING, true, UserConfig::FLAG_SENSITIVE
						],
					],
					'only-lazy' => [
						'key3' => ['key3', 'value3', ValueType::STRING, true]
					]
				],
			'user4'
				=> [
					'app2' => [
						'key1' => ['key1', 'value1'],
						'key2' => ['key2', 'value2A', ValueType::MIXED, false, 0, true],
						'key3' => ['key3', 'value3', ValueType::STRING, true,],
						'key4' => ['key4', 'value4', ValueType::STRING, false, UserConfig::FLAG_SENSITIVE],
					],
					'app3' => [
						'key10' => ['key10', true, ValueType::BOOL, false, 0, true],
					],
					'only-lazy' => [
						'key1' => ['key1', 123, ValueType::INT, true, 0, true]
					]
				],
			'user5'
				=> [
					'app1' => [
						'key1' => ['key1', 'value1']
					],
					'app2' => [
						'key8' => ['key8', 12, ValueType::INT, false, 0, true]
					],
					'only-lazy' => [
						'key1' => ['key1', 'value1', ValueType::STRING, true, 0, true]
					]
				],
		];

	#[\Override]
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		// storing current preferences, restored after the class
		$sql = Server::get(IDBConnection::class)->getQueryBuilder();
		$sql->select('*')
			->from('preferences');
		$result = $sql->executeQuery();
		self::$originalPreferences = $result->fetchAllAssociative();
		$result->closeCursor();
	}

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->connection = Server::get(IDBConnection::class);
		$this->config = Server::get(IConfig::class);
		$this->configManager = Server::get(ConfigManager::class);
		$this->presetManager = Server::get(PresetManager::class);
		$this->logger = Server::get(LoggerInterface::class);
		$this->crypto = Server::get(ICrypto::class);
		$this->dispatcher = Server::get(IEventDispatcher::class);

		// One transaction, so the rows aren't committed one by one
		try {
			$this->connection->beginTransaction();
			$sql = $this->connection->getQueryBuilder();
			$sql->delete('preferences');
			$sql->executeStatement();

			$sql = $this->connection->getQueryBuilder();
			$sql->insert('preferences')
				->values(
					[
						'userid' => $sql->createParameter('userid'),
						'appid' => $sql->createParameter('appid'),
						'configkey' => $sql->createParameter('configkey'),
						'configvalue' => $sql->createParameter('configvalue'),
						'type' => $sql->createParameter('type'),
						'lazy' => $sql->createParameter('lazy'),
						'flags' => $sql->createParameter('flags'),
						'indexed' => $sql->createParameter('indexed')
					]
				);

			foreach (self::$basePreferences as $userId => $userData) {
				foreach ($userData as $appId => $appData) {
					foreach ($appData as $key => $row) {
						$value = $row[1];
						$type = ($row[2] ?? ValueType::MIXED)->value;

						if ($type === ValueType::ARRAY->value) {
							$value = json_encode($value);
						}

						if ($type === ValueType::BOOL->value && $value === false) {
							$value = '0';
						}

						$flags = $row[4] ?? 0;
						if ((UserConfig::FLAG_SENSITIVE & $flags) !== 0) {
							if (!isset(self::$basePreferences[$userId][$appId][$key]['encrypted'])) {
								$value = self::invokePrivate(UserConfigEntry::class, 'ENCRYPTION_PREFIX')
									. $this->crypto->encrypt((string)$value);
								self::$basePreferences[$userId][$appId][$key]['encrypted'] = $value;
							} else {
								$value = self::$basePreferences[$userId][$appId][$key]['encrypted'];
							}
						} else {
							$indexed = (($row[5] ?? false) === true) ? $value : '';
						}

						$sql->setParameters(
							[
								'userid' => $userId,
								'appid' => $appId,
								'configkey' => $row[0],
								'configvalue' => $value,
								'type' => $type,
								'lazy' => (($row[3] ?? false) === true) ? 1 : 0,
								'flags' => $flags,
								'indexed' => $indexed ?? ''
							]
						)->executeStatement();
					}
				}
			}
			$this->connection->commit();
		} catch (\Throwable $e) {
			if ($this->connection->inTransaction()) {
				$this->connection->rollBack();
			}
			throw $e;
		}
	}

	#[\Override]
	public static function tearDownAfterClass(): void {
		$connection = Server::get(IDBConnection::class);
		try {
			$connection->beginTransaction();
			$sql = $connection->getQueryBuilder();
			$sql->delete('preferences');
			$sql->executeStatement();

			$sql = $connection->getQueryBuilder();
			$sql->insert('preferences')
				->values(
					[
						'userid' => $sql->createParameter('userid'),
						'appid' => $sql->createParameter('appid'),
						'configkey' => $sql->createParameter('configkey'),
						'configvalue' => $sql->createParameter('configvalue'),
						'lazy' => $sql->createParameter('lazy'),
						'type' => $sql->createParameter('type'),
					]
				);

			foreach (self::$originalPreferences as $configs) {
				$sql->setParameter('userid', $configs['userid'])
					->setParameter('appid', $configs['appid'])
					->setParameter('configkey', $configs['configkey'])
					->setParameter('configvalue', $configs['configvalue'])
					->setParameter('lazy', ((int)$configs['lazy'] === 1) ? '1' : '0')
					->setParameter('type', $configs['type']);
				$sql->executeStatement();
			}
			$connection->commit();
			self::$originalPreferences = [];
		} catch (\Throwable $e) {
			if ($connection->inTransaction()) {
				$connection->rollBack();
			}
			throw $e;
		} finally {
			parent::tearDownAfterClass();
		}
	}

	/**
	 * @param array $preLoading preload the 'fast' cache for a list of users)
	 */
	private function generateUserConfig(array $preLoading = []): IUserConfig {
		$userConfig = new UserConfig(
			$this->connection,
			$this->config,
			$this->configManager,
			$this->presetManager,
			$this->logger,
			$this->crypto,
			$this->dispatcher
		);
		$msg = ' generateUserConfig() failed to confirm cache status';

		// confirm cache status
		$status = $userConfig->statusCache();
		$this->assertSame([], $status['fastCache'], $msg);
		$this->assertSame([], $status['lazyCache'], $msg);
		foreach ($preLoading as $preLoadUser) {
			// simple way to initiate the load of non-lazy preferences values in cache
			$userConfig->getValueString($preLoadUser, 'core', 'preload');

			// confirm cache status
			$status = $userConfig->statusCache();
			$this->assertTrue(isset($status['fastCache'][$preLoadUser]), $msg);
			$this->assertFalse(isset($status['lazyCache'][$preLoadUser]), $msg);

			$apps = array_values(array_diff(array_keys(self::$basePreferences[$preLoadUser]), ['only-lazy']));
			$this->assertEqualsCanonicalizing($apps, array_keys($status['fastCache'][$preLoadUser]), $msg);
			$this->assertSame([], $status['lazyCache'][$preLoadUser] ?? [], $msg);
		}

		return $userConfig;
	}

	public function testGetUserIdsEmpty(): void {
		$userConfig = $this->generateUserConfig();
		$this->assertEqualsCanonicalizing(array_keys(self::$basePreferences), $userConfig->getUserIds());
	}

	public function testGetUserIds(): void {
		$userConfig = $this->generateUserConfig();
		$this->assertEqualsCanonicalizing(['user1', 'user2', 'user5'], $userConfig->getUserIds('app1'));
	}

	public function testGetApps(): void {
		$userConfig = $this->generateUserConfig();
		$this->assertEqualsCanonicalizing(
			array_keys(self::$basePreferences['user1']), $userConfig->getApps('user1')
		);
	}

	public function testGetKeys(): void {
		$userConfig = $this->generateUserConfig(['user1']);
		$this->assertEqualsCanonicalizing(
			array_keys(self::$basePreferences['user1']['app1']), $userConfig->getKeys('user1', 'app1')
		);
	}

	public static function providerHasKey(): array {
		return [
			['user1', 'app1', 'key1', false, true],
			['user0', 'app1', 'key1', false, false],
			['user1', 'app1', 'key1', true, false],
			['user1', 'app1', 'key0', false, false],
			['user1', 'app1', 'key0', true, false],
			['user1', 'app1', 'fast_string_sensitive', false, true],
			['user1', 'app1', 'lazy_string_sensitive', true, true],
			['user2', 'only-lazy', 'key1', false, false],
			['user2', 'only-lazy', 'key1', true, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerHasKey')]
	public function testHasKey(string $userId, string $appId, string $key, ?bool $lazy, bool $result): void {
		$userConfig = $this->generateUserConfig();
		$this->assertEquals($result, $userConfig->hasKey($userId, $appId, $key, $lazy));
	}

	public static function providerIsSensitive(): array {
		return [
			['user1', 'app1', 'key1', false, false, false],
			['user0', 'app1', 'key1', false, false, true],
			['user1', 'app1', 'key1', true, false, true],
			['user1', 'app1', 'key1', null, false, false],
			['user1', 'app1', 'key0', false, false, true],
			['user1', 'app1', 'key0', true, false, true],
			['user1', 'app1', 'fast_string_sensitive', false, true, false],
			['user1', 'app1', 'lazy_string_sensitive', true, true, false],
			['user1', 'app1', 'fast_string_sensitive', true, true, true],
			['user1', 'app1', 'lazy_string_sensitive', false, true, true],
			['user1', 'app1', 'lazy_string_sensitive', null, true, false],
			['user2', 'only-lazy', 'key1', false, false, true],
			['user2', 'only-lazy', 'key1', true, false, false],
			['user2', 'only-lazy', 'key1', null, false, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerIsSensitive')]
	public function testIsSensitive(
		string $userId,
		string $appId,
		string $key,
		?bool $lazy,
		bool $result,
		bool $exception,
	): void {
		$userConfig = $this->generateUserConfig();
		if ($exception) {
			$this->expectException(UnknownKeyException::class);
		}

		$this->assertEquals($result, $userConfig->isSensitive($userId, $appId, $key, $lazy));
	}

	public static function providerIsLazy(): array {
		return [
			['user1', 'app1', 'key1', false, false],
			['user0', 'app1', 'key1', false, true],
			['user1', 'app1', 'key0', false, true],
			['user1', 'app1', 'key0', false, true],
			['user1', 'app1', 'fast_string_sensitive', false, false],
			['user1', 'app1', 'lazy_string_sensitive', true, false],
			['user2', 'only-lazy', 'key1', true, false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerIsLazy')]
	public function testIsLazy(
		string $userId,
		string $appId,
		string $key,
		bool $result,
		bool $exception,
	): void {
		$userConfig = $this->generateUserConfig();
		if ($exception) {
			$this->expectException(UnknownKeyException::class);
		}

		$this->assertEquals($result, $userConfig->isLazy($userId, $appId, $key));
	}

	public static function providerIsLazyInvalidParams(): array {
		return [
			['', 'app1', 'key1'],
			['user1', 'app1', str_repeat('k', 65)],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerIsLazyInvalidParams')]
	public function testIsLazyInvalidParams(string $userId, string $appId, string $key): void {
		$userConfig = $this->generateUserConfig();
		$this->expectException(\InvalidArgumentException::class);
		$userConfig->isLazy($userId, $appId, $key);
	}

	public static function providerGetValues(): array {
		return [
			[
				'user1', 'app1', '', true,
				[
					'fast_array' => ['year' => 2024],
					'fast_array_sensitive' => '***REMOVED SENSITIVE VALUE***',
					'fast_boolean' => true,
					'fast_boolean_0' => false,
					'fast_float' => 3.14,
					'fast_float_sensitive' => '***REMOVED SENSITIVE VALUE***',
					'fast_int' => 11,
					'fast_int_sensitive' => '***REMOVED SENSITIVE VALUE***',
					'fast_string' => 'f_value',
					'fast_string_sensitive' => '***REMOVED SENSITIVE VALUE***',
					'key1' => 'value1',
					'key22' => '31',
					'lazy_array' => ['month' => 'October'],
					'lazy_array_sensitive' => '***REMOVED SENSITIVE VALUE***',
					'lazy_boolean' => true,
					'lazy_boolean_0' => false,
					'lazy_float' => 3.14159,
					'lazy_float_sensitive' => '***REMOVED SENSITIVE VALUE***',
					'lazy_int' => 12,
					'lazy_int_sensitive' => '***REMOVED SENSITIVE VALUE***',
					'lazy_string' => 'l_value',
					'lazy_string_sensitive' => '***REMOVED SENSITIVE VALUE***',
				]
			],
			[
				'user1', 'app1', '', false,
				[
					'fast_array' => ['year' => 2024],
					'fast_array_sensitive' => ['password' => 'pwd'],
					'fast_boolean' => true,
					'fast_boolean_0' => false,
					'fast_float' => 3.14,
					'fast_float_sensitive' => 1.41,
					'fast_int' => 11,
					'fast_int_sensitive' => 2024,
					'fast_string' => 'f_value',
					'fast_string_sensitive' => 'fs_value',
					'key1' => 'value1',
					'key22' => '31',
					'lazy_array' => ['month' => 'October'],
					'lazy_array_sensitive' => ['password' => 'qwerty'],
					'lazy_boolean' => true,
					'lazy_boolean_0' => false,
					'lazy_float' => 3.14159,
					'lazy_float_sensitive' => 1.4142,
					'lazy_int' => 12,
					'lazy_int_sensitive' => 2048,
					'lazy_string' => 'l_value',
					'lazy_string_sensitive' => 'ls_value'
				]
			],
			[
				'user1', 'app1', 'fast_', true,
				[
					'fast_array' => ['year' => 2024],
					'fast_array_sensitive' => '***REMOVED SENSITIVE VALUE***',
					'fast_boolean' => true,
					'fast_boolean_0' => false,
					'fast_float' => 3.14,
					'fast_float_sensitive' => '***REMOVED SENSITIVE VALUE***',
					'fast_int' => 11,
					'fast_int_sensitive' => '***REMOVED SENSITIVE VALUE***',
					'fast_string' => 'f_value',
					'fast_string_sensitive' => '***REMOVED SENSITIVE VALUE***',
				]
			],
			[
				'user1', 'app1', 'fast_', false,
				[
					'fast_array' => ['year' => 2024],
					'fast_array_sensitive' => ['password' => 'pwd'],
					'fast_boolean' => true,
					'fast_boolean_0' => false,
					'fast_float' => 3.14,
					'fast_float_sensitive' => 1.41,
					'fast_int' => 11,
					'fast_int_sensitive' => 2024,
					'fast_string' => 'f_value',
					'fast_string_sensitive' => 'fs_value',
				]
			],
			[
				'user1', 'app1', 'key1', true,
				[
					'key1' => 'value1',
				]
			],
			[
				'user2', 'app1', '', false,
				[
					'1' => 'value1',
					'4' => 42,
					'5' => 17.42,
					'6' => true,
					'2' => 'value2',
					'3' => 17,
				]
			],
			[
				'user2', 'app1', '', true,
				[
					'1' => 'value1',
					'4' => '***REMOVED SENSITIVE VALUE***',
					'5' => 17.42,
					'6' => true,
					'2' => '***REMOVED SENSITIVE VALUE***',
					'3' => 17,
				]
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerGetValues')]
	public function testGetValues(
		string $userId,
		string $appId,
		string $prefix,
		bool $filtered,
		array $result,
	): void {
		$userConfig = $this->generateUserConfig();
		$this->assertJsonStringEqualsJsonString(
			json_encode($result), json_encode($userConfig->getValues($userId, $appId, $prefix, $filtered))
		);
	}

	public static function providerGetAllValues(): array {
		return [
			[
				'user2', false,
				[
					'app1' => [
						'1' => 'value1',
						'4' => 42,
						'5' => 17.42,
						'6' => true,
						'2' => 'value2',
						'3' => 17,
					],
					'app2' => [
						'key2' => 'value2b',
						'key3' => 'value3',
						'key4' => 'value4',
						'key8' => 12,
					],
					'app3' => [
						'key10' => false,
					],
					'only-lazy' => [
						'key1' => 'value1',
					]
				],
			],
			[
				'user2', true,
				[
					'app1' => [
						'1' => 'value1',
						'4' => '***REMOVED SENSITIVE VALUE***',
						'5' => 17.42,
						'6' => true,
						'2' => '***REMOVED SENSITIVE VALUE***',
						'3' => 17,
					],
					'app2' => [
						'key2' => 'value2b',
						'key3' => 'value3',
						'key4' => '***REMOVED SENSITIVE VALUE***',
						'key8' => 12,
					],
					'app3' => [
						'key10' => false,
					],
					'only-lazy' => [
						'key1' => 'value1',
					]
				],
			],
			[
				'user3', true,
				[
					'app2' => [
						'key2' => 'value2c',
						'key3' => 'value3',
						'key4' => '***REMOVED SENSITIVE VALUE***',
						'fast_string_sensitive' => '***REMOVED SENSITIVE VALUE***',
						'lazy_string_sensitive' => '***REMOVED SENSITIVE VALUE***',
					],
					'only-lazy' => [
						'key3' => 'value3',
					]
				],
			],
			[
				'user3', false,
				[
					'app2' => [
						'key2' => 'value2c',
						'key3' => 'value3',
						'key4' => 'value4',
						'fast_string_sensitive' => 'fs_value',
						'lazy_string_sensitive' => 'ls_value',
					],
					'only-lazy' => [
						'key3' => 'value3',
					]
				],
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerGetAllValues')]
	public function testGetAllValues(
		string $userId,
		bool $filtered,
		array $result,
	): void {
		$userConfig = $this->generateUserConfig();
		$this->assertEqualsCanonicalizing($result, $userConfig->getAllValues($userId, $filtered));
	}

	public static function providerSearchValuesByApps(): array {
		return [
			[
				'user1', 'key1', false, null,
				[
					'app1' => 'value1',
					'app3' => 'value123'
				]
			],
			[
				'user1', 'key1', true, null,
				[
					'only-lazy' => 'value456'
				]
			],
			[
				'user1', 'key8', false, null,
				[
					'app2' => 11,
					'app3' => 12,
				]
			],
			[
				'user1', 'key9', false, ValueType::INT,
				[
					'app2' => 0,
					'app3' => 0,
				]
			],
			[
				'user1', 'key1', false, ValueType::BOOL,
				[
					'app1' => false,
					'app3' => false,
				]
			],
			[
				'user1', 'key1', false, ValueType::ARRAY,
				[
					'app1' => [],
					'app3' => [],
				]
			],
			[
				'user1', 'fast_array', false, ValueType::ARRAY,
				[
					'app1' => ['year' => 2024],
				]
			],
			[
				'user1', 'fast_array_sensitive', false, ValueType::ARRAY,
				[
					'app1' => ['password' => 'pwd'],
				]
			]
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerSearchValuesByApps')]
	public function testSearchValuesByApps(
		string $userId,
		string $key,
		bool $lazy,
		?ValueType $typedAs,
		array $result,
	): void {
		$userConfig = $this->generateUserConfig();
		$this->assertEquals($result, $userConfig->getValuesByApps($userId, $key, $lazy, $typedAs));
	}

	public static function providerSearchValuesByUsers(): array {
		return [
			[
				'app2', 'key2', null, null,
				[
					'user1' => 'value2a',
					'user2' => 'value2b',
					'user3' => 'value2c',
					'user4' => 'value2A'
				]
			],
			[
				'app2', 'key2', null, ['user1', 'user3'],
				[
					'user1' => 'value2a',
					'user3' => 'value2c',
				]
			],
			[
				'app2', 'key2', ValueType::INT, ['user1', 'user3'],
				[
					'user1' => 0,
					'user3' => 0,
				]
			],
			[
				'app2', 'key8', ValueType::INT, null,
				[
					'user1' => 11,
					'user2' => 12,
					'user5' => 12,
				]
			],
			[
				'app3', 'key10', null, null,
				[
					'user1' => true,
					'user2' => false,
					'user4' => true,
				]
			],
			[
				'app2', 'key2', ValueType::BOOL, ['user1', 'user3'],
				[
					'user1' => false,
					'user3' => false,
				]
			],
			[
				'app2', 'key2', ValueType::ARRAY, ['user1', 'user3'],
				[
					'user1' => [],
					'user3' => [],
				]
			],
			[
				'app1', 'fast_array', ValueType::ARRAY, null,
				[
					'user1' => ['year' => 2024],
				]
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerSearchValuesByUsers')]
	public function testSearchValuesByUsers(
		string $app,
		string $key,
		?ValueType $typedAs,
		?array $userIds,
		array $result,
	): void {
		$userConfig = $this->generateUserConfig();
		$this->assertEqualsCanonicalizing(
			$result, $userConfig->getValuesByUsers($app, $key, $typedAs, $userIds)
		);
	}

	public static function providerSearchValuesByValueString(): array {
		return [
			['app2', 'key2', 'value2a', false, ['user1']],
			['app2', 'key2', 'value2A', false, ['user4']],
			['app2', 'key2', 'value2A', true, ['user1', 'user4']]
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerSearchValuesByValueString')]
	public function testSearchUsersByValueString(
		string $app,
		string $key,
		string|array $value,
		bool $ci,
		array $result,
	): void {
		$userConfig = $this->generateUserConfig();
		$this->assertEqualsCanonicalizing($result, iterator_to_array($userConfig->searchUsersByValueString($app, $key, $value, $ci)));
	}

	public static function providerSearchValuesByValueInt(): array {
		return [
			['app3', 'key8', 12, []], // sensitive value, cannot search
			['app2', 'key8', 12, ['user2', 'user5']], // sensitive value, cannot search
			['only-lazy', 'key1', 123, ['user4']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerSearchValuesByValueInt')]
	public function testSearchUsersByValueInt(
		string $app,
		string $key,
		int $value,
		array $result,
	): void {
		$userConfig = $this->generateUserConfig();
		$this->assertEqualsCanonicalizing($result, iterator_to_array($userConfig->searchUsersByValueInt($app, $key, $value)));
	}

	public static function providerSearchValuesByValues(): array {
		return [
			['app2', 'key2', ['value2a', 'value2b'], ['user1', 'user2']],
			['app2', 'key2', ['value2a', 'value2c'], ['user1', 'user3']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerSearchValuesByValues')]
	public function testSearchUsersByValues(
		string $app,
		string $key,
		array $values,
		array $result,
	): void {
		$userConfig = $this->generateUserConfig();
		$this->assertEqualsCanonicalizing($result, iterator_to_array($userConfig->searchUsersByValues($app, $key, $values)));
	}

	public static function providerSearchValuesByValueBool(): array {
		return [
			['app3', 'key10', true, ['user1', 'user4']],
			['app3', 'key10', false, ['user2']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerSearchValuesByValueBool')]
	public function testSearchUsersByValueBool(
		string $app,
		string $key,
		bool $value,
		array $result,
	): void {
		$userConfig = $this->generateUserConfig();
		$this->assertEqualsCanonicalizing($result, iterator_to_array($userConfig->searchUsersByValueBool($app, $key, $value)));
	}

	private array $getValueMixed = [
		[['user1'], 'user1', 'app1', 'key0', 'default_because_unknown_key', true, 'default_because_unknown_key'],
		[['user1'], 'user1', 'app1', 'key0', 'default_because_unknown_key', false, 'default_because_unknown_key'],
		[['user1'], 'user1', 'app1', 'fast_string', 'default_because_unknown_key', false, 'f_value'],
		[['user1'], 'user1', 'app1', 'fast_string', 'default_because_unknown_key', true, 'f_value'],
		[['user1'], 'user1', 'app1', 'lazy_string', 'default_because_unknown_key', false, 'default_because_unknown_key'],
		[['user1'], 'user1', 'app1', 'lazy_string', 'default_because_unknown_key', true, 'l_value'],
		[['user1'], 'user1', 'app1', 'fast_string_sensitive', 'default_because_unknown_key', false, 'fs_value'],
		[['user1'], 'user1', 'app1', 'fast_string_sensitive', 'default_because_unknown_key', true, 'fs_value'],
		[['user1'], 'user1', 'app1', 'lazy_string_sensitive', 'default_because_unknown_key', false, 'default_because_unknown_key'],
		[['user1'], 'user1', 'app1', 'lazy_string_sensitive', 'default_because_unknown_key', true, 'ls_value'],

		[null, 'user1', 'app1', 'key0', 'default_because_unknown_key', true, 'default_because_unknown_key'],
		[null, 'user1', 'app1', 'key0', 'default_because_unknown_key', false, 'default_because_unknown_key'],
		[null, 'user1', 'app1', 'fast_string', 'default_because_unknown_key', false, 'f_value'],
		// because non-lazy are already loaded
		[null, 'user1', 'app1', 'fast_string', 'default_because_unknown_key', true, 'default_because_unknown_key'],
		[null, 'user1', 'app1', 'lazy_string', 'default_because_unknown_key', false, 'default_because_unknown_key'],
		[null, 'user1', 'app1', 'lazy_string', 'default_because_unknown_key', true, 'l_value'],
		[null, 'user1', 'app1', 'fast_string_sensitive', 'default_because_unknown_key', false, 'fs_value'],
		[null, 'user1', 'app1', 'fast_string_sensitive', 'default_because_unknown_key', true, 'default_because_unknown_key'],
		[null, 'user1', 'app1', 'lazy_string_sensitive', 'default_because_unknown_key', false, 'default_because_unknown_key'],
		[null, 'user1', 'app1', 'lazy_string_sensitive', 'default_because_unknown_key', true, 'ls_value'],
	];

	public function testGetValueMixed(): void {
		foreach ($this->getValueMixed as $value) {
			[$preload, $userId, $app, $key, $default, $lazy, $result] = $value;
			$userConfig = $this->generateUserConfig($preload ?? []);
			$this->assertEquals($result, $userConfig->getValueMixed($userId, $app, $key, $default, $lazy));
		}
	}

	public function testGetValueString(): void {
		foreach ($this->getValueMixed as $value) {
			[$preload, $userId, $app, $key, $default, $lazy, $result] = $value;
			$userConfig = $this->generateUserConfig($preload ?? []);
			$this->assertEquals($result, $userConfig->getValueString($userId, $app, $key, $default, $lazy));
		}
	}

	private array $getValueInt = [
		[['user1'], 'user1', 'app1', 'key0', 54321, true, 54321],
		[['user1'], 'user1', 'app1', 'key0', 54321, false, 54321],
		[['user1'], 'user1', 'app1', 'fast_int', 54321, false, 11],
		[['user1'], 'user1', 'app1', 'fast_int', 54321, true, 11],
		[['user1'], 'user1', 'app1', 'fast_int_sensitive', 54321, false, 2024],
		[['user1'], 'user1', 'app1', 'fast_int_sensitive', 54321, true, 2024],
		[['user1'], 'user1', 'app1', 'lazy_int', 54321, false, 54321],
		[['user1'], 'user1', 'app1', 'lazy_int', 54321, true, 12],
		[['user1'], 'user1', 'app1', 'lazy_int_sensitive', 54321, false, 54321],
		[['user1'], 'user1', 'app1', 'lazy_int_sensitive', 54321, true, 2048],
		[null, 'user1', 'app1', 'key0', 54321, true, 54321],
		[null, 'user1', 'app1', 'key0', 54321, false, 54321],
		[null, 'user1', 'app1', 'key22', 54321, false, 31],
		[null, 'user1', 'app1', 'fast_int', 54321, false, 11],
		[null, 'user1', 'app1', 'fast_int', 54321, true, 54321],
		[null, 'user1', 'app1', 'fast_int_sensitive', 54321, false, 2024],
		[null, 'user1', 'app1', 'fast_int_sensitive', 54321, true, 54321],
		[null, 'user1', 'app1', 'lazy_int', 54321, false, 54321],
		[null, 'user1', 'app1', 'lazy_int', 54321, true, 12],
		[null, 'user1', 'app1', 'lazy_int_sensitive', 54321, false, 54321],
		[null, 'user1', 'app1', 'lazy_int_sensitive', 54321, true, 2048],
	];

	public function testGetValueInt(): void {
		foreach ($this->getValueInt as $value) {
			[$preload, $userId, $app, $key, $default, $lazy, $result] = $value;
			$userConfig = $this->generateUserConfig($preload ?? []);
			$this->assertEquals($result, $userConfig->getValueInt($userId, $app, $key, $default, $lazy));
		}
	}

	private array $getValueFloat = [
		[['user1'], 'user1', 'app1', 'key0', 54.321, true, 54.321],
		[null, 'user1', 'app1', 'key0', 54.321, true, 54.321],
		[['user1'], 'user1', 'app1', 'key0', 54.321, false, 54.321],
		[null, 'user1', 'app1', 'key0', 54.321, false, 54.321],
		[['user1'], 'user1', 'app1', 'fast_float', 54.321, false, 3.14],
		[null, 'user1', 'app1', 'fast_float', 54.321, false, 3.14],
		[['user1'], 'user1', 'app1', 'fast_float', 54.321, true, 3.14],
		[null, 'user1', 'app1', 'fast_float', 54.321, true, 54.321],
		[['user1'], 'user1', 'app1', 'fast_float_sensitive', 54.321, false, 1.41],
		[null, 'user1', 'app1', 'fast_float_sensitive', 54.321, false, 1.41],
		[['user1'], 'user1', 'app1', 'fast_float_sensitive', 54.321, true, 1.41],
		[null, 'user1', 'app1', 'fast_float_sensitive', 54.321, true, 54.321],
		[['user1'], 'user1', 'app1', 'lazy_float', 54.321, false, 54.321],
		[null, 'user1', 'app1', 'lazy_float', 54.321, false, 54.321],
		[['user1'], 'user1', 'app1', 'lazy_float', 54.321, true, 3.14159],
		[null, 'user1', 'app1', 'lazy_float', 54.321, true, 3.14159],
		[['user1'], 'user1', 'app1', 'lazy_float_sensitive', 54.321, false, 54.321],
		[null, 'user1', 'app1', 'lazy_float_sensitive', 54.321, false, 54.321],
		[['user1'], 'user1', 'app1', 'lazy_float_sensitive', 54.321, true, 1.4142],
		[null, 'user1', 'app1', 'lazy_float_sensitive', 54.321, true, 1.4142],
	];

	public function testGetValueFloat(): void {
		foreach ($this->getValueFloat as $value) {
			[$preload, $userId, $app, $key, $default, $lazy, $result] = $value;
			$userConfig = $this->generateUserConfig($preload ?? []);
			$this->assertEquals($result, $userConfig->getValueFloat($userId, $app, $key, $default, $lazy));
		}
	}

	private array $getValueBool = [
		[['user1'], 'user1', 'app1', 'key0', false, true, false],
		[null, 'user1', 'app1', 'key0', false, true, false],
		[['user1'], 'user1', 'app1', 'key0', true, true, true],
		[null, 'user1', 'app1', 'key0', true, true, true],
		[['user1'], 'user1', 'app1', 'key0', false, false, false],
		[null, 'user1', 'app1', 'key0', false, false, false],
		[['user1'], 'user1', 'app1', 'key0', true, false, true],
		[null, 'user1', 'app1', 'key0', true, false, true],
		[['user1'], 'user1', 'app1', 'fast_boolean', false, false, true],
		[null, 'user1', 'app1', 'fast_boolean', false, false, true],
		[['user1'], 'user1', 'app1', 'fast_boolean_0', false, false, false],
		[null, 'user1', 'app1', 'fast_boolean_0', false, false, false],
		[['user1'], 'user1', 'app1', 'fast_boolean', true, false, true],
		[null, 'user1', 'app1', 'fast_boolean', true, false, true],
		[['user1'], 'user1', 'app1', 'fast_boolean_0', true, false, false],
		[null, 'user1', 'app1', 'fast_boolean_0', true, false, false],
		[['user1'], 'user1', 'app1', 'fast_boolean', false, true, true],
		[null, 'user1', 'app1', 'fast_boolean', false, true, false],
		[['user1'], 'user1', 'app1', 'fast_boolean_0', false, true, false],
		[null, 'user1', 'app1', 'fast_boolean_0', false, true, false],
		[['user1'], 'user1', 'app1', 'fast_boolean', true, true, true],
		[null, 'user1', 'app1', 'fast_boolean', true, true, true],
		[['user1'], 'user1', 'app1', 'fast_boolean_0', true, true, false],
		[null, 'user1', 'app1', 'fast_boolean_0', true, true, true],
		[['user1'], 'user1', 'app1', 'lazy_boolean', false, false, false],
		[null, 'user1', 'app1', 'lazy_boolean', false, false, false],
		[['user1'], 'user1', 'app1', 'lazy_boolean_0', false, false, false],
		[null, 'user1', 'app1', 'lazy_boolean_0', false, false, false],
		[['user1'], 'user1', 'app1', 'lazy_boolean', true, false, true],
		[null, 'user1', 'app1', 'lazy_boolean', true, false, true],
		[['user1'], 'user1', 'app1', 'lazy_boolean_0', true, false, true],
		[null, 'user1', 'app1', 'lazy_boolean_0', true, false, true],
		[['user1'], 'user1', 'app1', 'lazy_boolean', false, true, true],
		[null, 'user1', 'app1', 'lazy_boolean', false, true, true],
		[['user1'], 'user1', 'app1', 'lazy_boolean_0', false, true, false],
		[null, 'user1', 'app1', 'lazy_boolean_0', false, true, false],
		[['user1'], 'user1', 'app1', 'lazy_boolean', true, true, true],
		[null, 'user1', 'app1', 'lazy_boolean', true, true, true],
		[['user1'], 'user1', 'app1', 'lazy_boolean_0', true, true, false],
		[null, 'user1', 'app1', 'lazy_boolean_0', true, true, false],
	];

	public function testGetValueBool(): void {
		foreach ($this->getValueBool as $value) {
			[$preload, $userId, $app, $key, $default, $lazy, $result] = $value;
			$userConfig = $this->generateUserConfig($preload ?? []);
			$this->assertEquals($result, $userConfig->getValueBool($userId, $app, $key, $default, $lazy));
		}
	}

	private array $getValueArray = [
		[['user1'], 'user1', 'app1', 'key0', ['default_because_unknown_key'], true, ['default_because_unknown_key']],
		[null, 'user1', 'app1', 'key0', ['default_because_unknown_key'], true, ['default_because_unknown_key']],
		[['user1'], 'user1', 'app1', 'key0', ['default_because_unknown_key'], false, ['default_because_unknown_key']],
		[null, 'user1', 'app1', 'key0', ['default_because_unknown_key'], false, ['default_because_unknown_key']],
	];

	public function testGetValueArray(): void {
		foreach ($this->getValueArray as $value) {
			[$preload, $userId, $app, $key, $default, $lazy, $result] = $value;
			$userConfig = $this->generateUserConfig($preload ?? []);
			$this->assertEquals($result, $userConfig->getValueArray($userId, $app, $key, $default, $lazy));
		}
	}

	public function testGetValueType(): void {
		$getValueType = [
			[null, 'user1', 'app1', 'key1', false, ValueType::MIXED],
			[null, 'user1', 'app1', 'key1', true, null, UnknownKeyException::class],
			[null, 'user1', 'app1', 'fast_string', true, ValueType::STRING, UnknownKeyException::class],
			[['user1'], 'user1', 'app1', 'fast_string', true, ValueType::STRING],
			[null, 'user1', 'app1', 'fast_string', false, ValueType::STRING],
			[null, 'user1', 'app1', 'lazy_string', true, ValueType::STRING],
			[null, 'user1', 'app1', 'lazy_string', false, ValueType::STRING, UnknownKeyException::class],
			[
				null, 'user1', 'app1', 'fast_string_sensitive', true, ValueType::STRING,
				UnknownKeyException::class
			],
			[['user1'], 'user1', 'app1', 'fast_string_sensitive', true, ValueType::STRING],
			[null, 'user1', 'app1', 'fast_string_sensitive', false, ValueType::STRING],
			[null, 'user1', 'app1', 'lazy_string_sensitive', true, ValueType::STRING],
			[
				null, 'user1', 'app1', 'lazy_string_sensitive', false, ValueType::STRING,
				UnknownKeyException::class
			],
			[null, 'user1', 'app1', 'fast_int', true, ValueType::INT, UnknownKeyException::class],
			[['user1'], 'user1', 'app1', 'fast_int', true, ValueType::INT],
			[null, 'user1', 'app1', 'fast_int', false, ValueType::INT],
			[null, 'user1', 'app1', 'lazy_int', true, ValueType::INT],
			[null, 'user1', 'app1', 'lazy_int', false, ValueType::INT, UnknownKeyException::class],
			[null, 'user1', 'app1', 'fast_float', true, ValueType::FLOAT, UnknownKeyException::class],
			[['user1'], 'user1', 'app1', 'fast_float', true, ValueType::FLOAT],
			[null, 'user1', 'app1', 'fast_float', false, ValueType::FLOAT],
			[null, 'user1', 'app1', 'lazy_float', true, ValueType::FLOAT],
			[null, 'user1', 'app1', 'lazy_float', false, ValueType::FLOAT, UnknownKeyException::class],
			[null, 'user1', 'app1', 'fast_boolean', true, ValueType::BOOL, UnknownKeyException::class],
			[['user1'], 'user1', 'app1', 'fast_boolean', true, ValueType::BOOL],
			[null, 'user1', 'app1', 'fast_boolean', false, ValueType::BOOL],
			[null, 'user1', 'app1', 'lazy_boolean', true, ValueType::BOOL],
			[null, 'user1', 'app1', 'lazy_boolean', false, ValueType::BOOL, UnknownKeyException::class],
		];

		foreach ($getValueType as $value) {
			[$preload, $userId, $app, $key, $lazy, $result] = $value;
			$exception = $value[6] ?? null;
			$userConfig = $this->generateUserConfig($preload ?? []);
			if ($exception !== null) {
				$this->expectException($exception);
			}

			$type = $userConfig->getValueType($userId, $app, $key, $lazy);
			if ($exception === null) {
				$this->assertEquals($result->value, $type->value);
			}
		}
	}

	public static function providerSetValueMixed(): array {
		return [
			[null, 'user1', 'app1', 'key1', 'value', false, false, true],
			[null, 'user1', 'app1', 'key1', '12345', true, false, true],
			[null, 'user1', 'app1', 'key1', '12345', true, true, true],
			[null, 'user1', 'app1', 'key1', 'value1', false, false, false],
			[null, 'user1', 'app1', 'key1', 'value1', true, false, true],
			[null, 'user1', 'app1', 'key1', 'value1', false, true, true],
			[
				null, 'user1', 'app1', 'fast_string', 'f_value_2', false, false, true,
				TypeConflictException::class
			],
			[
				null, 'user1', 'app1', 'fast_string', 'f_value', true, false, true,
				TypeConflictException::class
			],
			[null, 'user1', 'app1', 'fast_string', 'f_value', true, true, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_int', 'n_value', false, false, true, TypeConflictException::class],
			[
				null, 'user1', 'app1', 'fast_float', 'n_value', false, false, true,
				TypeConflictException::class
			],
			[
				null, 'user1', 'app1', 'lazy_string', 'l_value_2', false, false, true,
				TypeConflictException::class
			],
			[null, 'user1', 'app1', 'lazy_string', 'l_value', true, false, false],
			[null, 'user1', 'app1', 'lazy_string', 'l_value', true, true, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_int', 'l_value', false, false, true, TypeConflictException::class],
			[
				null, 'user1', 'app1', 'lazy_float', 'l_value', false, false, true,
				TypeConflictException::class
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerSetValueMixed')]
	public function testSetValueMixed(
		?array $preload,
		string $userId,
		string $app,
		string $key,
		string $value,
		bool $lazy,
		bool $sensitive,
		bool $result,
		?string $exception = null,
	): void {
		$userConfig = $this->generateUserConfig($preload ?? []);
		if ($exception !== null) {
			$this->expectException($exception);
		}

		$edited = $userConfig->setValueMixed($userId, $app, $key, $value, $lazy, ($sensitive) ? 1 : 0);

		if ($exception === null) {
			$this->assertEquals($result, $edited);
		}
	}

	/**
	 * This test needs to stay! Emails are expected to be lowercase due to performance reasons.
	 * This way we can skip the expensive casing change on the database.
	 */
	public function testSetValueMixedWithSettingsEmail(): void {
		$userConfig = $this->generateUserConfig();

		$edited = $userConfig->setValueMixed('user1', 'settings', 'email', 'mixed.CASE@Nextcloud.com');
		$this->assertTrue($edited);

		$actual = $userConfig->getValueMixed('user1', 'settings', 'email');
		$this->assertEquals('mixed.case@nextcloud.com', $actual);
	}

	public static function providerListenerReadsNewValue(): array {
		return [
			'existing fast value' => ['fast_string', false],
			'existing lazy value' => ['lazy_string', true],
			'new value' => ['new_key', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerListenerReadsNewValue')]
	public function testListenerReadsNewValue(string $key, bool $lazy): void {
		$userConfig = $this->generateUserConfig(['user1']);
		$read = null;
		$listener = function (UserConfigChangedEvent $event) use ($userConfig, &$read): void {
			$read = $userConfig->getValueString($event->getUserId(), $event->getAppId(), $event->getKey(), lazy: true);
		};

		$this->dispatcher->addListener(UserConfigChangedEvent::class, $listener);
		try {
			$userConfig->setValueString('user1', 'app1', $key, 'updated', $lazy);
		} finally {
			$this->dispatcher->removeListener(UserConfigChangedEvent::class, $listener);
		}

		$this->assertSame('updated', $read);
	}

	public static function providerSetValueString(): array {
		return [
			[null, 'user1', 'app1', 'key1', 'value', false, false, true],
			[null, 'user1', 'app1', 'key1', '12345', true, false, true],
			[null, 'user1', 'app1', 'key1', '12345', true, true, true],
			[null, 'user1', 'app1', 'key1', 'value1', false, false, false],
			[null, 'user1', 'app1', 'key1', 'value1', true, false, true],
			[null, 'user1', 'app1', 'key1', 'value1', false, true, true],
			[null, 'user1', 'app1', 'fast_string', 'f_value_2', false, false, true],
			[null, 'user1', 'app1', 'fast_string', 'f_value', false, false, false],
			[null, 'user1', 'app1', 'fast_string', 'f_value', true, false, true],
			[null, 'user1', 'app1', 'fast_string', 'f_value', true, true, true],
			[null, 'user1', 'app1', 'lazy_string', 'l_value_2', false, false, true],
			[null, 'user1', 'app1', 'lazy_string', 'l_value', true, false, false],
			[null, 'user1', 'app1', 'lazy_string', 'l_value', true, true, true],
			[null, 'user1', 'app1', 'fast_string_sensitive', 'fs_value', false, true, false],
			[null, 'user1', 'app1', 'fast_string_sensitive', 'fs_value', true, true, true],
			[null, 'user1', 'app1', 'fast_string_sensitive', 'fs_value', true, false, true],
			[null, 'user1', 'app1', 'lazy_string_sensitive', 'ls_value', false, true, true],
			[null, 'user1', 'app1', 'lazy_string_sensitive', 'ls_value', true, true, false],
			[null, 'user1', 'app1', 'lazy_string_sensitive', 'ls_value', true, false, false],
			[null, 'user1', 'app1', 'lazy_string_sensitive', 'ls_value_2', true, false, true],
			[null, 'user1', 'app1', 'fast_int', 'n_value', false, false, true, TypeConflictException::class],
			[
				null, 'user1', 'app1', 'fast_float', 'n_value', false, false, true,
				TypeConflictException::class
			],
			[
				null, 'user1', 'app1', 'fast_float', 'n_value', false, false, true,
				TypeConflictException::class
			],
			[null, 'user1', 'app1', 'lazy_int', 'n_value', false, false, true, TypeConflictException::class],
			[
				null, 'user1', 'app1', 'lazy_boolean', 'n_value', false, false, true,
				TypeConflictException::class
			],
			[
				null, 'user1', 'app1', 'lazy_float', 'n_value', false, false, true,
				TypeConflictException::class
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerSetValueString')]
	public function testSetValueString(
		?array $preload,
		string $userId,
		string $app,
		string $key,
		string $value,
		bool $lazy,
		bool $sensitive,
		bool $result,
		?string $exception = null,
	): void {
		$userConfig = $this->generateUserConfig($preload ?? []);
		if ($exception !== null) {
			$this->expectException($exception);
		}

		$edited = $userConfig->setValueString($userId, $app, $key, $value, $lazy, ($sensitive) ? 1 : 0);
		if ($exception !== null) {
			return;
		}

		$this->assertEquals($result, $edited);
		if ($result) {
			$this->assertEquals($value, $userConfig->getValueString($userId, $app, $key, $value, $lazy));
			$userConfig = $this->generateUserConfig($preload ?? []);
			$this->assertEquals($value, $userConfig->getValueString($userId, $app, $key, $value, $lazy));
		}
	}

	public static function providerSetValueInt(): array {
		return [
			[null, 'user1', 'app1', 'key1', 12345, false, false, true],
			[null, 'user1', 'app1', 'key1', 12345, true, false, true],
			[null, 'user1', 'app1', 'key1', 12345, true, true, true],
			[null, 'user1', 'app1', 'fast_int', 11, false, false, false],
			[null, 'user1', 'app1', 'fast_int', 111, false, false, true],
			[null, 'user1', 'app1', 'fast_int', 111, true, false, true],
			[null, 'user1', 'app1', 'fast_int', 111, false, true, true],
			[null, 'user1', 'app1', 'fast_int', 11, true, false, true],
			[null, 'user1', 'app1', 'fast_int', 11, false, true, true],
			[null, 'user1', 'app1', 'lazy_int', 12, false, false, true],
			[null, 'user1', 'app1', 'lazy_int', 121, false, false, true],
			[null, 'user1', 'app1', 'lazy_int', 121, true, false, true],
			[null, 'user1', 'app1', 'lazy_int', 121, false, true, true],
			[null, 'user1', 'app1', 'lazy_int', 12, true, false, false],
			[null, 'user1', 'app1', 'lazy_int', 12, false, true, true],
			[null, 'user1', 'app1', 'fast_string', 12345, false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_string', 12345, false, false, false, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_string', 12345, true, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_string', 12345, true, true, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_string', 12345, false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_string', 12345, true, false, false, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_string', 12345, true, true, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_float', 12345, false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_float', 12345, false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_boolean', 12345, false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_float', 12345, false, false, true, TypeConflictException::class],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerSetValueInt')]
	public function testSetValueInt(
		?array $preload,
		string $userId,
		string $app,
		string $key,
		int $value,
		bool $lazy,
		bool $sensitive,
		bool $result,
		?string $exception = null,
	): void {
		$userConfig = $this->generateUserConfig($preload ?? []);
		if ($exception !== null) {
			$this->expectException($exception);
		}

		$edited = $userConfig->setValueInt($userId, $app, $key, $value, $lazy, ($sensitive) ? 1 : 0);

		if ($exception !== null) {
			return;
		}

		$this->assertEquals($result, $edited);
		if ($result) {
			$this->assertEquals($value, $userConfig->getValueInt($userId, $app, $key, $value, $lazy));
			$userConfig = $this->generateUserConfig($preload ?? []);
			$this->assertEquals($value, $userConfig->getValueInt($userId, $app, $key, $value, $lazy));
		}
	}

	public static function providerSetValueFloat(): array {
		return [
			[null, 'user1', 'app1', 'key1', 12.345, false, false, true],
			[null, 'user1', 'app1', 'key1', 12.345, true, false, true],
			[null, 'user1', 'app1', 'key1', 12.345, true, true, true],
			[null, 'user1', 'app1', 'fast_float', 3.14, false, false, false],
			[null, 'user1', 'app1', 'fast_float', 3.15, false, false, true],
			[null, 'user1', 'app1', 'fast_float', 3.15, true, false, true],
			[null, 'user1', 'app1', 'fast_float', 3.15, false, true, true],
			[null, 'user1', 'app1', 'fast_float', 3.14, true, false, true],
			[null, 'user1', 'app1', 'fast_float', 3.14, false, true, true],
			[null, 'user1', 'app1', 'lazy_float', 3.14159, false, false, true],
			[null, 'user1', 'app1', 'lazy_float', 3.14158, false, false, true],
			[null, 'user1', 'app1', 'lazy_float', 3.14158, true, false, true],
			[null, 'user1', 'app1', 'lazy_float', 3.14158, false, true, true],
			[null, 'user1', 'app1', 'lazy_float', 3.14159, true, false, false],
			[null, 'user1', 'app1', 'lazy_float', 3.14159, false, true, true],
			[null, 'user1', 'app1', 'fast_string', 12.345, false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_string', 12.345, false, false, false, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_string', 12.345, true, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_string', 12.345, true, true, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_string', 12.345, false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_string', 12.345, true, false, false, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_array', 12.345, true, true, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_int', 12.345, false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_int', 12.345, false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_boolean', 12.345, false, false, true, TypeConflictException::class],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerSetValueFloat')]
	public function testSetValueFloat(
		?array $preload,
		string $userId,
		string $app,
		string $key,
		float $value,
		bool $lazy,
		bool $sensitive,
		bool $result,
		?string $exception = null,
	): void {
		$userConfig = $this->generateUserConfig($preload ?? []);
		if ($exception !== null) {
			$this->expectException($exception);
		}

		$edited = $userConfig->setValueFloat($userId, $app, $key, $value, $lazy, ($sensitive) ? 1 : 0);

		if ($exception !== null) {
			return;
		}

		$this->assertEquals($result, $edited);
		if ($result) {
			$this->assertEquals($value, $userConfig->getValueFloat($userId, $app, $key, $value, $lazy));
			$userConfig = $this->generateUserConfig($preload ?? []);
			$this->assertEquals($value, $userConfig->getValueFloat($userId, $app, $key, $value, $lazy));
		}
	}

	public static function providerSetValueArray(): array {
		return [
			[null, 'user1', 'app1', 'key1', [], false, false, true],
			[null, 'user1', 'app1', 'key1', [], true, false, true],
			[null, 'user1', 'app1', 'key1', [], true, true, true],
			[null, 'user1', 'app1', 'fast_array', ['year' => 2024], false, false, false],
			[null, 'user1', 'app1', 'fast_array', [], false, false, true],
			[null, 'user1', 'app1', 'fast_array', [], true, false, true],
			[null, 'user1', 'app1', 'fast_array', [], false, true, true],
			[null, 'user1', 'app1', 'fast_array', ['year' => 2024], true, false, true],
			[null, 'user1', 'app1', 'fast_array', ['year' => 2024], false, true, true],
			[null, 'user1', 'app1', 'lazy_array', ['month' => 'October'], false, false, true],
			[null, 'user1', 'app1', 'lazy_array', ['month' => 'September'], false, false, true],
			[null, 'user1', 'app1', 'lazy_array', ['month' => 'September'], true, false, true],
			[null, 'user1', 'app1', 'lazy_array', ['month' => 'September'], false, true, true],
			[null, 'user1', 'app1', 'lazy_array', ['month' => 'October'], true, false, false],
			[null, 'user1', 'app1', 'lazy_array', ['month' => 'October'], false, true, true],
			[null, 'user1', 'app1', 'fast_string', [], false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_string', [], false, false, false, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_string', [], true, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_string', [], true, true, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_string', [], false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_string', [], true, false, false, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_string', [], true, true, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_int', [], false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'fast_int', [], false, false, true, TypeConflictException::class],
			[null, 'user1', 'app1', 'lazy_boolean', [], false, false, true, TypeConflictException::class],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerSetValueArray')]
	public function testSetValueArray(
		?array $preload,
		string $userId,
		string $app,
		string $key,
		array $value,
		bool $lazy,
		bool $sensitive,
		bool $result,
		?string $exception = null,
	): void {
		$userConfig = $this->generateUserConfig($preload ?? []);
		if ($exception !== null) {
			$this->expectException($exception);
		}

		$edited = $userConfig->setValueArray($userId, $app, $key, $value, $lazy, ($sensitive) ? 1 : 0);

		if ($exception !== null) {
			return;
		}

		$this->assertEquals($result, $edited);
		if ($result) {
			$this->assertEqualsCanonicalizing(
				$value, $userConfig->getValueArray($userId, $app, $key, $value, $lazy)
			);
			$userConfig = $this->generateUserConfig($preload ?? []);
			$this->assertEqualsCanonicalizing(
				$value, $userConfig->getValueArray($userId, $app, $key, $value, $lazy)
			);
		}
	}

	public static function providerUpdateSensitive(): array {
		return [
			[null, 'user1', 'app1', 'key1', false, false],
			[['user1'], 'user1', 'app1', 'key1', false, false],
			[null, 'user1', 'app1', 'key1', true, true],
			[['user1'], 'user1', 'app1', 'key1', true, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerUpdateSensitive')]
	public function testUpdateSensitive(
		?array $preload,
		string $userId,
		string $app,
		string $key,
		bool $sensitive,
		bool $result,
		?string $exception = null,
	): void {
		$userConfig = $this->generateUserConfig($preload ?? []);
		if ($exception !== null) {
			$this->expectException($exception);
		}

		$edited = $userConfig->updateSensitive($userId, $app, $key, $sensitive);
		if ($exception !== null) {
			return;
		}

		$this->assertEquals($result, $edited);
		if ($result) {
			$this->assertEquals($sensitive, $userConfig->isSensitive($userId, $app, $key));
			$userConfig = $this->generateUserConfig($preload ?? []);
			$this->assertEquals($sensitive, $userConfig->isSensitive($userId, $app, $key));
			if ($sensitive) {
				$statusCache = $userConfig->statusCache();
				$this->assertEquals(
					true,
					str_starts_with(
						($statusCache['fastCache'][$userId][$app][$key]
						?? $statusCache['lazyCache'][$userId][$app][$key])->getRawValue(),
						'$UserConfigEncryption$')
				);
			}
		}
	}

	public static function providerUpdateGlobalSensitive(): array {
		return [[true], [false]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerUpdateGlobalSensitive')]
	public function testUpdateGlobalSensitive(bool $sensitive): void {
		$userConfig = $this->generateUserConfig($preload ?? []);
		$app = 'app2';
		if ($sensitive) {
			$key = 'key2';
			$value = 'value2a';
		} else {
			$key = 'key4';
			$value = 'value4';
		}

		$this->assertEquals($value, $userConfig->getValueString('user1', $app, $key));
		foreach (['user1', 'user2', 'user3', 'user4'] as $userId) {
			$userConfig->getValueString($userId, $app, $key); // cache loading for userId
			$statusCache = $userConfig->statusCache();
			$this->assertEquals(
				!$sensitive, str_starts_with(
					($statusCache['fastCache'][$userId][$app][$key]
					?? $statusCache['lazyCache'][$userId][$app][$key])->getRawValue(),
					'$UserConfigEncryption$'
				)
			);
		}

		$userConfig->updateGlobalSensitive($app, $key, $sensitive);

		$this->assertEquals($value, $userConfig->getValueString('user1', $app, $key));
		foreach (['user1', 'user2', 'user3', 'user4'] as $userId) {
			$this->assertEquals($sensitive, $userConfig->isSensitive($userId, $app, $key));
			$statusCache = $userConfig->statusCache();
			// should only work if updateGlobalSensitive drop cache
			$this->assertEquals($sensitive, str_starts_with(
				($statusCache['fastCache'][$userId][$app][$key]
				?? $statusCache['lazyCache'][$userId][$app][$key])->getRawValue(),
				'$UserConfigEncryption$')
			);
		}
	}

	public static function providerUpdateLazy(): array {
		return [
			[null, 'user1', 'app1', 'key1', false, false],
			[['user1'], 'user1', 'app1', 'key1', false, false],
			[null, 'user1', 'app1', 'key1', true, true],
			[['user1'], 'user1', 'app1', 'key1', true, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerUpdateLazy')]
	public function testUpdateLazy(
		?array $preload,
		string $userId,
		string $app,
		string $key,
		bool $lazy,
		bool $result,
		?string $exception = null,
	): void {
		$userConfig = $this->generateUserConfig($preload ?? []);
		if ($exception !== null) {
			$this->expectException($exception);
		}

		$edited = $userConfig->updateLazy($userId, $app, $key, $lazy);
		if ($exception !== null) {
			return;
		}

		$this->assertEquals($result, $edited);
		if ($result) {
			$this->assertEquals($lazy, $userConfig->isLazy($userId, $app, $key));
			$userConfig = $this->generateUserConfig($preload ?? []);
			$this->assertEquals($lazy, $userConfig->isLazy($userId, $app, $key));
		}
	}

	public static function providerUpdateGlobalLazy(): array {
		return [[true], [false]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerUpdateGlobalLazy')]
	public function testUpdateGlobalLazy(bool $lazy): void {
		$userConfig = $this->generateUserConfig($preload ?? []);
		$app = 'app2';
		if ($lazy) {
			$key = 'key4';
			$value = 'value4';
		} else {
			$key = 'key3';
			$value = 'value3';
		}

		$this->assertEquals($value, $userConfig->getValueString('user1', $app, $key, '', !$lazy));
		foreach (['user1', 'user2', 'user3', 'user4'] as $userId) {
			$this->assertEquals(!$lazy, $userConfig->isLazy($userId, $app, $key));
		}

		$userConfig->updateGlobalLazy($app, $key, $lazy);
		$this->assertEquals($value, $userConfig->getValueString('user1', $app, $key, '', $lazy));
		foreach (['user1', 'user2', 'user3', 'user4'] as $userId) {
			$this->assertEquals($lazy, $userConfig->isLazy($userId, $app, $key));
		}
	}

	public static function providerGetDetails(): array {
		return [
			[
				'user3', 'app2', 'key2',
				[
					'userId' => 'user3',
					'app' => 'app2',
					'key' => 'key2',
					'value' => 'value2c',
					'type' => 0,
					'lazy' => false,
					'typeString' => 'mixed',
					'sensitive' => false
				]
			],
			[
				'user1', 'app1', 'lazy_int',
				[
					'userId' => 'user1',
					'app' => 'app1',
					'key' => 'lazy_int',
					'value' => 12,
					'type' => 2,
					'lazy' => true,
					'typeString' => 'int',
					'sensitive' => false
				]
			],
			[
				'user1', 'app1', 'fast_float_sensitive',
				[
					'userId' => 'user1',
					'app' => 'app1',
					'key' => 'fast_float_sensitive',
					'value' => 1.41,
					'type' => 3,
					'lazy' => false,
					'typeString' => 'float',
					'sensitive' => true
				]
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerGetDetails')]
	public function testGetDetails(string $userId, string $app, string $key, array $result): void {
		$userConfig = $this->generateUserConfig($preload ?? []);
		$this->assertEqualsCanonicalizing($result, $userConfig->getDetails($userId, $app, $key));
	}

	public static function providerDeletePreference(): array {
		return [
			[null, 'user1', 'app1', 'key22'],
			[['user1'], 'user1', 'app1', 'fast_string_sensitive'],
			[null, 'user1', 'app1', 'lazy_array_sensitive'],
			[['user2'], 'user1', 'app1', 'lazy_array_sensitive'],
			[null, 'user2', 'only-lazy', 'key1'],
			[['user2'], 'user2', 'only-lazy', 'key1'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerDeletePreference')]
	public function testDeletePreference(
		?array $preload,
		string $userId,
		string $app,
		string $key,
	): void {
		$userConfig = $this->generateUserConfig($preload ?? []);
		$lazy = $userConfig->isLazy($userId, $app, $key);

		$userConfig = $this->generateUserConfig($preload ?? []);
		$this->assertEquals(true, $userConfig->hasKey($userId, $app, $key, $lazy));
		$userConfig->deleteUserConfig($userId, $app, $key);
		$this->assertEquals(false, $userConfig->hasKey($userId, $app, $key, $lazy));
		$userConfig = $this->generateUserConfig($preload ?? []);
		$this->assertEquals(false, $userConfig->hasKey($userId, $app, $key, $lazy));
	}

	public static function providerDeleteKey(): array {
		return [
			[null, 'app2', 'key3'],
			[['user1'], 'app2', 'key3'],
			[null, 'only-lazy', 'key1'],
			[['user2'], 'only-lazy', 'key1'],
			[null, 'app2', 'lazy_string_sensitive'],
			[['user3', 'user1'], 'app2', 'lazy_string_sensitive'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('providerDeleteKey')]
	public function testDeleteKey(
		?array $preload,
		string $app,
		string $key,
	): void {
		$userConfig = $this->generateUserConfig($preload ?? []);
		$userConfig->deleteKey($app, $key);

		foreach (['user1', 'user2', 'user3', 'user4'] as $userId) {
			$this->assertEquals(false, $userConfig->hasKey($userId, $app, $key, null));
			$userConfigTemp = $this->generateUserConfig($preload ?? []);
			$this->assertEquals(false, $userConfigTemp->hasKey($userId, $app, $key, null));
		}
	}

	public function testDeleteApp(): void {
		$userConfig = $this->generateUserConfig();
		$userConfig->deleteApp('only-lazy');

		foreach (['user1', 'user2', 'user3', 'user4'] as $userId) {
			$this->assertEquals(false, in_array('only-lazy', $userConfig->getApps($userId)));
			$userConfigTemp = $this->generateUserConfig();
			$this->assertEquals(false, in_array('only-lazy', $userConfigTemp->getApps($userId)));
		}
	}

	public function testDeleteAllPreferences(): void {
		$userConfig = $this->generateUserConfig();
		$userConfig->deleteAllUserConfig('user1');

		$this->assertEqualsCanonicalizing([], $userConfig->getApps('user1'));
		$userConfig = $this->generateUserConfig();
		$this->assertEqualsCanonicalizing([], $userConfig->getApps('user1'));
	}

	public function testClearCache(): void {
		$userConfig = $this->generateUserConfig(['user1', 'user2']);
		$userConfig->clearCache('user1');
		$status = $userConfig->statusCache();
		$this->assertTrue(isset($status['fastCache']['user2']));
		$this->assertFalse(isset($status['fastCache']['user1']));
		$this->assertEquals('value2a', $userConfig->getValueString('user1', 'app2', 'key2'));
		$status = $userConfig->statusCache();
		$this->assertFalse(isset($status['lazyCache']['user1']));
		$this->assertTrue(isset($status['fastCache']['user1']));
	}

	public function testClearCacheAll(): void {
		$userConfig = $this->generateUserConfig(['user1', 'user2']);
		$userConfig->clearCacheAll();
		$this->assertEqualsCanonicalizing(
			[
				'fastCache' => [],
				'lazyCache' => [],
			],
			$userConfig->statusCache()
		);
	}

	private function countQueries(callable $callback): int {
		$connection = Server::get(Connection::class);
		$before = $connection->getStats()['executed'];
		$callback();
		return $connection->getStats()['executed'] - $before;
	}

	public function testPreloadUsers(): void {
		$expected = $this->generateUserConfig(['user1', 'user2'])->statusCache()['fastCache'];

		$userConfig = $this->generateUserConfig();
		$this->assertSame(1, $this->countQueries(fn () => $userConfig->preloadUsers(['user1', 'user2', 'user1', 'without-config', '404', ''])));

		$status = $userConfig->statusCache();
		$this->assertEquals(array_merge($expected, ['without-config' => []]) + ['404' => []], $status['fastCache']);
		$this->assertSame([], $status['lazyCache']);

		$this->assertSame(0, $this->countQueries(function () use ($userConfig): void {
			$this->assertSame('value2a', $userConfig->getValueString('user1', 'app2', 'key2'));
			$this->assertSame('value4', $userConfig->getValueString('user1', 'app2', 'key4'));
			$this->assertTrue($userConfig->isSensitive('user1', 'app2', 'key4'));
			$this->assertTrue($userConfig->getValueBool('without-config', 'core', 'enabled', true));
			$this->assertSame('default', $userConfig->getValueString('404', 'app1', 'key1', 'default'));
		}));
		$this->assertSame('value3', $userConfig->getValueString('user1', 'app2', 'key3', lazy: true));
	}

	public function testPreloadUsersKeepsLoadedConfig(): void {
		$userConfig = $this->generateUserConfig(['user1']);
		$userConfig->setValueString('user1', 'app2', 'key9', 'changed');

		$userConfig->preloadUsers(['user1', 'user2', 'user3']);
		$this->assertSame('changed', $userConfig->getValueString('user1', 'app2', 'key9'));

		$this->assertSame(0, $this->countQueries(fn () => $userConfig->preloadUsers(['user1', 'user2', 'user3'])));
	}

	public function testPreloadUsersKeepsLoadedUsersInFullCache(): void {
		$userConfig = $this->generateUserConfig();
		$userConfig->preloadUsers(array_map(static fn (int $i): string => 'cached' . $i, range(1, 512)));

		$userIds = ['cached1', 'new1', 'new2'];
		$this->assertSame(1, $this->countQueries(function () use ($userConfig, $userIds): void {
			$userConfig->preloadUsers($userIds);
			foreach ($userIds as $userId) {
				$this->assertSame('default', $userConfig->getValueString($userId, 'app1', 'key1', 'default'));
			}
		}));
		$this->assertCount(512, $userConfig->statusCache()['fastCache']);
	}

	public function testUserWithoutConfigIsQueriedOnce(): void {
		$userConfig = $this->generateUserConfig();

		$this->assertSame(1, $this->countQueries(function () use ($userConfig): void {
			$this->assertSame('default', $userConfig->getValueString('without-config', 'app1', 'key1', 'default'));
			$this->assertSame('default', $userConfig->getValueString('without-config', 'app1', 'key2', 'default'));
		}));

		$userConfig->setValueString('without-config', 'app1', 'key1', 'value');
		$this->assertSame('value', $userConfig->getValueString('without-config', 'app1', 'key1'));
		$userConfig->deleteAllUserConfig('without-config');
		$this->assertSame('default', $userConfig->getValueString('without-config', 'app1', 'key1', 'default'));
	}

	public function testSetValueThatAnotherProcessInserted(): void {
		$userConfig = $this->generateUserConfig();
		$this->assertSame([], $userConfig->getKeys('without-config', 'app1'));
		$this->generateUserConfig()->setValueString('without-config', 'app1', 'key1', 'other process');

		try {
			$this->assertTrue($userConfig->setValueString('without-config', 'app1', 'key1', 'value'));
			$this->assertSame('value', $this->generateUserConfig()->getValueString('without-config', 'app1', 'key1'));
		} finally {
			$userConfig->deleteAllUserConfig('without-config');
		}
	}
}
