<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\WorkflowEngine\Tests\Service;

use LogicException;
use NCU\WorkflowEngine\RuntimeOperation;
use OCA\WorkflowEngine\Check\FileMimeType;
use OCA\WorkflowEngine\Check\FileName;
use OCA\WorkflowEngine\Check\FileSize;
use OCA\WorkflowEngine\Check\FileSystemTags;
use OCA\WorkflowEngine\Check\RequestRemoteAddress;
use OCA\WorkflowEngine\Check\RequestTime;
use OCA\WorkflowEngine\Check\RequestURL;
use OCA\WorkflowEngine\Check\RequestUserAgent;
use OCA\WorkflowEngine\Check\UserGroupMembership;
use OCA\WorkflowEngine\Helper\ScopeContext;
use OCA\WorkflowEngine\Manager;
use OCA\WorkflowEngine\Service\Logger;
use OCA\WorkflowEngine\Service\RuleMatcher;
use OCP\Files\Storage\IStorage;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use OCP\WorkflowEngine\ICheck;
use OCP\WorkflowEngine\IEntity;
use OCP\WorkflowEngine\IFileCheck;
use OCP\WorkflowEngine\IManager;
use OCP\WorkflowEngine\IOperation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Test\TestCase;
use UnexpectedValueException;

class RuleMatcherTest extends TestCase {
	private IUserSession&MockObject $session;

	private ContainerInterface&MockObject $container;

	private IL10N&MockObject $l;

	private Manager&MockObject $manager;

	private Logger&MockObject $logger;

	private RuleMatcher $ruleMatcher;

	private IOperation&MockObject $operation;

	private IEntity&MockObject $entity;

	protected function setUp(): void {
		parent::setUp();

		$this->session = $this->createMock(IUserSession::class);
		$this->session->method('getUser')->willReturn(null);

		$this->container = $this->createMock(ContainerInterface::class);
		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')->willReturnArgument(0);

		$this->manager = $this->createMock(Manager::class);
		$this->manager->method('isUserScopeEnabled')->willReturn(false);
		$this->manager->method('getAllConfiguredScopesForOperation')->willReturn([]);
		$this->manager->method('getAllConfiguredScopesForRuntimeOperation')->willReturn([]);

		$this->logger = $this->createMock(Logger::class);

		$this->operation = $this->createMock(IOperation::class);
		$this->entity = $this->createMock(IEntity::class);

		$this->ruleMatcher = new RuleMatcher(
			$this->session,
			$this->container,
			$this->l,
			$this->manager,
			$this->logger,
		);
	}

	public function testSetOperationThrowsIfCalledTwice(): void {
		$this->ruleMatcher->setOperation($this->operation);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('This method must not be called more than once');

		$this->ruleMatcher->setOperation($this->operation);
	}

	public function testSetEntityThrowsIfCalledTwice(): void {
		$this->ruleMatcher->setEntity($this->entity);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('This method must not be called more than once');

		$this->ruleMatcher->setEntity($this->entity);
	}

	public function testSetEventNameThrowsIfCalledTwice(): void {
		$this->ruleMatcher->setEventName('MyEvent');
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('This method must not be called more than once');

		$this->ruleMatcher->setEventName('MyEvent');
	}

	public function testGetEntityThrowsIfNotSet(): void {
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('Entity was not set yet');

		$this->ruleMatcher->getEntity();
	}

	public function testGetFlowsThrowsIfOperationNotSet(): void {
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Operation is not set');

		$this->ruleMatcher->getFlows();
	}

	/**
	 * @param string[] $events
	 * @return array<string, bool|int|string>
	 */
	private function buildDbOperation(string $name = 'DbOp', array $events = ['MyEvent']): array {
		return [
			'id' => 1,
			'class' => $this->operation::class,
			'name' => $name,
			'checks' => '[]',
			'operation' => '',
			'entity' => $this->entity::class,
			'events' => json_encode($events),
		];
	}

	/**
	 * @param string[] $events
	 */
	private function buildRuntimeOperation(string $name = 'RuntimeOp', array $events = ['MyEvent']): RuntimeOperation {
		return new RuntimeOperation(
			id: 'runtime-op-1',
			class: $this->operation::class,
			name: $name,
			checks: [],
			operation: '',
			entity: $this->entity::class,
			events: $events,
			appId: 'testapp',
		);
	}

