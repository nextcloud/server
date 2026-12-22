<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\FilesMetadata\Schema;

use DateTimeImmutable;
use OC\FilesMetadata\Model\FilesMetadata;
use OC\FilesMetadata\Schema\MetadataSchemaManager;
use OC\FilesMetadata\Schema\MetadataSchemaRegistry;
use OCP\Actor\Actor;
use OCP\Actor\Principal;
use OCP\App\IAppManager;
use OCP\Files\Node;
use OCP\FilesMetadata\Exceptions\FilesMetadataNotFoundException;
use OCP\FilesMetadata\Exceptions\FilesMetadataValidationException;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\FilesMetadata\Model\IMetadataValueWrapper;
use OCP\FilesMetadata\Schema\IMetadataSchemaProvider;
use OCP\FilesMetadata\Schema\MetadataField;
use OCP\FilesMetadata\Schema\MetadataFieldOption;
use OCP\FilesMetadata\Schema\MetadataFieldType;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Test\TestCase;

class MetadataSchemaManagerTest extends TestCase {
	private MetadataSchemaRegistry&MockObject $registry;
	private IAppManager&MockObject $appManager;
	private LoggerInterface&MockObject $logger;
	private FilesMetadata $known;
	private MetadataSchemaManager $manager;
	private string $defaultTimezone;
	/** @var list<string> apps not enabled for alice */
	private array $disabledForUser = [];
	/** @var array<string, list<string>> groups the apps are restricted to */
	private array $restrictions = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->defaultTimezone = date_default_timezone_get();
		$this->registry = $this->createMock(MetadataSchemaRegistry::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$alice = $this->createMock(IUser::class);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnMap([['alice', $alice]]);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->appManager->method('isEnabledForUser')
			->willReturnCallback(fn (string $appId, ?IUser $user = null): bool => ($user === null || $user === $alice) && !in_array($appId, $this->disabledForUser, true));
		$this->appManager->method('isEnabledForAnyone')->willReturn(true);
		$this->appManager->method('getAppRestriction')
			->willReturnCallback(fn (string $appId): array => $this->restrictions[$appId] ?? []);

		$this->known = new FilesMetadata();
		$filesMetadataManager = $this->createMock(IFilesMetadataManager::class);
		$filesMetadataManager->method('getKnownMetadata')->willReturnCallback(fn () => $this->known);

		$this->manager = new MetadataSchemaManager($this->registry, $filesMetadataManager, $this->appManager, $userManager, $this->logger);
	}

	#[\Override]
	protected function tearDown(): void {
		date_default_timezone_set($this->defaultTimezone);
		parent::tearDown();
	}

	private function registerField(MetadataField $field): IMetadataSchemaProvider&MockObject {
		$provider = $this->createMock(IMetadataSchemaProvider::class);
		$this->registry->method('getFields')->willReturn([$field->getKey() => $field]);
		$this->registry->method('getProvider')->willReturnMap([[$field->getKey(), $provider]]);
		return $provider;
	}

	private static function createOptions(): array {
		return [
			new MetadataFieldOption('public', 'Public'),
			new MetadataFieldOption('confidential', 'Confidential'),
		];
	}

	private static function createField(MetadataFieldType $type): MetadataField {
		return new MetadataField('app', 'field', $type, 'Field', '', $type === MetadataFieldType::ENUM ? self::createOptions() : null);
	}

	public function testGetFields(): void {
		$field = self::createField(MetadataFieldType::STRING);
		$this->registerField($field);

		$this->assertSame(['field' => $field], $this->manager->getFields());
	}

	public function testGetFieldsOnlyListsAppsEnabledForUser(): void {
		$enabled = new MetadataField('app', 'field', MetadataFieldType::STRING, 'Field');
		$disabled = new MetadataField('other', 'other-field', MetadataFieldType::STRING, 'Other');
		$this->registry->method('getFields')->willReturn(['field' => $enabled, 'other-field' => $disabled]);
		$this->disabledForUser = ['other'];

		$this->assertSame(['field' => $enabled], $this->manager->getFields());
	}

