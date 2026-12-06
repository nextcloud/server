<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2018-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_External\Tests\Storage;

use GuzzleHttp\Exception\ClientException;
use OCA\Files_External\Lib\Storage\Swift;

/**
 * Class SwiftTest
 *
 *
 * @package OCA\Files_External\Tests\Storage
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class SwiftTest extends \Test\Files\Storage\Storage {
	use ConfigurableStorageTrait;

	/**
	 * @var Swift instance
	 */
	protected $instance;

	protected function setUp(): void {
		parent::setUp();

		$this->loadConfig(__DIR__ . '/../config.swift.php');
		$this->instance = new Swift($this->config);
	}

	protected function tearDown(): void {
		if ($this->instance) {
			try {
				$container = $this->instance->getContainer();

				$objects = $container->listObjects();
				foreach ($objects as $object) {
					$object->delete();
				}

				$container->delete();
			} catch (ClientException $e) {
				// container didn't exist, so we don't need to delete it
			}
		}

		parent::tearDown();
	}

	public function testCopyAndMoveSegmentedFile(): void {
		$container = $this->instance->getContainer();
		$name = 'данные #%.bin';
		$bytes = str_repeat('0123456789', 18);
		$segments = $container->name . '-segments-' . bin2hex(random_bytes(5));
		try {
			$container->createLargeObject([
				'name' => $name,
				'stream' => \GuzzleHttp\Psr7\Utils::streamFor($bytes),
				'segmentSize' => 64,
				'segmentContainer' => $segments,
			]);
			self::assertSame($bytes, $this->instance->file_get_contents($name));
			self::assertTrue($this->instance->copy($name, 'backup'));
			self::assertTrue($this->instance->mkdir('folder'));
			self::assertTrue($this->instance->rename($name, 'folder/file'));
			self::assertTrue($this->instance->rename('folder', 'moved'));
			self::assertFalse($this->instance->file_exists($name));
			foreach (['backup', 'moved/file'] as $copy) {
				self::assertSame($bytes, $this->instance->file_get_contents($copy));
			}
		} finally {
			$parts = $container->model(\OpenStack\ObjectStore\v1\Models\Container::class, ['name' => $segments]);
			try {
				foreach ($parts->listObjects() as $part) {
					$part->delete();
				}
				$parts->delete();
			} catch (\OpenStack\Common\Error\BadResponseError $e) {
				if ($e->getResponse()->getStatusCode() !== 404) {
					throw $e;
				}
			}
		}
	}

	public function testStat(): void {
		$this->markTestSkipped('Swift doesn\'t update the parents folder mtime');
	}

	public function testCopyAndRenamePreserveLiteralObjectNamesAndDirectoryMarkers(): void {
		$source = 'source #';
		self::assertTrue($this->instance->mkdir($source));
		self::assertTrue($this->instance->mkdir($source . '/' . $source));
		self::assertTrue($this->instance->mkdir($source . '/empty'));
		$contents = ['x#y' => 'one', 'x%23y' => 'two', '0' => 'three', 'файл %.txt' => 'four'];
		foreach ($contents as $name => $data) {
			$this->instance->file_put_contents($source . '/' . $source . '/' . $name, $data);
		}
		self::assertTrue($this->instance->copy($source, 'backup'));
		self::assertTrue($this->instance->rename($source, 'renamed'));
		self::assertFalse($this->instance->file_exists($source));
		foreach (['backup', 'renamed'] as $directory) {
			self::assertTrue($this->instance->is_dir($directory . '/empty'));
			foreach ($contents as $name => $data) {
				self::assertSame($data, $this->instance->file_get_contents($directory . '/' . $source . '/' . $name));
			}
		}
	}

	public function testRefuseReplacingPopulatedDirectoryBeforeChangingAnyObject(): void {
		foreach (['source', 'target'] as $directory) {
			self::assertTrue($this->instance->mkdir($directory));
			$this->instance->file_put_contents($directory . '/same.txt', $directory);
		}
		$this->instance->file_put_contents('target/keep.txt', 'keep');
		foreach (['copy', 'rename'] as $action) {
			self::assertFalse($this->instance->$action('source', 'target'));
			self::assertSame('source', $this->instance->file_get_contents('source/same.txt'));
			self::assertSame('target', $this->instance->file_get_contents('target/same.txt'));
			self::assertSame('keep', $this->instance->file_get_contents('target/keep.txt'));
		}
	}
}