	public function testGetFlowsReturnsMatchingDbOperation(): void {
		$this->manager->method('getOperations')->willReturn([$this->buildDbOperation()]);
		$this->manager->method('getRuntimeOperations')->willReturn([]);
		$this->manager->method('getChecks')->willReturn([]);

		$this->ruleMatcher->setOperation($this->operation);
		$this->ruleMatcher->setEventName('MyEvent');

		$result = $this->ruleMatcher->getFlows(true);

		$this->assertIsArray($result);
		$this->assertSame('DbOp', $result['name']);
	}

	public function testGetFlowsSkipsDbOperationWithNonMatchingEvent(): void {
		$this->manager->method('getOperations')->willReturn([$this->buildDbOperation('DbOp', ['OtherEvent'])]);
		$this->manager->method('getRuntimeOperations')->willReturn([]);
		$this->manager->method('getChecks')->willReturn([]);

		$this->ruleMatcher->setOperation($this->operation);
		$this->ruleMatcher->setEventName('MyEvent');

		$this->assertSame([], $this->ruleMatcher->getFlows(false));
	}

	public function testGetFlowsReturnsMatchingRuntimeOperation(): void {
		$this->manager->method('getOperations')->willReturn([]);
		$this->manager->method('getRuntimeOperations')->willReturn([$this->buildRuntimeOperation()]);
		$this->manager->method('getRuntimeChecks')->willReturn([]);

		$this->ruleMatcher->setOperation($this->operation);
		$this->ruleMatcher->setEventName('MyEvent');

		$result = $this->ruleMatcher->getFlows(true);

		$this->assertIsArray($result);
		$this->assertSame('RuntimeOp', $result['name']);
		$this->assertTrue($result['runtime']);
	}

	public function testGetFlowsSkipsRuntimeOperationWithNonMatchingEvent(): void {
		$this->manager->method('getOperations')->willReturn([]);
		$this->manager->method('getRuntimeOperations')->willReturn([$this->buildRuntimeOperation('RuntimeOp', ['OtherEvent'])]);
		$this->manager->method('getRuntimeChecks')->willReturn([]);

		$this->ruleMatcher->setOperation($this->operation);
		$this->ruleMatcher->setEventName('MyEvent');

		$this->assertSame([], $this->ruleMatcher->getFlows(false));
	}

	public function testGetFlowsMixedOperationsWithEventFilter(): void {
		$this->manager->method('getOperations')
			->willReturn([$this->buildDbOperation('DbOp', ['MyEvent'])]);
		$this->manager->method('getRuntimeOperations')
			->willReturn([$this->buildRuntimeOperation('RuntimeOp', ['OtherEvent'])]);
		$this->manager->method('getChecks')->willReturn([]);
		$this->manager->method('getRuntimeChecks')->willReturn([]);

		$this->ruleMatcher->setOperation($this->operation);
		$this->ruleMatcher->setEventName('MyEvent');

		$results = $this->ruleMatcher->getFlows(false);

		$this->assertCount(1, $results);
		$this->assertSame('DbOp', $results[0]['name']);
	}

	public function testGetFlowsReturnAllMatches(): void {
		$this->manager->method('getOperations')
			->willReturn([$this->buildDbOperation('DbOp')]);
		$this->manager->method('getRuntimeOperations')
			->willReturn([$this->buildRuntimeOperation('RuntimeOp')]);
		$this->manager->method('getChecks')->willReturn([]);
		$this->manager->method('getRuntimeChecks')->willReturn([]);

		$this->ruleMatcher->setOperation($this->operation);
		$this->ruleMatcher->setEventName('MyEvent');

		$results = $this->ruleMatcher->getFlows(false);

		$this->assertCount(2, $results);
		$names = array_column($results, 'name');
		$this->assertContains('DbOp', $names);
		$this->assertContains('RuntimeOp', $names);
	}

	public function testGetFlowsReturnFirstMatchOnly(): void {
		$this->manager->method('getOperations')
			->willReturn([$this->buildDbOperation('DbOp'), $this->buildDbOperation('DbOp2')]);
		$this->manager->method('getRuntimeOperations')->willReturn([]);
		$this->manager->method('getChecks')->willReturn([]);

		$this->ruleMatcher->setOperation($this->operation);
		$this->ruleMatcher->setEventName('MyEvent');

		$result = $this->ruleMatcher->getFlows(true);

		$this->assertIsArray($result);
		$this->assertArrayHasKey('name', $result);
		$this->assertSame('DbOp', $result['name']);
	}