	public static function dataValidValue(): array {
		return [
			'string' => [MetadataFieldType::STRING, 'confidential', 'confidential'],
			'empty string' => [MetadataFieldType::STRING, '', ''],
			'string of maximum length' => [MetadataFieldType::STRING, str_repeat('ä', 255), str_repeat('ä', 255)],
			'int' => [MetadataFieldType::INT, 42, 42],
			'int from string' => [MetadataFieldType::INT, '-42', -42],
			'float' => [MetadataFieldType::FLOAT, 4.2, 4.2],
			'float from int' => [MetadataFieldType::FLOAT, 4, 4.0],
			'float from string' => [MetadataFieldType::FLOAT, '4.2', 4.2],
			'bool' => [MetadataFieldType::BOOL, true, true],
			'bool from string' => [MetadataFieldType::BOOL, 'true', true],
			'bool from numeric string' => [MetadataFieldType::BOOL, '0', false],
			'date from timestamp' => [MetadataFieldType::DATE, 1767225600, 1767225600],
			'date from DateTime' => [MetadataFieldType::DATE, new DateTimeImmutable('2026-01-01T00:00:00+00:00'), 1767225600],
			'date from ISO 8601' => [MetadataFieldType::DATE, '2026-01-01T01:00:00+01:00', 1767225600],
			'date from ISO 8601 with fraction' => [MetadataFieldType::DATE, '2025-12-31T23:00:00.500-01:00', 1767225600],
			'enum' => [MetadataFieldType::ENUM, 'confidential', 'confidential'],
		];
	}

	#[DataProvider('dataValidValue')]
	public function testSetValue(MetadataFieldType $type, mixed $value, string|int|float|bool $expected): void {
		$field = self::createField($type);
		$provider = $this->registerField($field);
		$provider->expects($this->once())->method('validateValue')->with($field, $expected);
		$metadata = new FilesMetadata(1);

		$this->manager->setValue($metadata, 'field', $value);

		$this->assertSame($expected, $metadata->asArray()['field']);
		$this->assertSame($type->getStorageType(), $metadata->getType('field'));
	}

	public static function dataIndex(): array {
		return [
			'indexed' => [true],
			'not indexed' => [false],
		];
	}

	#[DataProvider('dataIndex')]
	public function testSetValueKeepsIndex(bool $index): void {
		$this->registerField(self::createField(MetadataFieldType::STRING));
		$metadata = new FilesMetadata(1);
		$metadata->setString('field', 'public', $index);

		$this->manager->setValue($metadata, 'field', 'confidential');

		$this->assertSame('confidential', $metadata->getString('field'));
		$this->assertSame($index, $metadata->isIndex('field'));
	}

	#[DataProvider('dataIndex')]
	public function testSetValueFirstValueUsesKnownIndex(bool $index): void {
		$this->registerField(self::createField(MetadataFieldType::STRING));
		$this->known->import(['field' => ['type' => IMetadataValueWrapper::TYPE_STRING, 'indexed' => $index]]);
		$metadata = new FilesMetadata(1);

		$this->manager->setValue($metadata, 'field', 'confidential');

		$this->assertSame('confidential', $metadata->getString('field'));
		$this->assertSame($index, $metadata->isIndex('field'));
	}

	public function testSetValueFirstValueOfKnownIndexIsLimitedToIndexLength(): void {
		$this->registerField(self::createField(MetadataFieldType::STRING));
		$this->known->import(['field' => ['type' => IMetadataValueWrapper::TYPE_STRING, 'indexed' => true]]);
		$metadata = new FilesMetadata(1);

		$this->expectException(FilesMetadataValidationException::class);
		$this->manager->setValue($metadata, 'field', str_repeat('a', 64));
	}

