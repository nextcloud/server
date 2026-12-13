<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\AppFramework\ORM;

use OC\AppFramework\ORM\EntityManager;
use OC\DB\Connection;
use OC\DB\SchemaWrapper;
use OCP\AppFramework\ORM\Attribute\Column;
use OCP\AppFramework\ORM\Attribute\Entity;
use OCP\AppFramework\ORM\Attribute\Id;
use OCP\AppFramework\ORM\Attribute\JoinColumn;
use OCP\AppFramework\ORM\Attribute\ManyToOne;
use OCP\AppFramework\ORM\Attribute\OneToOne;
use OCP\AppFramework\ORM\IEntityExpressionBuilder;
use OCP\AppFramework\ORM\Repository;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Schema\ColumnType;
use OCP\IDBConnection;
use OCP\Server;
use Test\TestCase;

#[Entity(name: 'repository_test_test1')]
class NoPrimaryKey {
	#[Column(name: 'id', type: ColumnType::Integer, nullable: true)]
	public ?int $id = null;
}

enum OrderStatus: string {
	case Draft = 'draft';
	case Placed = 'placed';
	case Shipped = 'shipped';
}

enum Priority: int {
	case Low = 1;
	case High = 2;
}

enum NotBacked {
	case Foo;
}

#[Entity(name: 'repository_enum_order')]
final class EnumOrder {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[Column(name: 'status', type: ColumnType::String, length: 32, enumType: OrderStatus::class, default: OrderStatus::Draft)]
	public OrderStatus $status = OrderStatus::Draft;

	#[Column(name: 'priority', type: ColumnType::Integer, enumType: Priority::class)]
	public Priority $priority;

	#[Column(name: 'previous_status', type: ColumnType::String, length: 32, nullable: true, enumType: OrderStatus::class)]
	public ?OrderStatus $previousStatus = null;
}

#[Entity(name: 'repository_enum_unknown_class')]
final class EnumUnknownClass {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[Column(name: 'status', type: ColumnType::String, enumType: 'OCP\AppFramework\ORM\Attribute\ThisClassDoesNotExist')]
	public string $status;
}

#[Entity(name: 'repository_enum_not_backed')]
final class EnumNotBacked {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[Column(name: 'status', type: ColumnType::String, enumType: NotBacked::class)]
	public NotBacked $status;
}

#[Entity(name: 'repository_enum_type_mismatch')]
final class EnumTypeMismatch {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[Column(name: 'status', type: ColumnType::String, enumType: OrderStatus::class)]
	public string $status;
}

#[Entity(name: 'repository_enum_column_mismatch')]
final class EnumColumnTypeMismatch {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	// Priority is int-backed, but the column is declared as a string.
	#[Column(name: 'priority', type: ColumnType::String, enumType: Priority::class)]
	public Priority $priority;
}

#[Entity(name: 'repository_test_test2')]
class PrimaryKey {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Integer, nullable: false)]
	public ?int $id = null;

	#[Column(name: 'name', type: ColumnType::String, nullable: true)]
	public ?string $name = null;

	#[Column(name: 'not_nullable', type: ColumnType::String, nullable: false)]
	public string $notNullable;

	#[Column(name: 'integer_val', type: ColumnType::Integer, nullable: false)]
	public int $integer;

	#[Column(name: 'bigint_val', type: ColumnType::Bigint, nullable: false)]
	public int $bigInt;

	#[Column(name: 'float_val', type: ColumnType::Float, nullable: false)]
	public float $float;

	#[Column(name: 'date_val', type: ColumnType::Datetime, nullable: false)]
	public \DateTime $date;
}

#[Entity(name: 'repository_composite_key')]
final class CompositeKey {
	#[Id]
	#[Column(name: 'tenant_id', type: ColumnType::Bigint)]
	public ?int $tenantId = null;

	#[Id]
	#[Column(name: 'item_id', type: ColumnType::Bigint)]
	public ?int $itemId = null;

	#[Column(name: 'label', type: ColumnType::String, nullable: true)]
	public ?string $label = null;
}

#[Entity(name: 'repository_customer')]
final class Customer {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[OneToOne(targetEntity: Cart::class, mappedBy: 'customer')]
	#[JoinColumn(name: 'cart_id', referencedColumnName: 'id')]
	public ?Cart $cart = null;

	#[Column(name: 'name', type: ColumnType::String, nullable: false)]
	public string $name;
}

#[Entity(name: 'repository_cart')]
final class Cart {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[OneToOne(targetEntity: Customer::class, invertedBy: 'cart')]
	#[JoinColumn(name: 'customer_id', referencedColumnName: 'id')]
	public ?Customer $customer;
}

#[Entity(name: 'repository_invalid_owner')]
final class InvalidOwningOnDelete {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[OneToOne(targetEntity: InvalidMappedByOnDelete::class, invertedBy: 'owner')]
	#[JoinColumn(name: 'invalid_id', referencedColumnName: 'id')]
	public ?InvalidMappedByOnDelete $invalid = null;
}

#[Entity(name: 'repository_invalid_mapped')]
final class InvalidMappedByOnDelete {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[OneToOne(targetEntity: InvalidOwningOnDelete::class, mappedBy: 'invalid')]
	#[JoinColumn(name: 'owner_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
	public ?InvalidOwningOnDelete $owner = null;
}