	public function testGetFlowsSkipsOperationWhenCheckFails(): void {
		$checkData = ['class' => ICheck::class, 'operator' => 'is', 'value' => 'x'];
		$this->manager->method('getOperations')->willReturn([$this->buildDbOperation()]);
		$this->manager->method('getRuntimeOperations')->willReturn([]);
		$this->manager->method('getChecks')->willReturn([$checkData]);

		$checkInstance = $this->createMock(ICheck::class);
		$checkInstance->method('executeCheck')->willReturn(false);
		$this->container->method('get')->willReturn($checkInstance);

		$this->ruleMatcher->setOperation($this->operation);
		$this->ruleMatcher->setEventName('MyEvent');

		$this->assertSame([], $this->ruleMatcher->getFlows(false));
	}

	public function testGetFlowsIncludesOperationWhenCheckPasses(): void {
		$checkData = ['class' => ICheck::class, 'operator' => 'is', 'value' => 'x'];
		$this->manager->method('getOperations')->willReturn([$this->buildDbOperation()]);
		$this->manager->method('getRuntimeOperations')->willReturn([]);
		$this->manager->method('getChecks')->willReturn([$checkData]);

		$checkInstance = $this->createMock(ICheck::class);
		$checkInstance->method('executeCheck')->willReturn(true);
		$this->container->method('get')->willReturn($checkInstance);

		$this->ruleMatcher->setOperation($this->operation);
		$this->ruleMatcher->setEventName('MyEvent');

		$results = $this->ruleMatcher->getFlows(false);
		$this->assertCount(1, $results);
	}

	public static function dataGetFlowsWithFlowOfAnotherUser(): array {
		// bob acts on a file that alice can access too, a null actor has no user session
		return [
			'admin flow' => ['bob', null, [RequestRemoteAddress::class, RequestUserAgent::class, RequestURL::class, UserGroupMembership::class], false, true],
			'own flow' => ['bob', 'bob', [RequestRemoteAddress::class, RequestUserAgent::class], false, true],
			'own runtime flow' => ['bob', 'bob', [RequestUserAgent::class], true, true],
			'flow of another user, file name' => ['bob', 'alice', [FileName::class], false, true],
			'flow of another user, mime type' => ['bob', 'alice', [FileMimeType::class], false, true],
			'flow of another user, tags' => ['bob', 'alice', [FileSystemTags::class], false, true],
			'flow of another user, file size' => ['bob', 'alice', [FileSize::class], false, true],
			'flow of another user, time' => ['bob', 'alice', [RequestTime::class], false, true],
			'flow of another user, file size with leading backslash' => ['bob', 'alice', ['\\' . FileSize::class], false, true],
			'flow of another user, remote address' => ['bob', 'alice', [RequestRemoteAddress::class], false, false],
			'flow of another user, user agent' => ['bob', 'alice', [RequestUserAgent::class], false, false],
			'flow of another user, URL' => ['bob', 'alice', [RequestURL::class], false, false],
			'flow of another user, group membership' => ['bob', 'alice', [UserGroupMembership::class], false, false],
			'flow of another user, check of another app' => ['bob', 'alice', [ICheck::class], false, false],
			'flow of another user, file name and user agent' => ['bob', 'alice', [FileName::class, RequestUserAgent::class], false, false],
			'flow of another user, file name limited to admin flows' => ['bob', 'alice', [FileName::class], false, false, true, false],
			'own flow, file name limited to admin flows' => ['bob', 'bob', [FileName::class], false, true, true, false],
			'runtime flow of another user, file name' => ['bob', 'alice', [FileName::class], true, true],
			'runtime flow of another user, user agent' => ['bob', 'alice', [RequestUserAgent::class], true, false],
			'no user session, file name' => [null, 'alice', [FileName::class], false, true],
			'no user session, remote address' => [null, 'alice', [RequestRemoteAddress::class], false, false],
			'no user session, URL' => [null, 'alice', [RequestURL::class], false, false],
			'admin flow, personal flows disabled' => ['bob', null, [FileName::class], false, true, false],
			'own flow, personal flows disabled' => ['bob', 'bob', [FileName::class], false, false, false],
			'flow of another user, personal flows disabled' => ['bob', 'alice', [FileName::class], false, false, false],
		];
	}