	public static function dataTimezone(): array {
		return [
			'UTC' => ['UTC'],
			'Europe/Berlin' => ['Europe/Berlin'],
			'America/Los_Angeles' => ['America/Los_Angeles'],
			'Pacific/Kiritimati' => ['Pacific/Kiritimati'],
		];
	}

	#[DataProvider('dataTimezone')]
	public function testSetValueDateDoesNotDependOnDefaultTimezone(string $timezone): void {
		date_default_timezone_set($timezone);
		$this->registerField(self::createField(MetadataFieldType::DATE));
		$metadata = new FilesMetadata(1);

		$this->manager->setValue($metadata, 'field', '2026-11-18T09:30:00+01:00');

		$this->assertSame(1794990600, $metadata->getInt('field'));
	}

	public static function dataInvalidValue(): array {
		return [
			'string from int' => [MetadataFieldType::STRING, 42],
			'string from null' => [MetadataFieldType::STRING, null],
			'string too long' => [MetadataFieldType::STRING, str_repeat('a', 256)],
			'string with invalid UTF-8' => [MetadataFieldType::STRING, "\xC3\x28"],
			'int from float' => [MetadataFieldType::INT, 4.2],
			'int from decimal string' => [MetadataFieldType::INT, '4.2'],
			'int from text' => [MetadataFieldType::INT, 'abc'],
			'float from text' => [MetadataFieldType::FLOAT, 'abc'],
			'float from infinity' => [MetadataFieldType::FLOAT, INF],
			'float from NaN' => [MetadataFieldType::FLOAT, NAN],
			'float from bool' => [MetadataFieldType::FLOAT, true],
			'bool from text' => [MetadataFieldType::BOOL, 'yes'],
			'bool from int' => [MetadataFieldType::BOOL, 1],
			'date from text' => [MetadataFieldType::DATE, 'tomorrow'],
			'date from calendar date' => [MetadataFieldType::DATE, '2026-11-18'],
			'date without time zone' => [MetadataFieldType::DATE, '2026-11-18T09:30:00'],
			'date out of range' => [MetadataFieldType::DATE, '2026-13-01T00:00:00+00:00'],
			'date from float' => [MetadataFieldType::DATE, 4.2],
			'enum unknown option' => [MetadataFieldType::ENUM, 'secret'],
			'enum option label' => [MetadataFieldType::ENUM, 'Confidential'],
		];
	}

	#[DataProvider('dataInvalidValue')]
	public function testSetValueInvalidType(MetadataFieldType $type, mixed $value): void {
		$provider = $this->registerField(self::createField($type));
		$provider->expects($this->never())->method('validateValue');
		$metadata = new FilesMetadata(1);

		try {
			$this->manager->setValue($metadata, 'field', $value);
			$this->fail('Expected ' . FilesMetadataValidationException::class);
		} catch (FilesMetadataValidationException) {
			$this->assertFalse($metadata->hasKey('field'));
		}
	}

	public function testSetValueRejectedByProvider(): void {
		$provider = $this->registerField(self::createField(MetadataFieldType::STRING));
		$exception = new FilesMetadataValidationException('must be a SHA-256 hash');
		$provider->method('validateValue')->willThrowException($exception);
		$this->logger->expects($this->never())->method('error');

		$this->expectExceptionObject($exception);
		$this->manager->setValue(new FilesMetadata(1), 'field', 'abc');
	}

	public function testSetValueProviderFails(): void {
		$provider = $this->registerField(self::createField(MetadataFieldType::STRING));
		$provider->method('validateValue')->willThrowException(new RuntimeException('failure'));
		$this->logger->expects($this->once())->method('error');

		$this->expectException(FilesMetadataValidationException::class);
		$this->manager->setValue(new FilesMetadata(1), 'field', 'abc');
	}

	public static function dataIndexedString(): array {
		return [
			'string of maximum length' => [str_repeat('ä', 63), true],
			'string too long' => [str_repeat('a', 64), false],
		];
	}

