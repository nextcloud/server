<?php

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\WorkflowEngine\Tests;

use OC\Files\Config\UserMountCache;
use OCA\WorkflowEngine\Entity\File;
use OCA\WorkflowEngine\Helper\ScopeContext;
use OCA\WorkflowEngine\Manager;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\DB\Exception;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Server;
use OCP\SystemTag\ISystemTagManager;
use OCP\WorkflowEngine\Events\RegisterEntitiesEvent;
use OCP\WorkflowEngine\ICheck;
use OCP\WorkflowEngine\IEntity;
use OCP\WorkflowEngine\IEntityEvent;
use OCP\WorkflowEngine\IManager;
use OCP\WorkflowEngine\IOperation;
use OCP\WorkflowEngine\IRuleMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class TestAdminOp implements IOperation {
	public function getDisplayName(): string {
		return 'Admin';
	}

	public function getDescription(): string {
		return '';
	}

	public function getIcon(): string {
		return '';
	}

	public function isAvailableForScope(int $scope): bool {
		return true;
	}

	public function validateOperation(string $name, array $checks, string $operation): void {
	}

	public function onEvent(string $eventName, Event $event, IRuleMatcher $ruleMatcher): void {
	}
}

class TestUserOp extends TestAdminOp {
	public function getDisplayName(): string {
		return 'User';
	}
}

