<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Collaboration\AutoComplete;

use OC\Collaboration\AutoComplete\Manager;
use OCP\Collaboration\AutoComplete\ISorter;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ManagerTest extends TestCase {
	private ContainerInterface&MockObject $container;
	private LoggerInterface&MockObject $logger;
	private Manager $manager;
	/** @var array<string, ISorter> */
	private array $sorters = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->container = $this->createMock(ContainerInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->manager = new Manager($this->container, $this->logger);
	}

	/**
	 * @param list<string> $calls collects the IDs of the sorters in the order they run
	 */
	private function registerSorter(string $id, array &$calls): void {
		$sorter = $this->createMock(ISorter::class);
		$sorter->method('getId')->willReturn($id);
		$sorter->method('sort')->willReturnCallback(function () use ($id, &$calls): void {
			$calls[] = $id;
		});
		$this->manager->registerSorter($id);
		$this->sorters[$id] = $sorter;
	}

	public static function dataRunSorters(): array {
		return [
			'in the given order' => [['a', 'b'], ['a', 'b'], null],
			'repeated sorters run once, the last run counts' => [['a', 'b', 'a', 'a'], ['b', 'a'], null],
			'empty IDs are skipped' => [['a', '', 'b'], ['a', 'b'], null],
			'unknown sorters are skipped' => [['x', 'a'], ['a'], 'x'],
			'unknown sorters are logged once' => [['x', 'a', 'x', 'y', 'x'], ['a'], 'y", "x'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataRunSorters')]
	public function testRunSorters(array $sorters, array $expectedCalls, ?string $expectedUnknown): void {
		$calls = [];
		$this->registerSorter('a', $calls);
		$this->registerSorter('b', $calls);
		$this->container->method('get')
			->willReturnCallback(fn (string $id) => $this->sorters[$id]);

		if ($expectedUnknown === null) {
			$this->logger->expects($this->never())->method('warning');
		} else {
			$this->logger->expects($this->once())
				->method('warning')
				->with($this->anything(), ['app' => 'core', 'ids' => $expectedUnknown]);
		}

		$results = [];
		$this->manager->runSorters($sorters, $results, ['itemType' => 'files', 'itemId' => '42']);

		$this->assertSame($expectedCalls, $calls);
	}
}