#[Entity(name: 'repository_typo_owner')]
final class TypoOwning {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[OneToOne(targetEntity: TypoTarget::class, invertedBy: 'owner')]
	#[JoinColumn(name: 'target_id', referencedColumnName: 'id')]
	public ?TypoTarget $target = null;
}

#[Entity(name: 'repository_typo_target')]
final class TypoTarget {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[OneToOne(targetEntity: TypoOwning::class, mappedBy: 'ownerTypo')]
	#[JoinColumn(name: 'owner_id', referencedColumnName: 'id')]
	public ?TypoOwning $owner = null;
}

#[Entity(name: 'repository_casc_parent')]
final class CascadeParent {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[Column(name: 'name', type: ColumnType::String, nullable: true)]
	public ?string $name = null;

	#[OneToOne(targetEntity: CascadeChild::class, mappedBy: 'parent')]
	#[JoinColumn(name: 'child_id', referencedColumnName: 'id')]
	public ?CascadeChild $child = null;
}

#[Entity(name: 'repository_casc_child')]
final class CascadeChild {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[OneToOne(targetEntity: CascadeParent::class, invertedBy: 'child')]
	#[JoinColumn(name: 'parent_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
	public ?CascadeParent $parent = null;
}

#[Entity(name: 'repository_merchant')]
final class Merchant {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[Column(name: 'name', type: ColumnType::String, nullable: true)]
	public ?string $name = null;
}

#[Entity(name: 'repository_order')]
final class Order {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[ManyToOne(targetEntity: Merchant::class)]
	#[JoinColumn(name: 'merchant_id', referencedColumnName: 'id', nullable: true)]
	public ?Merchant $merchant = null;
}

/**
 * Exposes the query builders of Repository to the tests.
 *
 * @extends Repository<Order>
 */
final class OrderRepository extends Repository {
	public const string entityClass = Order::class;

	/**
	 * @param \Closure(IEntityExpressionBuilder): list<string> $predicates
	 * @return list<Order>
	 */
	public function findWhere(\Closure $predicates): array {
		$qb = $this->getSelectQueryBuilder();
		return $qb->where(...$predicates($qb->expr()))->getArrayResult();
	}

	/**
	 * @param \Closure(IEntityExpressionBuilder): list<string> $predicates
	 */
	public function deleteWhere(\Closure $predicates): int {
		$qb = $this->getDeleteStatementBuilder();
		return $qb->where(...$predicates($qb->expr()))->executeStatement();
	}
}

#[Entity(name: 'repository_binary')]
final class BinaryValue {
	#[Id]
	#[Column(name: 'id', type: ColumnType::Bigint)]
	public ?int $id = null;

	#[Column(name: 'value', type: ColumnType::Binary, length: 64)]
	public string $value;
}