	#[DataProvider('dataIndexedString')]
	public function testSetValueIndexedStringLength(string $value, bool $valid): void {
		$this->registerField(self::createField(MetadataFieldType::STRING));
		$metadata = new FilesMetadata(1);
		$metadata->setString('field', 'existing', true);

		if (!$valid) {
			$this->expectException(FilesMetadataValidationException::class);
		}
		$this->manager->setValue($metadata, 'field', $value);

		$this->assertSame($value, $metadata->getString('field'));
	}

	public function testSetValueNotIndexedStringIsNotLimitedToIndexLength(): void {
		$this->registerField(self::createField(MetadataFieldType::STRING));
		$metadata = new FilesMetadata(1);
		$value = str_repeat('a', 64);

		$this->manager->setValue($metadata, 'field', $value);

		$this->assertSame($value, $metadata->getString('field'));
	}

	public function testSetValueDoesNotOverwriteValueOfOtherType(): void {
		$provider = $this->registerField(self::createField(MetadataFieldType::INT));
		$provider->expects($this->never())->method('validateValue');
		$metadata = new FilesMetadata(1);
		$metadata->setString('field', 'existing');

		$this->expectException(FilesMetadataValidationException::class);
		try {
			$this->manager->setValue($metadata, 'field', 42);
		} finally {
			$this->assertSame('existing', $metadata->getString('field'));
		}
	}

	public function testSetValueUnknownField(): void {
		$this->registry->method('getFields')->willReturn([]);

		$this->expectException(FilesMetadataNotFoundException::class);
		$this->manager->setValue(new FilesMetadata(1), 'unknown', 42);
	}

	public static function dataActor(): array {
		return [
			'user' => [Actor::of(Principal::user('alice'))],
			'federated user' => [Actor::of(Principal::user('alice', 'cloud.example.com'))],
			'app' => [Actor::of(Principal::system('classification', 'governance'))],
			'app on behalf of a user' => [Actor::of(Principal::system('classification', 'governance'))->onBehalfOf(Principal::user('alice'))],
			'public share visitor' => [Actor::of(Principal::anonymous('token', 'files_sharing:visitor'))],
			'unauthenticated' => [null],
		];
	}

	#[DataProvider('dataActor')]
	public function testAccessIsDecidedByOwningProvider(?Actor $actor): void {
		$field = self::createField(MetadataFieldType::STRING);
		$provider = $this->registerField($field);
		$node = $this->createMock(Node::class);

		$provider->expects($this->once())->method('canRead')->with($field, $node, $actor)->willReturn(true);
		$provider->expects($this->once())->method('canEdit')->with($field, $node, $actor)->willReturn(false);

		$this->assertTrue($this->manager->canRead('field', $node, $actor));
		$this->assertFalse($this->manager->canEdit('field', $node, $actor));
	}

	public static function dataUser(): array {
		return [
			'user' => [Actor::of(Principal::user('alice'))],
			'app on behalf of a user' => [Actor::of(Principal::system('classification', 'governance'))->onBehalfOf(Principal::user('alice'))],
		];
	}

	#[DataProvider('dataUser')]
	public function testAccessIsDeniedWhenAppIsNotEnabledForUser(Actor $actor): void {
		$provider = $this->registerField(self::createField(MetadataFieldType::STRING));
		$provider->expects($this->never())->method('canRead');
		$provider->expects($this->never())->method('canEdit');
		$this->disabledForUser = ['app'];
		$node = $this->createMock(Node::class);

		$this->assertFalse($this->manager->canRead('field', $node, $actor));
		$this->assertFalse($this->manager->canEdit('field', $node, $actor));
	}

