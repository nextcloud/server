<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Command\User;

use OC\Core\Command\User\Profile;
use OCP\Accounts\IAccount;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\IAccountProperty;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IEmailValidator;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Test\TestCase;

class ProfileTest extends TestCase {

	protected IAccountManager&MockObject $accountManager;
	protected IUserManager&MockObject $userManager;
	protected IEmailValidator&MockObject $emailValidator;
	protected IDBConnection&MockObject $connection;
	protected InputInterface&MockObject $consoleInput;
	protected OutputInterface&MockObject $consoleOutput;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->accountManager = $this->createMock(IAccountManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->emailValidator = $this->createMock(IEmailValidator::class);
		$this->connection = $this->createMock(IDBConnection::class);
		$this->consoleInput = $this->createMock(InputInterface::class);
		$this->consoleOutput = $this->createMock(OutputInterface::class);
	}

	public function getCommand(array $methods = []): Profile|MockObject {
		if (empty($methods)) {
			return new Profile($this->userManager, $this->accountManager, $this->emailValidator);
		} else {
			return $this->getMockBuilder(Profile::class)
				->setConstructorArgs([
					$this->userManager,
					$this->accountManager,
					$this->emailValidator,
				])
				->onlyMethods($methods)
				->getMock();
		}
	}

	public static function dataCheckInput(): array {
		return [
			'Call with existing user should pass check' => [
				[['uid', 'username']],
				[],
				[],
				true,
				null,
			],
			'Call with non-existing user should fail check' => [
				[['uid', 'username']],
				[],
				[],
				false,
				'The user "username" does not exist.',
			],

			'Call with uid, key and --default value should pass check' => [
				[['uid', 'username'], ['key', 'configkey']],
				[],
				[['--default-value', false, true]],
				true,
				null,
			],
			'Call with uid and empty key with default-value option should fail check' => [
				[['uid', 'username'], ['key', '']],
				[],
				[['--default-value', false, true]],
				true,
				'The "default-value" option can only be used when specifying a key.',
			],

			'Call with uid, key, value should pass check' => [
				[['uid', 'username'], ['key', 'configkey'], ['value', '']],
				[],
				[],
				true,
				null,
			],
			'Call with uid, empty key and empty value should fail check' => [
				[['uid', 'username'], ['key', ''], ['value', '']],
				[],
				[],
				true,
				'The value argument can only be used when specifying a key.',
			],
			'Call with uid, key, empty value and default-value option should fail check' => [
				[['uid', 'username'], ['key', 'configkey'], ['value', '']],
				[],
				[['--default-value', false, true]],
				true,
				'The value argument can not be used together with "default-value".',
			],
			'Call with uid, key, empty value and update-only option should pass check' => [
				[['uid', 'username'], ['key', 'configkey'], ['value', '']],
				[['update-only', true]],
				[],
				true,
				null,
			],
			'Call with uid, key, null value and update-only option should fail check' => [
				[['uid', 'username'], ['key', 'configkey'], ['value', null]],
				[['update-only', true]],
				[],
				true,
				'The "update-only" option can only be used together with "value".',
			],

			'Call with uid, key and delete option should pass check' => [
				[['uid', 'username'], ['key', 'configkey']],
				[['delete', true]],
				[],
				true,
				null,
			],
			'Call with uid, empty key and delete option should fail check' => [
				[['uid', 'username'], ['key', '']],
				[['delete', true]],
				[],
				true,
				'The "delete" option can only be used when specifying a key.',
			],
			'Call with uid, key, delete option and default-value should fail check' => [
				[['uid', 'username'], ['key', 'configkey']],
				[['delete', true]],
				[['--default-value', false, true]],
				true,
				'The "delete" option can not be used together with "default-value".',
			],
			'Call with uid, key, empty value and delete option should fail check' => [
				[['uid', 'username'], ['key', 'configkey'], ['value', '']],
				[['delete', true]],
				[],
				true,
				'The "delete" option can not be used together with "value".',
			],
			'Call with uid, key, delete and error-if-not-exists should pass check' => [
				[['uid', 'username'], ['key', 'configkey']],
				[['delete', true], ['error-if-not-exists', true]],
				[],
				true,
				null,
			],
			'Call with uid, key and error-if-not-exists should fail check' => [
				[['uid', 'username'], ['key', 'configkey']],
				[['delete', false], ['error-if-not-exists', true]],
				[],
				true,
				'The "error-if-not-exists" option can only be used together with "delete".',
			],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataCheckInput')]
	public function testCheckInput(array $arguments, array $options, array $parameterOptions, bool $existingUser, ?string $expectedException): void {
		$this->consoleInput->expects($this->any())
			->method('getArgument')
			->willReturnMap($arguments);
		$this->consoleInput->expects($this->any())
			->method('getOption')
			->willReturnMap($options);
		$this->consoleInput->expects($this->any())
			->method('hasParameterOption')
			->willReturnCallback(function (string|array $values, bool $onlyParams = false) use ($parameterOptions): bool {
				$arguments = func_get_args();
				foreach ($parameterOptions as $parameterOption) {
					// check the arguments of the function, if they are the same, return the mocked value
					if (array_diff($arguments, $parameterOption) === []) {
						return end($parameterOption);
					}
				}

				return false;
			});

		$returnedUser = null;
		if ($existingUser) {
			$mockUser = $this->createMock(IUser::class);
			$mockUser->expects($this->once())->method('getUID')->willReturn('user');
			$returnedUser = $mockUser;
		}
		$this->userManager->expects($this->once())
			->method('get')
			->willReturn($returnedUser);

		$command = $this->getCommand();
		try {
			$this->invokePrivate($command, 'checkInput', [$this->consoleInput]);
			$this->assertNull($expectedException);
		} catch (\InvalidArgumentException $e) {
			$this->assertEquals($expectedException, $e->getMessage());
		}
	}

	public function testCheckInputExceptionCatch(): void {
		$command = $this->getCommand(['checkInput']);
		$command->expects($this->once())
			->method('checkInput')
			->willThrowException(new \InvalidArgumentException('test'));

		$this->consoleOutput->expects($this->once())
			->method('writeln')
			->with('<error>test</error>');

		$this->assertEquals(1, $this->invokePrivate($command, 'execute', [$this->consoleInput, $this->consoleOutput]));
	}

	public static function dataExecuteDeleteProfileProperty(): array {
		return [
			'Deleting existing property should succeed' => ['address', 'Berlin', false, null, Command::SUCCESS],
			'Deleting existing property with error-if-not-exists should succeed' => ['address', 'Berlin', true, null, Command::SUCCESS],
			'Deleting non-existing property should succeed' => ['address', '', false, null, Command::SUCCESS],
			'Deleting non-existing property with error-if-not-exists should fail' => ['address', '', true, '<error>The property does not exist for user "username".</error>', Command::FAILURE],
		];
	}

	/**
	 * Tests the deletion mechanism on profile settings.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataExecuteDeleteProfileProperty')]
	public function testExecuteDeleteProfileProperty(string $configKey, string $value, bool $errorIfNotExists, ?string $expectedLine, int $expectedReturn): void {
		$uid = 'username';
		$appName = 'profile';
		$command = $this->getCommand([
			'writeArrayInOutputFormat',
			'checkInput',
		]);

		$this->consoleInput->expects($this->any())
			->method('getArgument')
			->willReturnMap([
				['uid', $uid],
				['app', $appName],
				['key', $configKey],
			]);

		$mocks = $this->setupProfilePropertiesMock([$configKey => $value]);

		$command->expects($this->once())
			->method('checkInput')
			->willReturn($mocks['userMock']);

		$this->consoleInput->expects($this->atLeastOnce())
			->method('hasParameterOption')
			->willReturnMap([
				['--delete', false, true],
				['--error-if-not-exists', false, $errorIfNotExists],
			]);

		if ($expectedLine === null) {
			$this->consoleOutput->expects($this->never())
				->method('writeln');
			$mocks['profilePropertiesMocks'][0]->expects($this->once())
				->method('setValue')
				->with('');
			$this->accountManager->expects($this->once())
				->method('updateAccount')
				->with($mocks['accountMock']);
		} else {
			$this->consoleOutput->expects($this->once())
				->method('writeln')
				->with($expectedLine);
			$this->accountManager->expects($this->never())
				->method('updateAccount');
		}

		$this->assertEquals($expectedReturn, $this->invokePrivate($command, 'execute', [$this->consoleInput, $this->consoleOutput]));
	}

	public function testExecuteSetProfileProperty(): void {
		$command = $this->getCommand([
			'writeArrayInOutputFormat',
			'checkInput',
		]);

		$uid = 'username';
		$propertyKey = 'address';
		$propertyValue = 'Barcelona';

		$this->consoleInput->expects($this->atLeast(3))
			->method('getArgument')
			->willReturnMap([
				['uid', $uid],
				['key', $propertyKey],
				['value', $propertyValue],
			]);

		$mocks = $this->setupProfilePropertiesMock([$propertyKey => $propertyValue]);

		$command->expects($this->once())
			->method('checkInput')
			->willReturn($mocks['userMock']);

		$mocks['profilePropertiesMocks'][0]->expects($this->once())
			->method('setValue')
			->with($propertyValue);
		$this->accountManager->expects($this->once())
			->method('updateAccount')
			->with($mocks['accountMock']);

		$this->assertEquals(0, $this->invokePrivate($command, 'execute', [$this->consoleInput, $this->consoleOutput]));
	}

	/**
	 * Prepares a set (value given) or delete (value null) call for a key that must go through IUser.
	 * The account property is expected to receive $synced, or to stay untouched when $synced is null.
	 *
	 * @return array{0: Profile&MockObject, 1: IUser&MockObject}
	 */
	private function prepareUserBackedProperty(string $key, ?string $inputValue, ?string $synced, bool $errorIfNotExists = false, ?\Throwable $updateFails = null): array {
		$command = $this->getCommand(['checkInput']);

		$this->consoleInput->method('getArgument')
			->willReturnMap([
				['uid', 'username'],
				['key', $key],
				['value', $inputValue],
			]);
		$this->consoleInput->method('hasParameterOption')
			->willReturnCallback(fn (string $option): bool => $inputValue === null
				&& ($option === '--delete' || ($errorIfNotExists && $option === '--error-if-not-exists')));

		$user = $this->createMock(IUser::class);
		$property = $this->getAccountPropertyMock($key, 'drifted');
		$account = $this->createMock(IAccount::class);
		$account->method('getUser')->willReturn($user);
		$account->method('getProperty')->with($key)->willReturn($property);
		$this->accountManager->method('getAccount')->with($user)->willReturn($account);
		$command->method('checkInput')->willReturn($user);

		if ($synced === null) {
			$property->expects($this->never())->method('setValue');
			$this->accountManager->expects($this->never())->method('updateAccount');
		} else {
			$property->expects($this->once())->method('setValue')->with($synced);
			$update = $this->accountManager->expects($this->once())->method('updateAccount')->with($account);
			if ($updateFails !== null) {
				$update->willThrowException($updateFails);
			}
		}

		return [$command, $user];
	}

	public static function dataExecuteEmail(): array {
		return [
			'Setting email should update system address and account' => ['New@Example.com', 'old@example.com', 'new@example.com'],
			'Setting unchanged email should still sync a drifted account' => ['old@example.com', 'old@example.com', 'old@example.com'],
			'Deleting email should clear system address and account' => [null, 'old@example.com', ''],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataExecuteEmail')]
	public function testExecuteEmail(?string $inputValue, string $systemValue, string $synced): void {
		[$command, $user] = $this->prepareUserBackedProperty('email', $inputValue, $synced);
		$this->emailValidator->method('isValid')->willReturn(true);

		$user->expects($this->once())
			->method('setSystemEMailAddress')
			->with($inputValue ?? '');
		$user->method('getSystemEMailAddress')->willReturnOnConsecutiveCalls($systemValue, $synced === '' ? null : $synced);

		$this->assertEquals(Command::SUCCESS, $this->invokePrivate($command, 'execute', [$this->consoleInput, $this->consoleOutput]));
	}

	public function testExecuteEmailAccountUpdateFails(): void {
		[$command, $user] = $this->prepareUserBackedProperty('email', 'new@example.com', 'new@example.com', false, new \InvalidArgumentException('phone'));
		$this->emailValidator->method('isValid')->willReturn(true);
		$user->method('getSystemEMailAddress')->willReturnOnConsecutiveCalls('old@example.com', 'new@example.com');
		$this->consoleOutput->expects($this->once())
			->method('writeln')
			->with('<error>Could not save: phone</error>');

		$this->assertEquals(Command::FAILURE, $this->invokePrivate($command, 'execute', [$this->consoleInput, $this->consoleOutput]));
	}

	public function testExecuteInvalidEmail(): void {
		[$command, $user] = $this->prepareUserBackedProperty('email', 'no mail', null);
		$this->emailValidator->method('isValid')->with('no mail')->willReturn(false);

		$user->expects($this->never())->method('setSystemEMailAddress');
		$this->consoleOutput->expects($this->once())
			->method('writeln')
			->with('<error>Invalid email address</error>');

		$this->assertEquals(Command::FAILURE, $this->invokePrivate($command, 'execute', [$this->consoleInput, $this->consoleOutput]));
	}

	public static function dataExecuteDeleteEmailErrorIfNotExists(): array {
		return [
			'System address set should delete' => ['old@example.com', Command::SUCCESS],
			'System address empty should fail' => [null, Command::FAILURE],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataExecuteDeleteEmailErrorIfNotExists')]
	public function testExecuteDeleteEmailErrorIfNotExists(?string $systemValue, int $expectedReturn): void {
		$success = $expectedReturn === Command::SUCCESS;
		[$command, $user] = $this->prepareUserBackedProperty('email', null, $success ? '' : null, true);

		$user->method('getSystemEMailAddress')->willReturnOnConsecutiveCalls($systemValue, null);
		$user->expects($success ? $this->once() : $this->never())->method('setSystemEMailAddress')->with('');

		$this->assertEquals($expectedReturn, $this->invokePrivate($command, 'execute', [$this->consoleInput, $this->consoleOutput]));
	}

	public static function dataExecuteGetEmail(): array {
		return [
			'Getting email should print the system address' => [null, 'new@example.com', 'new@example.com', Command::SUCCESS],
			'Getting unset email should fail' => [null, null, '<error>The property does not exist for user "username".</error>', Command::FAILURE],
			'Updating unset email with update-only should fail' => ['a@example.com', null, '<error>The property does not exist for user "username".</error>', Command::FAILURE],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataExecuteGetEmail')]
	public function testExecuteGetEmail(?string $inputValue, ?string $systemValue, string $expectedLine, int $expectedReturn): void {
		$command = $this->getCommand(['checkInput']);
		$this->consoleInput->method('getArgument')
			->willReturnMap([
				['uid', 'username'],
				['key', 'email'],
				['value', $inputValue],
			]);
		$this->consoleInput->method('hasParameterOption')
			->willReturnCallback(fn (string $option): bool => $option === '--update-only');

		$user = $this->createMock(IUser::class);
		$user->method('getSystemEMailAddress')->willReturn($systemValue);
		$user->expects($this->never())->method('setSystemEMailAddress');
		$account = $this->createMock(IAccount::class);
		$account->method('getUser')->willReturn($user);
		$account->expects($this->never())->method('getProperty');
		$this->accountManager->method('getAccount')->willReturn($account);
		$command->method('checkInput')->willReturn($user);

		$this->consoleOutput->expects($this->once())
			->method('writeln')
			->with($expectedLine);

		$this->assertEquals($expectedReturn, $this->invokePrivate($command, 'execute', [$this->consoleInput, $this->consoleOutput]));
	}

	public static function dataExecuteSetDisplayName(): array {
		return [
			'Setting new display name should succeed' => ['New Name', true, 'New Name'],
			'Setting unchanged display name should still sync a drifted account' => ['Old Name', false, 'Old Name'],
			'Surrounding whitespace should be ignored' => [' Old Name ', false, 'Old Name'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataExecuteSetDisplayName')]
	public function testExecuteSetDisplayName(string $inputValue, bool $changed, string $synced): void {
		[$command, $user] = $this->prepareUserBackedProperty('displayname', $inputValue, $synced);

		$user->expects($this->once())
			->method('setDisplayName')
			->with($synced)
			->willReturn($changed);
		$user->method('getDisplayName')->willReturn($synced);
		$this->consoleOutput->expects($this->never())
			->method('writeln');

		$this->assertEquals(Command::SUCCESS, $this->invokePrivate($command, 'execute', [$this->consoleInput, $this->consoleOutput]));
	}

	public static function dataExecuteDisplayNameFailure(): array {
		return [
			'Setting display name rejected by backend should fail' => ['New Name', false, '<error>Could not set display name</error>'],
			'Setting display name the backend throws on should fail' => ['New Name', true, '<error>Could not save: Invalid displayname</error>'],
			'Deleting display name should fail' => [null, false, '<error>New display name can\'t be empty</error>'],
			'Whitespace-only display name should fail' => ['   ', false, '<error>New display name can\'t be empty</error>'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataExecuteDisplayNameFailure')]
	public function testExecuteDisplayNameFailure(?string $inputValue, bool $throws, string $expectedLine): void {
		[$command, $user] = $this->prepareUserBackedProperty('displayname', $inputValue, null);

		$setter = $user->method('setDisplayName');
		$throws ? $setter->willThrowException(new \InvalidArgumentException('Invalid displayname')) : $setter->willReturn(false);
		$user->method('getDisplayName')->willReturn('Old Name');
		$this->consoleOutput->expects($this->once())
			->method('writeln')
			->with($expectedLine);

		$this->assertEquals(Command::FAILURE, $this->invokePrivate($command, 'execute', [$this->consoleInput, $this->consoleOutput]));
	}

	public static function dataExecuteGet(): array {
		return [
			'Get property with set value should pass' => ['configkey', 'value', null, 'value', Command::SUCCESS],
			'Get property with empty value and default-value option should pass' => ['configkey', '', 'default-value', 'default-value', Command::SUCCESS],
			'Get property with empty value should fail' => ['configkey', '', null, '<error>The property does not exist for user "username".</error>', Command::FAILURE],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataExecuteGet')]
	public function testExecuteGet(string $key, string $value, ?string $defaultValue, string $expectedLine, int $expectedReturn): void {
		$command = $this->getCommand([
			'writeArrayInOutputFormat',
			'checkInput',
		]);

		$uid = 'username';

		$this->consoleInput->expects($this->any())
			->method('getArgument')
			->willReturnMap([
				['uid', $uid],
				['key', $key],
			]);

		$mocks = $this->setupProfilePropertiesMock([$key => $value]);

		$command->expects($this->once())
			->method('checkInput')
			->willReturn($mocks['userMock']);

		if ($value === '') {
			if ($defaultValue === null) {
				$this->consoleInput->expects($this->atLeastOnce())
					->method('hasParameterOption')
					->willReturn(false);
			} else {
				$this->consoleInput->expects($this->atLeastOnce())
					->method('hasParameterOption')
					->willReturnCallback(fn (string|array $values): bool => $values === '--default-value');
				$this->consoleInput->expects($this->once())
					->method('getOption')
					->with('default-value')
					->willReturn($defaultValue);
			}
		}

		$this->consoleOutput->expects($this->once())
			->method('writeln')
			->with($expectedLine);

		$this->assertEquals($expectedReturn, $this->invokePrivate($command, 'execute', [$this->consoleInput, $this->consoleOutput]));
	}

	public function testExecuteList(): void {
		$uid = 'username';
		$profileData = [
			'pronouns' => 'they/them',
			'address' => 'Berlin',
		];

		$command = $this->getCommand([
			'writeArrayInOutputFormat',
			'checkInput',
		]);

		$this->consoleInput->expects($this->any())
			->method('getArgument')
			->willReturnMap([
				['uid', $uid],
				['key', ''],
			]);

		$mocks = $this->setupProfilePropertiesMock(['address' => $profileData['address'], 'pronouns' => $profileData['pronouns'], 'email' => 'drifted@example.com', 'displayname' => 'Drifted']);
		$mocks['accountMock']->method('getUser')->willReturn($mocks['userMock']);
		$mocks['userMock']->method('getSystemEMailAddress')->willReturn(null);
		$mocks['userMock']->method('getDisplayName')->willReturn('System Name');

		$command->expects($this->once())
			->method('checkInput')
			->willReturn($mocks['userMock']);

		$command->expects($this->once())
			->method('writeArrayInOutputFormat')
			->with($this->consoleInput, $this->consoleOutput, $profileData + ['displayname' => 'System Name']);

		$this->assertEquals(0, $this->invokePrivate($command, 'execute', [$this->consoleInput, $this->consoleOutput]));
	}

	/**
	 * Helper to avoid boilerplate in tests in this file when mocking objects
	 * of IAccountProperty type.
	 *
	 * @param array<string, string> $properties the properties to be set up as key => value
	 * @return array{
	 *     userMock: IUser&MockObject,
	 *     accountMock: IAccount&MockObject,
	 *     profilePropertiesMocks: IAccountProperty&MockObject[]
	 * }
	 */
	private function setupProfilePropertiesMock(array $properties): array {
		$userMock = $this->createMock(IUser::class);
		$accountMock = $this->createMock(IAccount::class);
		$this->accountManager->expects($this->atLeastOnce())
			->method('getAccount')
			->with($userMock)
			->willReturn($accountMock);

		/** @var IAccountProperty&MockObject[] $propertiesMocks */
		$propertiesMocks = [];
		foreach ($properties as $key => $value) {
			$propertiesMocks[] = $this->getAccountPropertyMock($key, $value);
		}

		if (count($properties) === 1) {
			$accountMock->expects($this->atLeastOnce())
				->method('getProperty')
				->with(array_keys($properties)[0])
				->willReturn($propertiesMocks[array_key_first($propertiesMocks)]);
		} else {
			$accountMock->expects($this->atLeastOnce())
				->method('getAllProperties')
				->willReturnCallback(function () use ($propertiesMocks) {
					foreach ($propertiesMocks as $property) {
						yield $property;
					}
				});
		}

		return [
			'userMock' => $userMock,
			'accountMock' => $accountMock,
			'profilePropertiesMocks' => $propertiesMocks,
		];
	}

	private function getAccountPropertyMock(string $name, string $value): IAccountProperty&MockObject {
		$propertyMock = $this->getMockBuilder(IAccountProperty::class)
			->disableOriginalConstructor()
			->getMock();
		$propertyMock->expects($this->any())
			->method('getName')
			->willReturn($name);
		$propertyMock->expects($this->any())
			->method('getValue')
			->willReturn($value);

		return $propertyMock;
	}
}