#[\PHPUnit\Framework\Attributes\Group('DB')]
class RepositoryTest extends TestCase {
	/** @var list<class-string> */
	public static array $entitiesClasses = [
		NoPrimaryKey::class,
		PrimaryKey::class,
		CompositeKey::class,
		Customer::class,
		Cart::class,
		CascadeParent::class,
		CascadeChild::class,
		Merchant::class,
		Order::class,
		EnumOrder::class,
		BinaryValue::class,
	];

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$schema = new SchemaWrapper(Server::get(Connection::class));
		$entityManager = Server::get(EntityManager::class);
		foreach (static::$entitiesClasses as $entityClass) {
			try {
				$entityManager->createTable($entityClass, $schema);
			} catch (\RuntimeException) {
				self::assertEquals(NoPrimaryKey::class, $entityClass);
			}
		}
		Server::get(Connection::class)->migrateToSchema($schema->getWrappedSchema());
	}

	public static function tearDownAfterClass(): void {
		$entityManager = Server::get(EntityManager::class);
		foreach (array_reverse(static::$entitiesClasses) as $entityClass) {
			try {
				$entityManager->dropTable($entityClass);
			} catch (\RuntimeException) {
				self::assertEquals(NoPrimaryKey::class, $entityClass);
			}
		}
		parent::tearDownAfterClass();
	}

	/**
	 * @template T of object
	 * @param class-string<T> $entityClass
	 * @return Repository<T>
	 */
	private function getRepository(string $entityClass): Repository {
		return Server::get(EntityManager::class)->getRepository($entityClass);
	}

	public function testMissingPrimaryKey(): void {
		$this->expectException(\RuntimeException::class);

		$repo = $this->getRepository(NoPrimaryKey::class);
		$_ = $repo->getTableName();
	}

	public function testPrimaryKey(): void {
		$repo = $this->getRepository(PrimaryKey::class);
		$this->assertEquals('repository_test_test2', $repo->getTableName());
		$entity = new PrimaryKey();
		$entity->name = null;
		$entity->notNullable = 'ab';
		$entity->integer = 5;
		$entity->bigInt = 5;
		$entity->float = 3.0;
		$entity->date = new \DateTime('now');

		$repo->insert($entity);
		$this->assertNotNull($entity->id);

		// Confirm only one entry in the DB
		$entities = iterator_to_array($repo->yieldAll());
		$this->assertCount(1, $entities);
		$savedEntity = $entities[0];
		$this->assertEquals($entity->name, $savedEntity->name);
		$this->assertEquals($entity->notNullable, $savedEntity->notNullable);
		$this->assertEquals($entity->integer, $savedEntity->integer);
		$this->assertEquals($entity->bigInt, $savedEntity->bigInt);
		$this->assertEquals($entity->float, $savedEntity->float);
		$this->assertEquals($entity->date->getTimestamp(), $savedEntity->date->getTimestamp());

		// Search by primary key
		$savedEntity = $repo->findOneBy(['id' => $entity->id]);
		$this->assertEquals($entity->name, $savedEntity->name);
		$this->assertEquals($entity->notNullable, $savedEntity->notNullable);
		$this->assertEquals($entity->integer, $savedEntity->integer);
		$this->assertEquals($entity->bigInt, $savedEntity->bigInt);
		$this->assertEquals($entity->float, $savedEntity->float);
		$this->assertEquals($entity->date->getTimestamp(), $savedEntity->date->getTimestamp());

		// Search by null
		$savedEntity = $repo->findOneBy(['name' => $entity->name]);
		$this->assertEquals($entity->name, $savedEntity->name);
		$this->assertEquals($entity->notNullable, $savedEntity->notNullable);
		$this->assertEquals($entity->integer, $savedEntity->integer);
		$this->assertEquals($entity->bigInt, $savedEntity->bigInt);
		$this->assertEquals($entity->float, $savedEntity->float);
		$this->assertEquals($entity->date->getTimestamp(), $savedEntity->date->getTimestamp());

		// Search by other fields
		$savedEntity = $repo->findOneBy([
			'notNullable' => $entity->notNullable,
			'integer' => $entity->integer,
			'bigInt' => $entity->bigInt,
		]);
		/** @psalm-assert PrimaryKey $savedEntity */
		$this->assertEquals($entity->name, $savedEntity->name);
		$this->assertEquals($entity->notNullable, $savedEntity->notNullable);
		$this->assertEquals($entity->integer, $savedEntity->integer);
		$this->assertEquals($entity->bigInt, $savedEntity->bigInt);
		$this->assertEquals($entity->float, $savedEntity->float);
		$this->assertEquals($entity->date->getTimestamp(), $savedEntity->date->getTimestamp());

		// update
		$entity->name = 'not null anymore';
		$repo->update($entity);

		$savedEntity = $repo->findOneBy(['id' => $entity->id]);
		$this->assertEquals($entity->name, $savedEntity->name);

		// delete
		$repo->delete($savedEntity);
	}

	public function testDeleteBy(): void {
		$repo = $this->getRepository(PrimaryKey::class);

		$entity = new PrimaryKey();
		$entity->name = null;
		$entity->notNullable = 'ab';
		$entity->integer = 5;
		$entity->bigInt = 5;
		$entity->float = 3.0;
		$entity->date = new \DateTime('now');

		$repo->insert($entity);
		$this->assertNotNull($entity->id);

		// Confirm only one entry in the DB
		$entities = iterator_to_array($repo->yieldAll());
		$this->assertCount(1, $entities);

		$repo->deleteBy(['id' => $entity->id]);

		$entities = iterator_to_array($repo->yieldAll());
		$this->assertCount(0, $entities);
	}

	public function testFindByAfterId(): void {
		$repo = $this->getRepository(PrimaryKey::class);

		$entities = [];
		for ($i = 0; $i < 5; $i++) {
			$entity = new PrimaryKey();
			$entity->name = 'entry' . $i;
			$entity->notNullable = 'testFindByAfterId';
			$entity->integer = $i;
			$entity->bigInt = $i;
			$entity->float = 1.0;
			$entity->date = new \DateTime('now');
			$repo->insert($entity);
			$entities[] = $entity;
		}

		// Walk through every page, seeking from the last id of the previous one, until a page
		// comes back smaller than the requested limit.
		$seenIds = [];
		$lastId = null;
		do {
			$page = iterator_to_array($repo->findByAfterId(['notNullable' => 'testFindByAfterId'], $lastId, 2));
			foreach ($page as $entity) {
				$seenIds[] = $entity->id;
				$lastId = $entity->id;
			}
		} while (count($page) === 2);

		$this->assertEquals(array_map(static fn (PrimaryKey $entity): ?int => $entity->id, $entities), $seenIds);

		foreach ($entities as $entity) {
			$repo->delete($entity);
		}
	}

	public function testFindByAfterIdWithCompositePrimaryKeyThrows(): void {
		$repo = $this->getRepository(CompositeKey::class);

		$this->expectException(\LogicException::class);
		iterator_to_array($repo->findByAfterId([], null, 10));
	}

	public function testFindByBeforeId(): void {
		$repo = $this->getRepository(PrimaryKey::class);

		$entities = [];
		for ($i = 0; $i < 5; $i++) {
			$entity = new PrimaryKey();
			$entity->name = 'entry' . $i;
			$entity->notNullable = 'testFindByBeforeId';
			$entity->integer = $i;
			$entity->bigInt = $i;
			$entity->float = 1.0;
			$entity->date = new \DateTime('now');
			$repo->insert($entity);
			$entities[] = $entity;
		}

		// Walk through every page, seeking from the last id of the previous one, until a page
		// comes back smaller than the requested limit.
		$seenIds = [];
		$lastId = null;
		do {
			$page = iterator_to_array($repo->findByBeforeId(['notNullable' => 'testFindByBeforeId'], $lastId, 2));
			foreach ($page as $entity) {
				$seenIds[] = $entity->id;
				$lastId = $entity->id;
			}
		} while (count($page) === 2);

		$this->assertEquals(array_reverse(array_map(static fn (PrimaryKey $entity): ?int => $entity->id, $entities)), $seenIds);

		foreach ($entities as $entity) {
			$repo->delete($entity);
		}
	}

	public function testFindByBeforeIdWithCompositePrimaryKeyThrows(): void {
		$repo = $this->getRepository(CompositeKey::class);

		$this->expectException(\LogicException::class);
		iterator_to_array($repo->findByBeforeId([], null, 10));
	}

	public function testCompositePrimaryKey(): void {
		$repo = $this->getRepository(CompositeKey::class);
		$this->assertEquals('repository_composite_key', $repo->getTableName());

		$entity = new CompositeKey();
		$entity->tenantId = 1;
		$entity->itemId = 42;
		$entity->label = 'first';
		$repo->insert($entity);

		// A second entity sharing the tenantId but not the itemId is a distinct row.
		$other = new CompositeKey();
		$other->tenantId = 1;
		$other->itemId = 43;
		$other->label = 'second';
		$repo->insert($other);

		$savedEntity = $repo->findOneBy(['tenantId' => 1, 'itemId' => 42]);
		$this->assertEquals('first', $savedEntity->label);

		$savedOther = $repo->findOneBy(['tenantId' => 1, 'itemId' => 43]);
		$this->assertEquals('second', $savedOther->label);

		// update
		$entity->label = 'updated';
		$repo->update($entity);

		$savedEntity = $repo->findOneBy(['tenantId' => 1, 'itemId' => 42]);
		$this->assertEquals('updated', $savedEntity->label);
		// The other row with the same tenantId is untouched.
		$savedOther = $repo->findOneBy(['tenantId' => 1, 'itemId' => 43]);
		$this->assertEquals('second', $savedOther->label);

		// delete
		$repo->delete($entity);
		$this->assertCount(0, iterator_to_array($repo->findBy(['tenantId' => 1, 'itemId' => 42])));
		$this->assertCount(1, iterator_to_array($repo->findBy(['tenantId' => 1, 'itemId' => 43])));

		$repo->delete($savedOther);
	}

	public function testCompositePrimaryKeyMissingPartOnInsertThrows(): void {
		$repo = $this->getRepository(CompositeKey::class);

		$entity = new CompositeKey();
		$entity->tenantId = 2;
		// itemId intentionally left unset: composite keys can't rely on DB autoincrement.
		$entity->label = 'incomplete';

		$this->expectException(\LogicException::class);
		$this->expectExceptionMessage('is part of a composite primary key and must be set before insert()');

		$repo->insert($entity);
	}

	public function testCompositePrimaryKeyMissingPartOnUpdateThrows(): void {
		$repo = $this->getRepository(CompositeKey::class);

		$entity = new CompositeKey();
		$entity->tenantId = 3;
		$entity->itemId = 1;
		$entity->label = 'x';
		$repo->insert($entity);

		$entity->itemId = null;

		$this->expectException(\LogicException::class);
		$this->expectExceptionMessage('Trying to update an entity with no primary key set.');

		try {
			$repo->update($entity);
		} finally {
			$entity->itemId = 1;
			$repo->delete($entity);
		}
	}

	public function testOneToOne(): void {
		$cartRepo = $this->getRepository(Cart::class);
		$customerRepo = $this->getRepository(Customer::class);

		$customer = new Customer();
		$customer->name = 'foo';
		$customerRepo->insert($customer);
		$this->assertNotNull($customer->id);

		$savedCustomer = $customerRepo->findOneBy(['id' => $customer->id]);
		$this->assertNull($savedCustomer->cart);

		$cart = new Cart();
		$cart->customer = $customer;
		$cartRepo->insert($cart);
		$this->assertNotNull($cart->id);

		// Owning side: reading the cart back resolves the customer relation
		$savedCart = $cartRepo->findOneBy(['id' => $cart->id]);
		$this->assertNotNull($savedCart->customer);
		$this->assertEquals($customer->id, $savedCart->customer->id);
		$this->assertEquals($customer->name, $savedCart->customer->name);

		// Inverse side: reading the customer back resolves the cart relation
		$savedCustomer = $customerRepo->findOneBy(['id' => $customer->id]);
		$this->assertNotNull($savedCustomer->cart);
		$this->assertEquals($cart->id, $savedCustomer->cart->id);
	}

	public function testInsertOnMappedBySideThrows(): void {
		$customerRepo = $this->getRepository(Customer::class);

		$cart = new Cart();
		$cart->customer = null;

		$customer = new Customer();
		$customer->name = 'foo';
		$customer->cart = $cart;

		$this->expectException(\LogicException::class);
		$this->expectExceptionMessage('is the mappedBy (inverse) side of a OneToOne relation');

		$customerRepo->insert($customer);
	}

	public function testOneToOneUniqueConstraint(): void {
		$cartRepo = $this->getRepository(Cart::class);
		$customerRepo = $this->getRepository(Customer::class);

		$customer = new Customer();
		$customer->name = 'shared';
		$customerRepo->insert($customer);

		$cart1 = new Cart();
		$cart1->customer = $customer;
		$cartRepo->insert($cart1);

		$cart2 = new Cart();
		$cart2->customer = $customer;

		try {
			$cartRepo->insert($cart2);
			$this->fail('Expected inserting a second Cart for the same Customer to violate the unique constraint.');
		} catch (\OCP\DB\Exception $e) {
			$this->assertEquals(\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION, $e->getReason());
		}
	}

	public function testOneToOneNullRelation(): void {
		$customerRepo = $this->getRepository(Customer::class);

		$customer = new Customer();
		$customer->name = 'no cart yet';
		$customerRepo->insert($customer);

		$savedCustomer = $customerRepo->findOneBy(['id' => $customer->id]);
		$this->assertNull($savedCustomer->cart);
	}

	public function testMappedByOnDeleteThrows(): void {
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('sets JoinColumn::$onDelete on the mappedBy (inverse) side');

		Server::get(EntityManager::class)->getEntityInfo(InvalidMappedByOnDelete::class);
	}

	public function testTypoInMappedByThrows(): void {
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('has no property named \'ownerTypo\'');

		Server::get(EntityManager::class)->getEntityInfo(TypoTarget::class);
	}

	public function testDeleteWithDanglingMappedByThrows(): void {
		$cartRepo = $this->getRepository(Cart::class);
		$customerRepo = $this->getRepository(Customer::class);

		$customer = new Customer();
		$customer->name = 'has a cart';
		$customerRepo->insert($customer);

		$cart = new Cart();
		$cart->customer = $customer;
		$cartRepo->insert($cart);

		$this->expectException(\LogicException::class);
		$this->expectExceptionMessage('still references it');

		$customerRepo->delete($customer);
	}

	public function testDeleteCascadesWhenConfigured(): void {
		$parentRepo = $this->getRepository(CascadeParent::class);
		$childRepo = $this->getRepository(CascadeChild::class);

		$parent = new CascadeParent();
		$parentRepo->insert($parent);

		$child = new CascadeChild();
		$child->parent = $parent;
		$childRepo->insert($child);

		$parentRepo->delete($parent);

		$entities = iterator_to_array($childRepo->yieldAll());
		$this->assertCount(0, $entities);
	}

	public function testManyToOne(): void {
		$merchantRepo = $this->getRepository(Merchant::class);
		$orderRepo = $this->getRepository(Order::class);

		$merchant = new Merchant();
		$merchant->name = 'Acme';
		$merchantRepo->insert($merchant);

		$order1 = new Order();
		$order1->merchant = $merchant;
		$orderRepo->insert($order1);

		// Unlike OneToOne, a second Order for the same Merchant must be allowed.
		$order2 = new Order();
		$order2->merchant = $merchant;
		$orderRepo->insert($order2);

		$savedOrder1 = $orderRepo->findOneBy(['id' => $order1->id]);
		$this->assertNotNull($savedOrder1->merchant);
		$this->assertEquals($merchant->id, $savedOrder1->merchant->id);
		$this->assertEquals($merchant->name, $savedOrder1->merchant->name);

		$savedOrder2 = $orderRepo->findOneBy(['id' => $order2->id]);
		$this->assertEquals($merchant->id, $savedOrder2->merchant->id);
	}

	public function testManyToOneNullRelation(): void {
		$orderRepo = $this->getRepository(Order::class);

		$order = new Order();
		$orderRepo->insert($order);

		$savedOrder = $orderRepo->findOneBy(['id' => $order->id]);
		$this->assertNull($savedOrder->merchant);
	}

	private function normalizeSql(string $sql): string {
		return str_replace(['`', '"'], '', $sql);
	}

	public function testOwningSideGeneratesLeftJoin(): void {
		$cartRepo = $this->getRepository(Cart::class);

		/** @var array{0: IQueryBuilder, 1: array} $result */
		$result = self::invokePrivate($cartRepo, 'getJoinedSelectQueryBuilder', [['id' => 1], []]);
		[$qb, $relations] = $result;

		$this->assertCount(1, $relations);
		$this->assertEquals(
			'SELECT e.id AS e_id, r0.id AS r0_id, r0.name AS r0_name '
				. 'FROM *PREFIX*repository_cart e '
				. 'LEFT JOIN *PREFIX*repository_customer r0 ON e.customer_id = r0.id '
				. 'WHERE e.id = :dcValue1',
			$this->normalizeSql($qb->getSQL()),
		);
	}

	public function testManyToOneGeneratesLeftJoin(): void {
		$orderRepo = $this->getRepository(Order::class);

		/** @var array{0: IQueryBuilder, 1: array} $result */
		$result = self::invokePrivate($orderRepo, 'getJoinedSelectQueryBuilder', [['id' => 1], []]);
		[$qb, $relations] = $result;

		$this->assertCount(1, $relations);
		$this->assertEquals(
			'SELECT e.id AS e_id, r0.id AS r0_id, r0.name AS r0_name '
				. 'FROM *PREFIX*repository_order e '
				. 'LEFT JOIN *PREFIX*repository_merchant r0 ON e.merchant_id = r0.id '
				. 'WHERE e.id = :dcValue1',
			$this->normalizeSql($qb->getSQL()),
		);
	}

	public function testInverseSideGeneratesLeftJoin(): void {
		$customerRepo = $this->getRepository(Customer::class);

		/** @var array{0: IQueryBuilder, 1: array} $result */
		$result = self::invokePrivate($customerRepo, 'getJoinedSelectQueryBuilder', [['id' => 1], []]);
		[$qb, $relations] = $result;

		$this->assertCount(1, $relations);
		$this->assertEquals(
			'SELECT e.id AS e_id, e.name AS e_name, r0.id AS r0_id '
				. 'FROM *PREFIX*repository_customer e '
				. 'LEFT JOIN *PREFIX*repository_cart r0 ON r0.customer_id = e.id '
				. 'WHERE e.id = :dcValue1',
			$this->normalizeSql($qb->getSQL()),
		);
	}

	public function testEntityWithoutRelationsGeneratesNoJoin(): void {
		$repo = $this->getRepository(PrimaryKey::class);

		/** @var array{0: IQueryBuilder, 1: array} $result */
		$result = self::invokePrivate($repo, 'getJoinedSelectQueryBuilder', [['id' => 1], []]);
		[$qb, $relations] = $result;

		$this->assertCount(0, $relations);
		$this->assertEquals(
			'SELECT e.id AS e_id, e.name AS e_name, e.not_nullable AS e_not_nullable, '
				. 'e.integer_val AS e_integer_val, e.bigint_val AS e_bigint_val, '
				. 'e.float_val AS e_float_val, e.date_val AS e_date_val '
				. 'FROM *PREFIX*repository_test_test2 e '
				. 'WHERE e.id = :dcValue1',
			$this->normalizeSql($qb->getSQL()),
		);
	}

	public function testEnumColumnRoundTrip(): void {
		$repo = $this->getRepository(EnumOrder::class);

		$order = new EnumOrder();
		$order->status = OrderStatus::Placed;
		$order->priority = Priority::High;
		$repo->insert($order);
		$this->assertNotNull($order->id);

		$saved = $repo->findOneBy(['id' => $order->id]);
		$this->assertSame(OrderStatus::Placed, $saved->status);
		$this->assertSame(Priority::High, $saved->priority);
		$this->assertNull($saved->previousStatus);

		$repo->delete($saved);
	}

	public function testEnumColumnDefault(): void {
		$repo = $this->getRepository(EnumOrder::class);

		$order = new EnumOrder();
		$order->priority = Priority::Low;
		$this->assertSame(OrderStatus::Draft, $order->status);

		$repo->insert($order);
		$saved = $repo->findOneBy(['id' => $order->id]);
		$this->assertSame(OrderStatus::Draft, $saved->status);

		$repo->delete($saved);
	}

	public function testEnumColumnUpdate(): void {
		$repo = $this->getRepository(EnumOrder::class);

		$order = new EnumOrder();
		$order->status = OrderStatus::Draft;
		$order->priority = Priority::Low;
		$repo->insert($order);

		$order->previousStatus = $order->status;
		$order->status = OrderStatus::Shipped;
		$repo->update($order);

		$saved = $repo->findOneBy(['id' => $order->id]);
		$this->assertSame(OrderStatus::Shipped, $saved->status);
		$this->assertSame(OrderStatus::Draft, $saved->previousStatus);

		$repo->delete($saved);
	}

	public function testFindByEnumCriteria(): void {
		$repo = $this->getRepository(EnumOrder::class);

		$placed = new EnumOrder();
		$placed->status = OrderStatus::Placed;
		$placed->priority = Priority::High;
		$repo->insert($placed);

		$shipped = new EnumOrder();
		$shipped->status = OrderStatus::Shipped;
		$shipped->priority = Priority::Low;
		$repo->insert($shipped);

		$found = $repo->findOneBy(['status' => OrderStatus::Placed]);
		$this->assertSame($placed->id, $found->id);

		// IN (...) form with a list of enum cases
		$both = iterator_to_array($repo->findBy(['status' => [OrderStatus::Placed, OrderStatus::Shipped]]));
		$this->assertCount(2, $both);

		$repo->delete($placed);
		$repo->delete($shipped);
	}

	public function testDeleteByEnumCriteria(): void {
		$repo = $this->getRepository(EnumOrder::class);

		$order = new EnumOrder();
		$order->status = OrderStatus::Draft;
		$order->priority = Priority::Low;
		$repo->insert($order);

		$repo->deleteBy(['status' => OrderStatus::Draft]);

		$this->assertCount(0, iterator_to_array($repo->findBy(['id' => $order->id])));
	}

	public function testEnumTypeMustExist(): void {
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('that class is not an enum');

		Server::get(EntityManager::class)->getEntityInfo(EnumUnknownClass::class);
	}

	public function testEnumTypeMustBeBacked(): void {
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('that enum is not backed');

		Server::get(EntityManager::class)->getEntityInfo(EnumNotBacked::class);
	}

	public function testEnumTypeMustMatchPropertyType(): void {
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('the property is typed as string instead');

		Server::get(EntityManager::class)->getEntityInfo(EnumTypeMismatch::class);
	}

	public function testEnumBackingTypeMustMatchColumnType(): void {
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage("cannot hold a(n) int-backed enum's value");

		Server::get(EntityManager::class)->getEntityInfo(EnumColumnTypeMismatch::class);
	}

	public function testBinaryColumnRoundTrip(): void {
		$repo = $this->getRepository(BinaryValue::class);

		// Raw hash bytes are not valid UTF-8
		$binaryValue = new BinaryValue();
		$binaryValue->value = hash('sha512', 'round-trip', true);
		$repo->insert($binaryValue);
		$this->assertNotNull($binaryValue->id);

		$saved = $repo->findOneBy(['id' => $binaryValue->id]);
		$this->assertSame($binaryValue->value, $saved->value);

		$repo->delete($saved);
	}

	public function testFindByBinaryCriteria(): void {
		$repo = $this->getRepository(BinaryValue::class);

		$first = new BinaryValue();
		$first->value = hash('sha512', 'first', true);
		$repo->insert($first);

		$second = new BinaryValue();
		$second->value = hash('sha512', 'second', true);
		$repo->insert($second);

		$found = $repo->findOneBy(['value' => $first->value]);
		$this->assertSame($first->id, $found->id);

		$repo->delete($first);
		$repo->delete($second);
	}

	public function testDeleteByBinaryCriteria(): void {
		$repo = $this->getRepository(BinaryValue::class);

		$binaryValue = new BinaryValue();
		$binaryValue->value = hash('sha512', 'delete-by', true);
		$repo->insert($binaryValue);

		$repo->deleteBy(['value' => $binaryValue->value]);

		$this->assertCount(0, iterator_to_array($repo->findBy(['id' => $binaryValue->id])));
	}

	/**
	 * @return list<Order>
	 */
	private function createOrders(int $count): array {
		$orderRepo = $this->getRepository(Order::class);
		$orders = [];
		for ($i = 0; $i < $count; $i++) {
			$order = new Order();
			$orderRepo->insert($order);
			$orders[] = $order;
		}
		return $orders;
	}

	public function testSelectQueryBuilder(): void {
		$orders = $this->createOrders(3);
		$orderRepo = new OrderRepository(Server::get(IDBConnection::class), Server::get(EntityManager::class));

		$found = $orderRepo->findWhere(fn (IEntityExpressionBuilder $expr) => [
			$expr->gt('id', $orders[0]->id),
			$expr->lte('id', $orders[1]->id),
		]);
		$this->assertCount(1, $found);
		$this->assertEquals($orders[1]->id, $found[0]->id);
	}

	public function testDeleteStatementBuilder(): void {
		$orders = $this->createOrders(3);
		$orderRepo = new OrderRepository(Server::get(IDBConnection::class), Server::get(EntityManager::class));

		$this->assertEquals(2, $orderRepo->deleteWhere(fn (IEntityExpressionBuilder $expr) => [
			$expr->in('id', [$orders[0]->id, $orders[2]->id]),
		]));

		$remaining = iterator_to_array($orderRepo->findBy(['id' => [$orders[0]->id, $orders[1]->id, $orders[2]->id]]), false);
		$this->assertCount(1, $remaining);
		$this->assertEquals($orders[1]->id, $remaining[0]->id);
	}

	/**
	 * @return array{0: Merchant, 1: Merchant, 2: list<Order>}
	 */
	private function createMerchantsWithOrders(): array {
		$merchantRepo = $this->getRepository(Merchant::class);
		$orderRepo = $this->getRepository(Order::class);

		$merchant1 = new Merchant();
		$merchant1->name = 'first';
		$merchantRepo->insert($merchant1);
		$merchant2 = new Merchant();
		$merchant2->name = 'second';
		$merchantRepo->insert($merchant2);

		$orders = [];
		foreach ([$merchant1, $merchant1, $merchant2, null] as $merchant) {
			$order = new Order();
			$order->merchant = $merchant;
			$orderRepo->insert($order);
			$orders[] = $order;
		}

		return [$merchant1, $merchant2, $orders];
	}

	/**
	 * @param iterable<Order> $orders
	 * @return list<int|null>
	 */
	private function getIds(iterable $orders): array {
		$ids = [];
		foreach ($orders as $order) {
			$ids[] = $order->id;
		}
		sort($ids);
		return $ids;
	}

	public function testFindByManyToOneRelation(): void {
		[$merchant1, $merchant2, $orders] = $this->createMerchantsWithOrders();
		$orderRepo = $this->getRepository(Order::class);
		$orderIds = $this->getIds($orders);

		// by related entity
		$found = iterator_to_array($orderRepo->findBy(['merchant' => $merchant1]), false);
		$this->assertEquals([$orders[0]->id, $orders[1]->id], $this->getIds($found));
		foreach ($found as $order) {
			$this->assertEquals($merchant1->name, $order->merchant?->name);
		}

		// by primary key of the related entity
		$this->assertEquals([$orders[2]->id], $this->getIds($orderRepo->findBy(['merchant' => $merchant2->id])));

		// by a list of related entities and primary keys
		$this->assertEquals(
			[$orders[0]->id, $orders[1]->id, $orders[2]->id],
			$this->getIds($orderRepo->findBy(['merchant' => [$merchant1, $merchant2->id]])),
		);

		// by missing relation
		$this->assertEquals([$orders[3]->id], $this->getIds($orderRepo->findBy(['merchant' => null, 'id' => $orderIds])));

		// combined with other criteria
		$this->assertEquals($orders[1]->id, $orderRepo->findOneBy(['merchant' => $merchant1, 'id' => $orders[1]->id])->id);
		$this->assertEquals([$orders[1]->id], $this->getIds($orderRepo->findByAfterId(['merchant' => $merchant1], $orders[0]->id, 10)));
		$this->assertEquals([$orders[0]->id], $this->getIds($orderRepo->findByBeforeId(['merchant' => $merchant1], $orders[1]->id, 10)));
	}

	public function testDeleteByManyToOneRelation(): void {
		[$merchant1, $merchant2, $orders] = $this->createMerchantsWithOrders();
		$orderRepo = $this->getRepository(Order::class);

		$this->assertEquals(2, $orderRepo->deleteBy(['merchant' => $merchant1]));
		$this->assertEquals(
			[$orders[2]->id, $orders[3]->id],
			$this->getIds($orderRepo->findBy(['id' => $this->getIds($orders)])),
		);

		$this->assertEquals(1, $orderRepo->deleteBy(['merchant' => [$merchant2->id]]));
	}

	public function testSelectQueryBuilderWithManyToOneRelation(): void {
		[$merchant1, $merchant2, $orders] = $this->createMerchantsWithOrders();
		$orderIds = $this->getIds($orders);
		$orderRepo = new OrderRepository(Server::get(IDBConnection::class), Server::get(EntityManager::class));

		$found = $orderRepo->findWhere(fn (IEntityExpressionBuilder $expr) => [$expr->eq('merchant', $merchant1)]);
		$this->assertEquals([$orders[0]->id, $orders[1]->id], $this->getIds($found));
		$this->assertEquals($merchant1->name, $found[0]->merchant?->name);

		$this->assertEquals(
			[$orders[0]->id, $orders[1]->id, $orders[2]->id],
			$this->getIds($orderRepo->findWhere(fn (IEntityExpressionBuilder $expr) => [$expr->in('merchant', [$merchant1, $merchant2->id])])),
		);
		$this->assertEquals(
			[$orders[2]->id],
			$this->getIds($orderRepo->findWhere(fn (IEntityExpressionBuilder $expr) => [$expr->neq('merchant', $merchant1), $expr->in('id', $orderIds)])),
		);
		$this->assertEquals(
			[$orders[3]->id],
			$this->getIds($orderRepo->findWhere(fn (IEntityExpressionBuilder $expr) => [$expr->isNull('merchant'), $expr->in('id', $orderIds)])),
		);
	}

	public function testDeleteStatementBuilderWithManyToOneRelation(): void {
		[$merchant1, , $orders] = $this->createMerchantsWithOrders();
		$orderIds = $this->getIds($orders);
		$orderRepo = new OrderRepository(Server::get(IDBConnection::class), Server::get(EntityManager::class));

		$this->assertEquals(1, $orderRepo->deleteWhere(fn (IEntityExpressionBuilder $expr) => [$expr->notIn('merchant', [$merchant1]), $expr->in('id', $orderIds)]));
		$this->assertEquals(
			[$orders[0]->id, $orders[1]->id, $orders[3]->id],
			$this->getIds($orderRepo->findBy(['id' => $orderIds])),
		);

		$this->assertEquals(1, $orderRepo->deleteWhere(fn (IEntityExpressionBuilder $expr) => [$expr->isNull('merchant'), $expr->in('id', $orderIds)]));
	}

	public function testFindByOneToOneOwningSide(): void {
		$cartRepo = $this->getRepository(Cart::class);
		$customerRepo = $this->getRepository(Customer::class);

		$customer = new Customer();
		$customer->name = 'owning side criteria';
		$customerRepo->insert($customer);

		$cart = new Cart();
		$cart->customer = $customer;
		$cartRepo->insert($cart);

		$this->assertEquals($cart->id, $cartRepo->findOneBy(['customer' => $customer])->id);
		$this->assertEquals($cart->id, $cartRepo->findOneBy(['customer' => $customer->id])->id);
	}

	public function testFindByInverseSideThrows(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Customer::cart is neither a mapped column nor the owning side of a relation');

		$this->getRepository(Customer::class)->findBy(['cart' => 1])->current();
	}

	public function testFindByUnknownPropertyThrows(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Order::unknown is neither a mapped column nor the owning side of a relation');

		$this->getRepository(Order::class)->deleteBy(['unknown' => 1]);
	}

	public function testFindByUnsavedRelatedEntityThrows(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('has no primary key');

		$this->getRepository(Order::class)->findBy(['merchant' => new Merchant()])->current();
	}

	public function testFindByWrongRelatedEntityClassThrows(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Expected an instance of ' . Merchant::class);

		$customer = new Customer();
		$customer->id = 1;
		$this->getRepository(Order::class)->findBy(['merchant' => $customer])->current();
	}
}