	public function testAccessIsDeniedForUnknownUser(): void {
		$provider = $this->registerField(self::createField(MetadataFieldType::STRING));
		$provider->expects($this->never())->method('canRead');
		$provider->expects($this->never())->method('canEdit');
		$actor = Actor::of(Principal::user('unknown'));
		$node = $this->createMock(Node::class);

		$this->assertFalse($this->manager->canRead('field', $node, $actor));
		$this->assertFalse($this->manager->canEdit('field', $node, $actor));
	}

	public static function dataActorWithoutAccount(): array {
		return [
			'federated user' => [Actor::of(Principal::user('alice', 'cloud.example.com'))],
			'app' => [Actor::of(Principal::system('classification', 'governance'))],
			'public share visitor' => [Actor::of(Principal::anonymous('token', 'files_sharing:visitor'))],
			'unauthenticated' => [null],
		];
	}

	#[DataProvider('dataActorWithoutAccount')]
	public function testAccessIsDeniedWithoutAccountWhenAppIsRestrictedToGroups(?Actor $actor): void {
		$provider = $this->registerField(self::createField(MetadataFieldType::STRING));
		$provider->expects($this->never())->method('canRead');
		$provider->expects($this->never())->method('canEdit');
		$this->restrictions = ['app' => ['admin']];
		$node = $this->createMock(Node::class);

		$this->assertFalse($this->manager->canRead('field', $node, $actor));
		$this->assertFalse($this->manager->canEdit('field', $node, $actor));
	}

	public function testAccessToUnknownFieldIsDenied(): void {
		$this->registry->method('getFields')->willReturn([]);
		$node = $this->createMock(Node::class);

		$this->assertFalse($this->manager->canRead('unknown', $node, null));
		$this->assertFalse($this->manager->canEdit('unknown', $node, null));
	}

	public function testAccessIsDeniedWhenProviderFails(): void {
		$provider = $this->registerField(self::createField(MetadataFieldType::STRING));
		$provider->method('canRead')->willThrowException(new RuntimeException('failure'));
		$provider->method('canEdit')->willThrowException(new RuntimeException('failure'));
		$this->logger->expects($this->exactly(2))->method('error');
		$node = $this->createMock(Node::class);

		$this->assertFalse($this->manager->canRead('field', $node, null));
		$this->assertFalse($this->manager->canEdit('field', $node, null));
	}

	public static function dataStorageType(): array {
		return [
			'string' => [MetadataFieldType::STRING, IMetadataValueWrapper::TYPE_STRING],
			'int' => [MetadataFieldType::INT, IMetadataValueWrapper::TYPE_INT],
			'float' => [MetadataFieldType::FLOAT, IMetadataValueWrapper::TYPE_FLOAT],
			'bool' => [MetadataFieldType::BOOL, IMetadataValueWrapper::TYPE_BOOL],
			'date' => [MetadataFieldType::DATE, IMetadataValueWrapper::TYPE_INT],
			'enum' => [MetadataFieldType::ENUM, IMetadataValueWrapper::TYPE_STRING],
		];
	}

	#[DataProvider('dataStorageType')]
	public function testStorageType(MetadataFieldType $type, string $storageType): void {
		$this->assertSame($storageType, $type->getStorageType());
	}

	public function testMetadataFieldSerialization(): void {
		$field = new MetadataField('app', 'field', MetadataFieldType::BOOL, 'Reviewed', 'Whether the file was reviewed');

		$this->assertSame([
			'key' => 'field',
			'type' => 'bool',
			'label' => 'Reviewed',
			'description' => 'Whether the file was reviewed',
			'options' => null,
		], $field->jsonSerialize());
	}

	public function testEnumFieldSerialization(): void {
		$field = new MetadataField('app', 'label', MetadataFieldType::ENUM, 'Sensitivity', '', self::createOptions());

		$this->assertSame(
			'{"key":"label","type":"enum","label":"Sensitivity","description":"","options":[{"value":"public","label":"Public"},{"value":"confidential","label":"Confidential"}]}',
			json_encode($field),
		);
	}
}