/**
 * Class ManagerTest
 *
 * @package OCA\WorkflowEngine\Tests
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class ManagerTest extends TestCase {
	private const CHECK = ['class' => ICheck::class, 'operator' => 'is', 'value' => 'bar'];

	protected Manager $manager;
	protected IDBConnection $db;
	protected LoggerInterface&MockObject $logger;
	protected ContainerInterface&MockObject $container;
	protected IUserSession&MockObject $session;
	protected IL10N&MockObject $l;
	protected IEventDispatcher&MockObject $dispatcher;
	protected IAppConfig&MockObject $config;
	protected ICacheFactory&MockObject $cacheFactory;
	protected IAppManager&MockObject $appManager;

	protected function setUp(): void {
		parent::setUp();

		$this->db = Server::get(IDBConnection::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')
			->willReturnCallback(function ($text, $parameters = []) {
				return vsprintf($text, $parameters);
			});

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->session = $this->createMock(IUserSession::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->config = $this->createMock(IAppConfig::class);
		$this->cacheFactory = $this->createMock(ICacheFactory::class);
		$this->appManager = $this->createMock(IAppManager::class);

		$this->manager = new Manager(
			$this->db,
			$this->container,
			$this->l,
			$this->logger,
			$this->session,
			$this->dispatcher,
			$this->config,
			$this->cacheFactory,
			$this->appManager,
		);
		$this->clearTables();
	}

	protected function tearDown(): void {
		$this->clearTables();
		parent::tearDown();
	}

	protected function buildScope(?string $scopeId = null): MockObject&ScopeContext {
		$scopeContext = $this->createMock(ScopeContext::class);
		$scopeContext->expects($this->any())
			->method('getScope')
			->willReturn($scopeId ? IManager::SCOPE_USER : IManager::SCOPE_ADMIN);
		$scopeContext->expects($this->any())
			->method('getScopeId')
			->willReturn($scopeId ?? '');
		$scopeContext->expects($this->any())
			->method('getHash')
			->willReturn(md5($scopeId ?? ''));

		return $scopeContext;
	}

	public function clearTables() {
		$query = $this->db->getQueryBuilder();
		foreach (['flow_checks', 'flow_operations', 'flow_operations_scope'] as $table) {
			$query->delete($table)
				->executeStatement();
		}
	}

	/**
	 * @return \ArrayObject<int, CriticalActionPerformedEvent>
	 */
	protected function collectAuditEvents(): \ArrayObject {
		$events = new \ArrayObject();
		$this->dispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use ($events): void {
				if ($event instanceof CriticalActionPerformedEvent) {
					$events[] = $event;
				}
			});
		return $events;
	}

	public function testChecks(): void {
		$check1 = $this->invokePrivate($this->manager, 'addCheck', ['Test', 'equal', 1]);
		$check2 = $this->invokePrivate($this->manager, 'addCheck', ['Test', '!equal', 2]);

		$data = $this->manager->getChecks([$check1]);
		$this->assertArrayHasKey($check1, $data);
		$this->assertArrayNotHasKey($check2, $data);

		$data = $this->manager->getChecks([$check1, $check2]);
		$this->assertArrayHasKey($check1, $data);
		$this->assertArrayHasKey($check2, $data);

		$data = $this->manager->getChecks([$check2, $check1]);
		$this->assertArrayHasKey($check1, $data);
		$this->assertArrayHasKey($check2, $data);

		$data = $this->manager->getChecks([$check2]);
		$this->assertArrayNotHasKey($check1, $data);
		$this->assertArrayHasKey($check2, $data);
	}

	public function testScope(): void {
		$adminScope = $this->buildScope();
		$userScope = $this->buildScope('jackie');
		$entity = File::class;

		$opId1 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\TestOp', 'Test01', [11, 22], 'foo', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId1, $adminScope]);

		$opId2 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\TestOp', 'Test02', [33, 22], 'bar', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId2, $userScope]);
		$opId3 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\TestOp', 'Test03', [11, 44], 'foobar', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId3, $userScope]);

		$this->assertTrue($this->invokePrivate($this->manager, 'canModify', [$opId1, $adminScope]));
		$this->assertFalse($this->invokePrivate($this->manager, 'canModify', [$opId2, $adminScope]));
		$this->assertFalse($this->invokePrivate($this->manager, 'canModify', [$opId3, $adminScope]));

		$this->assertFalse($this->invokePrivate($this->manager, 'canModify', [$opId1, $userScope]));
		$this->assertTrue($this->invokePrivate($this->manager, 'canModify', [$opId2, $userScope]));
		$this->assertTrue($this->invokePrivate($this->manager, 'canModify', [$opId3, $userScope]));
	}

	public function testGetAllOperations(): void {
		$adminScope = $this->buildScope();
		$userScope = $this->buildScope('jackie');
		$entity = File::class;

		$adminOperation = $this->createMock(IOperation::class);
		$adminOperation->expects($this->any())
			->method('isAvailableForScope')
			->willReturnMap([
				[IManager::SCOPE_ADMIN, true],
				[IManager::SCOPE_USER, false],
			]);
		$userOperation = $this->createMock(IOperation::class);
		$userOperation->expects($this->any())
			->method('isAvailableForScope')
			->willReturnMap([
				[IManager::SCOPE_ADMIN, false],
				[IManager::SCOPE_USER, true],
			]);

		$this->container->expects($this->any())
			->method('get')
			->willReturnCallback(function ($className) use ($adminOperation, $userOperation) {
				switch ($className) {
					case 'OCA\WFE\TestAdminOp':
						return $adminOperation;
					case 'OCA\WFE\TestUserOp':
						return $userOperation;
				}
			});

		$opId1 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\TestAdminOp', 'Test01', [11, 22], 'foo', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId1, $adminScope]);

		$opId2 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\TestUserOp', 'Test02', [33, 22], 'bar', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId2, $userScope]);
		$opId3 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\TestUserOp', 'Test03', [11, 44], 'foobar', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId3, $userScope]);

		$opId4 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\TestAdminOp', 'Test04', [41, 10, 4], 'NoBar', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId4, $userScope]);

		$adminOps = $this->manager->getAllOperations($adminScope);
		$userOps = $this->manager->getAllOperations($userScope);

		$this->assertSame(1, count($adminOps));
		$this->assertTrue(array_key_exists('OCA\WFE\TestAdminOp', $adminOps));
		$this->assertFalse(array_key_exists('OCA\WFE\TestUserOp', $adminOps));

		$this->assertSame(1, count($userOps));
		$this->assertFalse(array_key_exists('OCA\WFE\TestAdminOp', $userOps));
		$this->assertTrue(array_key_exists('OCA\WFE\TestUserOp', $userOps));
		$this->assertSame(2, count($userOps['OCA\WFE\TestUserOp']));
	}

	public function testGetAllUserOperations(): void {
		$entity = File::class;

		$operation = $this->createMock(IOperation::class);
		$operation->method('isAvailableForScope')
			->willReturnMap([
				[IManager::SCOPE_ADMIN, true],
				[IManager::SCOPE_USER, true],
			]);
		$this->container->method('get')
			->willReturn($operation);

		$opId1 = $this->invokePrivate($this->manager, 'insertOperation', ['OCA\WFE\TestOp', 'Test01', [11], 'foo', $entity, []]);
		$this->invokePrivate($this->manager, 'addScope', [$opId1, $this->buildScope()]);
		$opId2 = $this->invokePrivate($this->manager, 'insertOperation', ['OCA\WFE\TestOp', 'Test02', [22], 'bar', $entity, []]);
		$this->invokePrivate($this->manager, 'addScope', [$opId2, $this->buildScope('jackie')]);
		$opId3 = $this->invokePrivate($this->manager, 'insertOperation', ['OCA\WFE\TestOp', 'Test03', [33], 'baz', $entity, []]);
		$this->invokePrivate($this->manager, 'addScope', [$opId3, $this->buildScope('alice')]);

		$ops = $this->manager->getAllUserOperations();

		$this->assertSame(['OCA\WFE\TestOp'], array_keys($ops));
		$actors = array_column($ops['OCA\WFE\TestOp'], 'scope_actor_id');
		sort($actors);
		$this->assertSame(['alice', 'jackie'], $actors);
	}

	public function testGetOperations(): void {
		$adminScope = $this->buildScope();
		$userScope = $this->buildScope('jackie');
		$entity = File::class;

		$opId1 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\TestOp', 'Test01', [11, 22], 'foo', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId1, $adminScope]);
		$opId4 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\OtherTestOp', 'Test04', [5], 'foo', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId4, $adminScope]);

		$opId2 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\TestOp', 'Test02', [33, 22], 'bar', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId2, $userScope]);
		$opId3 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\TestOp', 'Test03', [11, 44], 'foobar', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId3, $userScope]);
		$opId5 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\OtherTestOp', 'Test05', [5], 'foobar', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId5, $userScope]);

		$operation = $this->createMock(IOperation::class);
		$operation->expects($this->any())
			->method('isAvailableForScope')
			->willReturnMap([
				[IManager::SCOPE_ADMIN, true],
				[IManager::SCOPE_USER, true],
			]);

		$this->container->expects($this->any())
			->method('get')
			->willReturnCallback(function ($className) use ($operation) {
				switch ($className) {
					case 'OCA\WFE\TestOp':
						return $operation;
					case 'OCA\WFE\OtherTestOp':
						throw $this->createMock(ContainerExceptionInterface::class);
				}
			});

		$adminOps = $this->manager->getOperations('OCA\WFE\TestOp', $adminScope);
		$userOps = $this->manager->getOperations('OCA\WFE\TestOp', $userScope);

		$this->assertSame(1, count($adminOps));
		array_walk($adminOps, function ($op): void {
			$this->assertTrue($op['class'] === 'OCA\WFE\TestOp');
		});

		$this->assertSame(2, count($userOps));
		array_walk($userOps, function ($op): void {
			$this->assertTrue($op['class'] === 'OCA\WFE\TestOp');
		});
	}

	public function testGetAllConfiguredEvents(): void {
		$adminScope = $this->buildScope();
		$userScope = $this->buildScope('jackie');
		$entity = File::class;

		$opId5 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\OtherTestOp', 'Test04', [], 'foo', $entity, [NodeCreatedEvent::class]]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId5, $userScope]);

		$allOperations = null;

		$cache = $this->createMock(ICache::class);
		$cache
			->method('get')
			->willReturnCallback(function () use (&$allOperations) {
				if ($allOperations) {
					return $allOperations;
				}

				return null;
			});

		$this->cacheFactory->method('createDistributed')->willReturn($cache);
		$allOperations = $this->manager->getAllConfiguredEvents();
		$this->assertCount(1, $allOperations);

		$allOperationsCached = $this->manager->getAllConfiguredEvents();
		$this->assertCount(1, $allOperationsCached);
		$this->assertEquals($allOperationsCached, $allOperations);
	}

	public function testUpdateOperation(): void {
		$adminScope = $this->buildScope();
		$userScope = $this->buildScope('jackie');
		$entity = File::class;

		$cache = $this->createMock(ICache::class);
		$cache->expects($this->exactly(4))
			->method('remove')
			->with('events');
		$this->cacheFactory->method('createDistributed')
			->willReturn($cache);

		$expectedCalls = [
			[IManager::SCOPE_ADMIN],
			[IManager::SCOPE_USER],
		];
		$i = 0;
		$operationMock = $this->createMock(IOperation::class);
		$operationMock->expects($this->any())
			->method('isAvailableForScope')
			->willReturnCallback(function () use (&$expectedCalls, &$i): bool {
				$this->assertLessThanOrEqual(1, $i);
				$this->assertEquals($expectedCalls[$i], func_get_args());
				$i++;
				return true;
			});

		$this->container->expects($this->any())
			->method('get')
			->willReturnCallback(function ($class) use ($operationMock) {
				if (substr($class, -2) === 'Op') {
					return $operationMock;
				} elseif ($class === File::class) {
					return $this->getMockBuilder(File::class)
						->setConstructorArgs([
							$this->l,
							$this->createMock(IURLGenerator::class),
							$this->createMock(IRootFolder::class),
							$this->createMock(IUserSession::class),
							$this->createMock(ISystemTagManager::class),
							$this->createMock(IUserManager::class),
							$this->createMock(UserMountCache::class),
							$this->createMock(IMountManager::class),
						])
						->onlyMethods($this->filterClassMethods(File::class, ['getEvents']))
						->getMock();
				}
				$checkMock = $this->createMock(ICheck::class);
				$checkMock->method('isAvailableForScope')->willReturn(true);
				return $checkMock;
			});

		$opId1 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			[TestAdminOp::class, 'Test01', [11, 22], 'foo', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId1, $adminScope]);

		$opId2 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			[TestUserOp::class, 'Test02', [33, 22], 'bar', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId2, $userScope]);

		$check1 = ['class' => ICheck::class, 'operator' => 'eq', 'value' => 'asdf'];
		$check2 = ['class' => ICheck::class, 'operator' => 'eq', 'value' => 23456];

		$auditEvents = $this->collectAuditEvents();

		/** @noinspection PhpUnhandledExceptionInspection */
		$op = $this->manager->updateOperation($opId1, 'Test01a', [$check1, $check2], 'foohur', $adminScope, $entity, ['\OCP\Files::postDelete']);
		$this->assertSame('Test01a', $op['name']);
		$this->assertSame('foohur', $op['operation']);

		/** @noinspection PhpUnhandledExceptionInspection */
		$op = $this->manager->updateOperation($opId2, 'Test02a', [$check1], 'barfoo', $userScope, $entity, ['\OCP\Files::postDelete']);
		$this->assertSame('Test02a', $op['name']);
		$this->assertSame('barfoo', $op['operation']);

		foreach ([[$adminScope, $opId2], [$userScope, $opId1]] as $run) {
			try {
				/** @noinspection PhpUnhandledExceptionInspection */
				$this->manager->updateOperation($run[1], 'Evil', [$check2], 'hackx0r', $run[0], $entity, []);
				$this->assertTrue(false, 'DomainException not thrown');
			} catch (\DomainException $e) {
				$this->assertTrue(true);
			}
		}

		$this->assertCount(2, $auditEvents);
		$this->assertSame('workflowengine.rule.updated', $auditEvents[0]->getOperation());
		$this->assertSame('Flow rule "%s" with operation "%s" on entity "%s" was updated in the %s scope', $auditEvents[0]->getLogMessage());
		$this->assertSame([
			'ruleId' => $opId1,
			'operationClass' => TestAdminOp::class,
			'entity' => $entity,
			'scopeType' => 'admin',
		], $auditEvents[0]->getParameters());
		$this->assertSame('workflowengine.rule.updated', $auditEvents[1]->getOperation());
		$this->assertSame('Flow rule "%s" with operation "%s" on entity "%s" was updated in the %s scope of user "%s"', $auditEvents[1]->getLogMessage());
		$this->assertSame([
			'ruleId' => $opId2,
			'operationClass' => TestUserOp::class,
			'entity' => $entity,
			'scopeType' => 'user',
			'scopeId' => 'jackie',
		], $auditEvents[1]->getParameters());
	}

	public function testDeleteOperation(): void {
		$adminScope = $this->buildScope();
		$userScope = $this->buildScope('jackie');
		$entity = File::class;

		$cache = $this->createMock(ICache::class);
		$cache->expects($this->exactly(4))
			->method('remove')
			->with('events');
		$this->cacheFactory->method('createDistributed')->willReturn($cache);

		$opId1 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\TestAdminOp', 'Test01', [11, 22], 'foo', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId1, $adminScope]);

		$opId2 = $this->invokePrivate(
			$this->manager,
			'insertOperation',
			['OCA\WFE\TestUserOp', 'Test02', [33, 22], 'bar', $entity, []]
		);
		$this->invokePrivate($this->manager, 'addScope', [$opId2, $userScope]);

		$auditEvents = $this->collectAuditEvents();

		foreach ([[$adminScope, $opId2], [$userScope, $opId1]] as $run) {
			try {
				/** @noinspection PhpUnhandledExceptionInspection */
				$this->manager->deleteOperation($run[1], $run[0]);
				$this->assertTrue(false, 'DomainException not thrown');
			} catch (\Exception $e) {
				$this->assertInstanceOf(\DomainException::class, $e);
			}
		}

		/** @noinspection PhpUnhandledExceptionInspection */
		$this->manager->deleteOperation($opId1, $adminScope);
		/** @noinspection PhpUnhandledExceptionInspection */
		$this->manager->deleteOperation($opId2, $userScope);

		foreach ([$opId1, $opId2] as $opId) {
			try {
				$this->invokePrivate($this->manager, 'getOperation', [$opId]);
				$this->assertTrue(false, 'UnexpectedValueException not thrown');
			} catch (\Exception $e) {
				$this->assertInstanceOf(\UnexpectedValueException::class, $e);
			}
		}

		$this->assertCount(2, $auditEvents);
		$this->assertSame('workflowengine.rule.deleted', $auditEvents[0]->getOperation());
		$this->assertSame('Flow rule "%s" with operation "%s" on entity "%s" was deleted in the %s scope', $auditEvents[0]->getLogMessage());
		$this->assertSame([
			'ruleId' => $opId1,
			'operationClass' => 'OCA\WFE\TestAdminOp',
			'entity' => $entity,
			'scopeType' => 'admin',
		], $auditEvents[0]->getParameters());
		$this->assertSame('workflowengine.rule.deleted', $auditEvents[1]->getOperation());
		$this->assertSame('Flow rule "%s" with operation "%s" on entity "%s" was deleted in the %s scope of user "%s"', $auditEvents[1]->getLogMessage());
		$this->assertSame([
			'ruleId' => $opId2,
			'operationClass' => 'OCA\WFE\TestUserOp',
			'entity' => $entity,
			'scopeType' => 'user',
			'scopeId' => 'jackie',
		], $auditEvents[1]->getParameters());
	}

	public function testAddOperation(): void {
		$userScope = $this->buildScope('jackie');
		$entity = File::class;

		$cache = $this->createMock(ICache::class);
		$this->cacheFactory->method('createDistributed')->willReturn($cache);

		$operationMock = $this->createMock(IOperation::class);
		$operationMock->method('isAvailableForScope')->willReturn(true);
		$eventMock = $this->createMock(IEntityEvent::class);
		$eventMock->method('getEventName')->willReturn('MyEvent');
		$entityMock = $this->createMock(IEntity::class);
		$entityMock->method('getEvents')->willReturn([$eventMock]);
		$checkMock = $this->createMock(ICheck::class);
		$checkMock->method('isAvailableForScope')->willReturn(true);
		$this->container->method('get')
			->willReturnCallback(fn (string $class) => match ($class) {
				TestUserOp::class => $operationMock,
				$entity => $entityMock,
				default => $checkMock,
			});

		$auditEvents = $this->collectAuditEvents();

		$check = ['class' => ICheck::class, 'operator' => 'eq', 'value' => 'asdf'];
		/** @noinspection PhpUnhandledExceptionInspection */
		$op = $this->manager->addOperation(TestUserOp::class, 'Test01', [$check], 'foo', $userScope, $entity, ['MyEvent']);

		$this->assertCount(1, $auditEvents);
		$this->assertSame('workflowengine.rule.created', $auditEvents[0]->getOperation());
		$this->assertSame('Flow rule "%s" with operation "%s" on entity "%s" was created in the %s scope of user "%s"', $auditEvents[0]->getLogMessage());
		$this->assertSame([
			'ruleId' => (int)$op['id'],
			'operationClass' => TestUserOp::class,
			'entity' => $entity,
			'scopeType' => 'user',
			'scopeId' => 'jackie',
		], $auditEvents[0]->getParameters());
	}

	public function testGetEntitiesListBuildInOnly(): void {
		$fileEntityMock = $this->createMock(File::class);

		$this->container->expects($this->once())
			->method('get')
			->with(File::class)
			->willReturn($fileEntityMock);

		$entities = $this->manager->getEntitiesList();

		$this->assertCount(1, $entities);
		$this->assertInstanceOf(IEntity::class, $entities[0]);
	}

	public function testGetEntitiesList(): void {
		$fileEntityMock = $this->createMock(File::class);

		$this->container->expects($this->once())
			->method('get')
			->with(File::class)
			->willReturn($fileEntityMock);

		$extraEntity = $this->createMock(IEntity::class);

		$this->dispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(function (RegisterEntitiesEvent $e) use ($extraEntity): void {
				$this->manager->registerEntity($extraEntity);
			});

		$entities = $this->manager->getEntitiesList();

		$this->assertCount(2, $entities);

		$entityTypeCounts = array_reduce($entities, function (array $carry, IEntity $entity) {
			if ($entity instanceof File) {
				$carry[0]++;
			} elseif ($entity instanceof IEntity) {
				$carry[1]++;
			}
			return $carry;
		}, [0, 0]);

		$this->assertSame(1, $entityTypeCounts[0]);
		$this->assertSame(1, $entityTypeCounts[1]);
	}

	public function testValidateOperationOK(): void {
		$check = [
			'id' => 1,
			'class' => ICheck::class,
			'operator' => 'is',
			'value' => 'barfoo',
			'hash' => 'abc',
		];

		$operationMock = $this->createMock(IOperation::class);
		$entityMock = $this->createMock(IEntity::class);
		$eventEntityMock = $this->createMock(IEntityEvent::class);
		$checkMock = $this->createMock(ICheck::class);
		$scopeMock = $this->createMock(ScopeContext::class);

		$scopeMock->expects($this->any())
			->method('getScope')
			->willReturn(IManager::SCOPE_ADMIN);

		$operationMock->expects($this->once())
			->method('isAvailableForScope')
			->with(IManager::SCOPE_ADMIN)
			->willReturn(true);

		$operationMock->expects($this->once())
			->method('validateOperation')
			->with('test', [$check], 'operationData');

		$entityMock->expects($this->any())
			->method('getEvents')
			->willReturn([$eventEntityMock]);

		$eventEntityMock->expects($this->any())
			->method('getEventName')
			->willReturn('MyEvent');

		$checkMock->expects($this->once())
			->method('isAvailableForScope')
			->with(IManager::SCOPE_ADMIN)
			->willReturn(true);
		$checkMock->expects($this->any())
			->method('supportedEntities')
			->willReturn([IEntity::class]);
		$checkMock->expects($this->atLeastOnce())
			->method('validateCheck');

		$this->container->expects($this->any())
			->method('get')
			->willReturnCallback(function ($className) use ($operationMock, $entityMock, $eventEntityMock, $checkMock) {
				switch ($className) {
					case IOperation::class:
						return $operationMock;
					case IEntity::class:
						return $entityMock;
					case IEntityEvent::class:
						return $eventEntityMock;
					case ICheck::class:
						return $checkMock;
					default:
						return $this->createMock($className);
				}
			});

		$this->manager->validateOperation(IOperation::class, 'test', [$check], 'operationData', $scopeMock, IEntity::class, ['MyEvent']);
	}

	public function testValidateOperationCheckInputLengthError(): void {
		$check = [
			'id' => 1,
			'class' => ICheck::class,
			'operator' => 'is',
			'value' => str_pad('', IManager::MAX_CHECK_VALUE_BYTES + 1, 'FooBar'),
			'hash' => 'abc',
		];

		$operationMock = $this->createMock(IOperation::class);
		$entityMock = $this->createMock(IEntity::class);
		$eventEntityMock = $this->createMock(IEntityEvent::class);
		$checkMock = $this->createMock(ICheck::class);
		$scopeMock = $this->createMock(ScopeContext::class);

		$scopeMock->expects($this->any())
			->method('getScope')
			->willReturn(IManager::SCOPE_ADMIN);

		$operationMock->expects($this->once())
			->method('isAvailableForScope')
			->with(IManager::SCOPE_ADMIN)
			->willReturn(true);

		$operationMock->expects($this->once())
			->method('validateOperation')
			->with('test', [$check], 'operationData');

		$entityMock->expects($this->any())
			->method('getEvents')
			->willReturn([$eventEntityMock]);

		$eventEntityMock->expects($this->any())
			->method('getEventName')
			->willReturn('MyEvent');

		$checkMock->expects($this->any())
			->method('supportedEntities')
			->willReturn([IEntity::class]);
		$checkMock->expects($this->never())
			->method('validateCheck');

		$this->container->expects($this->any())
			->method('get')
			->willReturnCallback(function ($className) use ($operationMock, $entityMock, $eventEntityMock, $checkMock) {
				return match ($className) {
					IOperation::class => $operationMock,
					IEntity::class => $entityMock,
					IEntityEvent::class => $eventEntityMock,
					ICheck::class => $checkMock,
					default => $this->createMock($className),
				};
			});

		try {
			$this->manager->validateOperation(IOperation::class, 'test', [$check], 'operationData', $scopeMock, IEntity::class, ['MyEvent']);
		} catch (\UnexpectedValueException $e) {
			$this->assertSame('The provided check value is too long', $e->getMessage());
		}
	}

	public function testValidateOperationDataLengthError(): void {
		$check = [
			'id' => 1,
			'class' => ICheck::class,
			'operator' => 'is',
			'value' => 'barfoo',
			'hash' => 'abc',
		];
		$operationData = str_pad('', IManager::MAX_OPERATION_VALUE_BYTES + 1, 'FooBar');

		$operationMock = $this->createMock(IOperation::class);
		$entityMock = $this->createMock(IEntity::class);
		$eventEntityMock = $this->createMock(IEntityEvent::class);
		$checkMock = $this->createMock(ICheck::class);
		$scopeMock = $this->createMock(ScopeContext::class);

		$scopeMock->expects($this->any())
			->method('getScope')
			->willReturn(IManager::SCOPE_ADMIN);

		$operationMock->expects($this->never())
			->method('validateOperation');

		$entityMock->expects($this->any())
			->method('getEvents')
			->willReturn([$eventEntityMock]);

		$eventEntityMock->expects($this->any())
			->method('getEventName')
			->willReturn('MyEvent');

		$checkMock->expects($this->any())
			->method('supportedEntities')
			->willReturn([IEntity::class]);
		$checkMock->expects($this->never())
			->method('validateCheck');

		$this->container->expects($this->any())
			->method('get')
			->willReturnCallback(function ($className) use ($operationMock, $entityMock, $eventEntityMock, $checkMock) {
				return match ($className) {
					IOperation::class => $operationMock,
					IEntity::class => $entityMock,
					IEntityEvent::class => $eventEntityMock,
					ICheck::class => $checkMock,
					default => $this->createMock($className),
				};
			});

		try {
			$this->manager->validateOperation(IOperation::class, 'test', [$check], $operationData, $scopeMock, IEntity::class, ['MyEvent']);
		} catch (\UnexpectedValueException $e) {
			$this->assertSame('The provided operation data is too long', $e->getMessage());
		}
	}

	private function prepareContainerForRuntimeOperation(): void {
		$operationMock = $this->createMock(IOperation::class);
		$operationMock->method('isAvailableForScope')->willReturn(true);

		$myEventMock = $this->createMock(IEntityEvent::class);
		$myEventMock->method('getEventName')->willReturn('MyEvent');
		$otherEventMock = $this->createMock(IEntityEvent::class);
		$otherEventMock->method('getEventName')->willReturn('OtherEvent');

		$entityMock = $this->createMock(IEntity::class);
		$entityMock->method('getEvents')->willReturn([$myEventMock, $otherEventMock]);

		$checkMock = $this->createMock(ICheck::class);
		$checkMock->method('isAvailableForScope')->willReturn(true);
		$checkMock->method('supportedEntities')->willReturn([]);

		$this->container->expects($this->any())
			->method('get')
			->willReturnCallback(fn ($class) => match ($class) {
				IOperation::class => $operationMock,
				IEntity::class => $entityMock,
				ICheck::class => $checkMock,
				default => $this->createMock($class),
			});
	}

	public function testAddRuntimeOperationRejectsUnknownApp(): void {
		$this->appManager->method('isEnabledForAnyone')->willReturn(false);
		$this->expectException(\InvalidArgumentException::class);

		$scope = $this->buildScope();
		$check = ['class' => ICheck::class, 'operator' => 'is', 'value' => 'test'];
		$this->manager->addRuntimeOperation('unknownapp', IOperation::class, 'Test', [$check], '', $scope, IEntity::class, ['MyEvent']);
	}

	public function testGetAllConfiguredRuntimeEventsEmpty(): void {
		$this->assertSame([], $this->manager->getAllConfiguredRuntimeEvents());
	}

	public function testGetAllConfiguredRuntimeEvents(): void {
		$this->appManager->method('isEnabledForAnyone')->willReturn(true);
		$this->prepareContainerForRuntimeOperation();

		$scope = $this->buildScope();
		$check = ['class' => ICheck::class, 'operator' => 'is', 'value' => 'test'];

		$this->manager->addRuntimeOperation('testapp', IOperation::class, 'Op1', [$check], '', $scope, IEntity::class, ['MyEvent']);
		$this->manager->addRuntimeOperation('testapp', IOperation::class, 'Op2', [$check], '', $scope, IEntity::class, ['MyEvent', 'OtherEvent']);

		$events = $this->manager->getAllConfiguredRuntimeEvents();

		$this->assertArrayHasKey(IOperation::class, $events);
		$this->assertArrayHasKey(IEntity::class, $events[IOperation::class]);
		$eventNames = $events[IOperation::class][IEntity::class];
		$this->assertContains('MyEvent', $eventNames);
		$this->assertContains('OtherEvent', $eventNames);
		$this->assertCount(2, $eventNames);
	}

	public function testRuntimeOperationScopeIsolation(): void {
		$this->appManager->method('isEnabledForAnyone')->willReturn(true);
		$this->prepareContainerForRuntimeOperation();

		$adminScope = $this->buildScope();
		$userScope = $this->buildScope('alice');
		$check = ['class' => ICheck::class, 'operator' => 'is', 'value' => 'test'];

		$this->manager->addRuntimeOperation('testapp', IOperation::class, 'AdminOp', [$check], '', $adminScope, IEntity::class, ['MyEvent']);
		$this->manager->addRuntimeOperation('testapp', IOperation::class, 'UserOp', [$check], '', $userScope, IEntity::class, ['MyEvent']);

		$adminOps = $this->manager->getRuntimeOperations(IOperation::class, $adminScope);
		$userOps = $this->manager->getRuntimeOperations(IOperation::class, $userScope);
		$this->assertCount(1, $adminOps);
		$this->assertSame('AdminOp', $adminOps[0]->name);
		$this->assertCount(1, $userOps);
		$this->assertSame('UserOp', $userOps[0]->name);

		$scopes = $this->manager->getAllConfiguredScopesForRuntimeOperation(IOperation::class);
		$this->assertCount(2, $scopes);
		$scopeTypes = array_map(fn ($s) => $s->getScope(), array_values($scopes));
		$this->assertContains(IManager::SCOPE_ADMIN, $scopeTypes);
		$this->assertContains(IManager::SCOPE_USER, $scopeTypes);
	}

	public static function dataGetRuntimeChecks(): array {
		return [
			'single operation' => [1],
			'two operations with same check are deduplicated' => [2],
		];
	}

	#[DataProvider(methodName: 'dataGetRuntimeChecks')]
	public function testGetRuntimeChecks(int $opCount): void {
		$this->appManager->method('isEnabledForAnyone')->willReturn(true);
		$this->prepareContainerForRuntimeOperation();

		$scope = $this->buildScope();
		$check = ['class' => ICheck::class, 'operator' => 'is', 'value' => 'testvalue'];

		for ($i = 0; $i < $opCount; $i++) {
			$this->manager->addRuntimeOperation('myapp', IOperation::class, "Op{$i}", [$check], '', $scope, IEntity::class, ['MyEvent']);
		}

		$ops = $this->manager->getRuntimeOperations(IOperation::class, $scope);
		$this->assertCount($opCount, $ops);

		$hash = md5(ICheck::class . '::is::testvalue');
		$resolved = $this->manager->getRuntimeChecks([$hash], 'myapp');
		$this->assertCount(1, $resolved);
		$this->assertArrayHasKey($hash, $resolved);
		$this->assertSame(ICheck::class, $resolved[$hash]['class']);
		$this->assertSame('is', $resolved[$hash]['operator']);
		$this->assertSame('testvalue', $resolved[$hash]['value']);
	}

	public function testGetRuntimeChecksThrowsForUnknownHash(): void {
		$this->expectException(\UnexpectedValueException::class);
		$this->manager->getRuntimeChecks(['unknownhash'], 'myapp');
	}

	public function testValidateOperationScopeNotAvailable(): void {
		$check = [
			'id' => 1,
			'class' => ICheck::class,
			'operator' => 'is',
			'value' => 'barfoo',
		];
		$operationData = str_pad('', IManager::MAX_OPERATION_VALUE_BYTES - 1, 'FooBar');

		$operationMock = $this->createMock(IOperation::class);
		$entityMock = $this->createMock(IEntity::class);
		$eventEntityMock = $this->createMock(IEntityEvent::class);
		$checkMock = $this->createMock(ICheck::class);
		$scopeMock = $this->createMock(ScopeContext::class);

		$scopeMock->expects($this->any())
			->method('getScope')
			->willReturn(IManager::SCOPE_ADMIN);

		$operationMock->expects($this->once())
			->method('isAvailableForScope')
			->with(IManager::SCOPE_ADMIN)
			->willReturn(false);

		$operationMock->expects($this->never())
			->method('validateOperation');

		$entityMock->expects($this->any())
			->method('getEvents')
			->willReturn([$eventEntityMock]);

		$eventEntityMock->expects($this->any())
			->method('getEventName')
			->willReturn('MyEvent');

		$checkMock->expects($this->any())
			->method('supportedEntities')
			->willReturn([IEntity::class]);
		$checkMock->expects($this->never())
			->method('validateCheck');

		$this->container->expects($this->any())
			->method('get')
			->willReturnCallback(function ($className) use ($operationMock, $entityMock, $eventEntityMock, $checkMock) {
				return match ($className) {
					IOperation::class => $operationMock,
					IEntity::class => $entityMock,
					IEntityEvent::class => $eventEntityMock,
					ICheck::class => $checkMock,
					default => $this->createMock($className),
				};
			});

		try {
			$this->manager->validateOperation(IOperation::class, 'test', [$check], $operationData, $scopeMock, IEntity::class, ['MyEvent']);
		} catch (\UnexpectedValueException $e) {
			$this->assertSame('Operation OCP\WorkflowEngine\IOperation is invalid', $e->getMessage());
		}
	}

	public function testValidateOperationCheckNotAvailableForScope(): void {
		$check = ['class' => ICheck::class, 'operator' => 'is', 'value' => 'admin'];

		$operationMock = $this->createMock(IOperation::class);
		$operationMock->method('isAvailableForScope')->willReturn(true);
		$eventMock = $this->createMock(IEntityEvent::class);
		$eventMock->method('getEventName')->willReturn('MyEvent');
		$entityMock = $this->createMock(IEntity::class);
		$entityMock->method('getEvents')->willReturn([$eventMock]);
		$checkMock = $this->createMock(ICheck::class);
		$checkMock->method('isAvailableForScope')->willReturnCallback(fn (int $scope): bool => $scope === IManager::SCOPE_ADMIN);
		$checkMock->expects($this->never())->method('validateCheck');
		$this->container->method('get')
			->willReturnCallback(fn (string $class) => match ($class) {
				IOperation::class => $operationMock,
				IEntity::class => $entityMock,
				ICheck::class => $checkMock,
			});

		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage('Check OCP\WorkflowEngine\ICheck is invalid');
		$this->manager->validateOperation(IOperation::class, 'test', [$check], 'operationData', $this->buildScope('jackie'), IEntity::class, ['MyEvent']);
	}

	private function addOperation(): int {
		$this->prepareContainerForRuntimeOperation();

		return (int)$this->manager->addOperation(IOperation::class, 'Test01', [self::CHECK], 'foo', $this->buildScope(), IEntity::class, ['MyEvent'])['id'];
	}

	private function buildManagerWithFailingBeginTransaction(Exception $exception): Manager {
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')
			->willReturnCallback($this->db->getQueryBuilder(...));
		$connection->method('beginTransaction')
			->willThrowException($exception);
		$connection->expects($this->never())
			->method('rollBack');

		return new Manager(
			$connection,
			$this->container,
			$this->l,
			$this->logger,
			$this->session,
			$this->dispatcher,
			$this->config,
			$this->cacheFactory,
			$this->appManager,
		);
	}

	public function testUpdateOperationBeginTransactionFails(): void {
		$id = $this->addOperation();
		$exception = new Exception('The transaction could not be started');
		$manager = $this->buildManagerWithFailingBeginTransaction($exception);

		$this->expectExceptionObject($exception);
		$manager->updateOperation($id, 'Test02', [self::CHECK], 'foo', $this->buildScope(), IEntity::class, ['MyEvent']);
	}

	public function testDeleteOperationBeginTransactionFails(): void {
		$id = $this->addOperation();
		$exception = new Exception('The transaction could not be started');
		$manager = $this->buildManagerWithFailingBeginTransaction($exception);

		$this->expectExceptionObject($exception);
		$manager->deleteOperation($id, $this->buildScope());
	}
}