	/**
	 * @param list<class-string<ICheck>> $checkClasses
	 */
	#[DataProvider('dataGetFlowsWithFlowOfAnotherUser')]
	public function testGetFlowsWithFlowOfAnotherUser(?string $actorId, ?string $flowOwnerId, array $checkClasses, bool $isRuntime, bool $expected, bool $userScopeEnabled = true, bool $checksAvailableForUsers = true): void {
		$flowScope = $flowOwnerId === null
			? new ScopeContext(IManager::SCOPE_ADMIN)
			: new ScopeContext(IManager::SCOPE_USER, $flowOwnerId);
		$flow = $isRuntime ? $this->buildRuntimeOperation() : $this->buildDbOperation();
		$flowsOfScope = fn (string $class, ScopeContext $scope): array => $scope->getHash() === $flowScope->getHash() ? [$flow] : [];
		$checks = array_map(fn (string $class): array => ['class' => $class, 'operator' => 'is', 'value' => 'x'], $checkClasses);

		$manager = $this->createMock(Manager::class);
		$manager->method('isUserScopeEnabled')->willReturn($userScopeEnabled);
		$manager->method('getAllConfiguredScopesForOperation')->willReturn($isRuntime ? [] : [$flowScope->getHash() => $flowScope]);
		$manager->method('getAllConfiguredScopesForRuntimeOperation')->willReturn($isRuntime ? [$flowScope->getHash() => $flowScope] : []);
		$manager->method('getOperations')->willReturnCallback($isRuntime ? fn (): array => [] : $flowsOfScope);
		$manager->method('getRuntimeOperations')->willReturnCallback($isRuntime ? $flowsOfScope : fn (): array => []);
		$manager->method('getChecks')->willReturn($checks);
		$manager->method('getRuntimeChecks')->willReturn($checks);

		$ruleMatcher = $this->buildRuleMatcherForSharedFile($actorId, $manager, $checksAvailableForUsers);
		$this->assertCount($expected ? 1 : 0, $ruleMatcher->getFlows(false));
	}

	public function testGetFlowsWithFlowsOfAllScopes(): void {
		$adminScope = new ScopeContext(IManager::SCOPE_ADMIN);
		$bobScope = new ScopeContext(IManager::SCOPE_USER, 'bob');
		$aliceScope = new ScopeContext(IManager::SCOPE_USER, 'alice');
		$flows = [
			$adminScope->getHash() => [[...$this->buildDbOperation('admin, remote address'), 'checks' => '[1]']],
			$bobScope->getHash() => [[...$this->buildDbOperation('bob, user agent'), 'checks' => '[2]']],
			$aliceScope->getHash() => [
				[...$this->buildDbOperation('alice, user agent'), 'checks' => '[2]'],
				[...$this->buildDbOperation('alice, file name'), 'checks' => '[3]'],
			],
		];
		$checks = [
			1 => ['class' => RequestRemoteAddress::class, 'operator' => 'is', 'value' => 'x'],
			2 => ['class' => RequestUserAgent::class, 'operator' => 'is', 'value' => 'x'],
			3 => ['class' => FileName::class, 'operator' => 'is', 'value' => 'x'],
		];

		$manager = $this->createMock(Manager::class);
		$manager->method('isUserScopeEnabled')->willReturn(true);
		$manager->method('getAllConfiguredScopesForOperation')->willReturn([
			$adminScope->getHash() => $adminScope,
			$bobScope->getHash() => $bobScope,
			$aliceScope->getHash() => $aliceScope,
		]);
		$manager->method('getAllConfiguredScopesForRuntimeOperation')->willReturn([]);
		$manager->method('getOperations')
			->willReturnCallback(fn (string $class, ScopeContext $scope): array => $flows[$scope->getHash()]);
		$manager->method('getRuntimeOperations')->willReturn([]);
		$manager->method('getChecks')
			->willReturnCallback(fn (array $checkIds): array => array_map(fn (int $id): array => $checks[$id], $checkIds));

		$ruleMatcher = $this->buildRuleMatcherForSharedFile('bob', $manager);
		$this->assertSame(
			['admin, remote address', 'bob, user agent', 'alice, file name'],
			array_column($ruleMatcher->getFlows(false), 'name'),
		);
	}

	public function testGetFirstFlowSkipsFlowOfAnotherUser(): void {
		$aliceScope = new ScopeContext(IManager::SCOPE_USER, 'alice');
		$flows = [
			[...$this->buildDbOperation('alice, user agent'), 'checks' => '[1]'],
			[...$this->buildDbOperation('alice, file name'), 'checks' => '[2]'],
		];
		$checks = [
			1 => ['class' => RequestUserAgent::class, 'operator' => 'is', 'value' => 'x'],
			2 => ['class' => FileName::class, 'operator' => 'is', 'value' => 'x'],
		];

		$manager = $this->createMock(Manager::class);
		$manager->method('isUserScopeEnabled')->willReturn(true);
		$manager->method('getAllConfiguredScopesForOperation')->willReturn([$aliceScope->getHash() => $aliceScope]);
		$manager->method('getAllConfiguredScopesForRuntimeOperation')->willReturn([]);
		$manager->method('getOperations')
			->willReturnCallback(fn (string $class, ScopeContext $scope): array => $scope->getHash() === $aliceScope->getHash() ? $flows : []);
		$manager->method('getRuntimeOperations')->willReturn([]);
		$manager->method('getChecks')
			->willReturnCallback(fn (array $checkIds): array => array_map(fn (int $id): array => $checks[$id], $checkIds));

		$ruleMatcher = $this->buildRuleMatcherForSharedFile('bob', $manager);
		$this->assertSame('alice, file name', $ruleMatcher->getFlows(true)['name']);
	}

	/**
	 * Rule matcher for a file that alice and bob can access, on which every check matches
	 */
	private function buildRuleMatcherForSharedFile(?string $actorId, Manager $manager, bool $checksAvailableForUsers = true): RuleMatcher {
		$actor = null;
		if ($actorId !== null) {
			$actor = $this->createMock(IUser::class);
			$actor->method('getUID')->willReturn($actorId);
		}
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($actor);

		$this->entity->method('isLegitimatedForUserId')
			->willReturnCallback(fn (string $userId): bool => in_array($userId, ['alice', 'bob'], true));
		$this->container->method('get')
			->willReturnCallback(function (string $class) use ($checksAvailableForUsers): ICheck {
				$check = $this->createMock($class);
				$check->method('isAvailableForScope')
					->willReturnCallback(fn (int $scope): bool => $checksAvailableForUsers || $scope === IManager::SCOPE_ADMIN);
				$check->method('executeCheck')->willReturn(true);
				return $check;
			});

		$ruleMatcher = new RuleMatcher($session, $this->container, $this->l, $manager, $this->logger);
		$ruleMatcher->setOperation($this->operation);
		$ruleMatcher->setEntity($this->entity);
		$ruleMatcher->setEventName('MyEvent');
		$ruleMatcher->setFileInfo($this->createMock(IStorage::class), 'files/report.txt');
		return $ruleMatcher;
	}

	public function testCheckWithPlainICheck(): void {
		$checkInstance = $this->createMock(ICheck::class);
		$checkInstance->expects($this->once())
			->method('executeCheck')
			->with('is', 'foo')
			->willReturn(true);
		$this->container->method('get')->willReturn($checkInstance);

		$this->assertTrue($this->ruleMatcher->check(['class' => ICheck::class, 'operator' => 'is', 'value' => 'foo']));
	}

	public function testCheckThrowsForInvalidCheckClass(): void {
		$this->container->method('get')->willReturn(new \stdClass());
		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('Check %s is invalid or does not exist');

		$this->ruleMatcher->check(['class' => \stdClass::class, 'operator' => 'is', 'value' => 'x']);
	}

	public function testCheckWithFileCheckThrowsWithoutFileInfo(): void {
		$checkInstance = $this->createMock(IFileCheck::class);
		$this->container->method('get')->willReturn($checkInstance);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Must set file info before running the check');

		$this->ruleMatcher->check(['class' => IFileCheck::class, 'operator' => 'is', 'value' => 'x']);
	}

	public function testCheckWithFileCheckPassesFileInfo(): void {
		$storage = $this->createMock(IStorage::class);
		$this->ruleMatcher->setFileInfo($storage, '/foo/bar.txt');

		$checkInstance = $this->createMock(FileCheckStub::class);
		$checkInstance->expects($this->once())
			->method('setFileInfo')
			->with($storage, '/foo/bar.txt', false);
		$checkInstance->method('executeCheck')->willReturn(true);
		$this->container->method('get')->willReturn($checkInstance);

		$this->assertTrue($this->ruleMatcher->check(['class' => IFileCheck::class, 'operator' => 'is', 'value' => 'x']));
	}
}
