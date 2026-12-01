<?php

/**
 * SPDX-FileCopyrightText: 2016-2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\ObjectStore;

use OCP\Files\NotFoundException;
use OCP\Files\ObjectStore\IObjectStore;
use Test\TestCase;

abstract class ObjectStoreTestCase extends TestCase {
	/** @var string[] */
	private $cleanup = [];

	private $instance = null;

	/**
	 * @return IObjectStore
	 */
	abstract protected function getInstance();

	protected function cleanupAfter(string $urn) {
		$this->cleanup[] = $urn;
	}

	#[\Override]
	public function setUp(): void {
		parent::setUp();

		$this->instance = $this->getInstance();
	}

	#[\Override]
	public function tearDown(): void {
		if ($this->instance) {
			foreach ($this->cleanup as $urn) {
				$this->instance->deleteObject($urn);
			}
		}

		parent::tearDown();
	}

	protected function stringToStream($data) {
		$stream = fopen('php://temp', 'w+');
		fwrite($stream, $data);
		rewind($stream);
		return $stream;
	}

	public function testObjectExists(): void {
		$instance = $this->instance;

		$urn = __FUNCTION__ . '-' . bin2hex(random_bytes(16));
		$this->cleanupAfter($urn);
		$stream = $this->stringToStream('foobar');

		// @return false if object does not exist in the object store
		$this->assertFalse($instance->objectExists($urn));

		// @return true if the object does exist in the object store
		$instance->writeObject($urn, $stream);
		$this->assertTrue($instance->objectExists($urn));

		// TODO: Test failure propagation in backend-specific tests.
	}

	public function testReadObject(): void {
		$instance = $this->instance;

		$urn = __FUNCTION__ . '-' . bin2hex(random_bytes(16));
		$this->cleanupAfter($urn);
		$stream = $this->stringToStream('foobar');

		$this->assertFalse($instance->objectExists($urn));
		$instance->writeObject($urn, $stream);
		$this->assertTrue($instance->objectExists($urn));

		// @return stream resource with the read data
		$result = $instance->readObject($urn);
		$this->assertIsResource($result);
		$this->assertEquals('foobar', stream_get_contents($result));

		// @throws NotFoundException if file does not exist
		$instance->deleteObject($urn);
		$this->assertFalse($instance->objectExists($urn));
		$this->expectException(NotFoundException::class);
		$instance->readObject($urn);

		// TODO: Test propagation of non-NotFound failures in backend-specific tests.
	}

	public function testWriteObject(): void {
		$instance = $this->instance;

		$urn = __FUNCTION__ . '-' . bin2hex(random_bytes(16));
		$this->cleanupAfter($urn);
		$stream = $this->stringToStream('foobar');

		// @return void if object is written to successfully
		$this->assertFalse($instance->objectExists($urn));
		$instance->writeObject($urn, $stream);
		$this->assertTrue($instance->objectExists($urn));

		// @param stream $stream is written successfully and fully to @param $urn
		$result = $instance->readObject($urn);
		$this->assertIsResource($result);
		$this->assertEquals('foobar', stream_get_contents($result));

		// TODO: Test @param $mimetype
		// TODO: Test failure propagation in backend-specific tests.
	}

	public function testDeleteObject(): void {
		$instance = $this->instance;

		$urn = __FUNCTION__ . '-' . bin2hex(random_bytes(16));
		$this->cleanupAfter($urn);
		$stream = $this->stringToStream('foobar');

		$this->assertFalse($instance->objectExists($urn));
		$instance->writeObject($urn, $stream);
		$this->assertTrue($instance->objectExists($urn));

		// @param $urn is deleted successfully
		$instance->deleteObject($urn);
		$this->assertFalse($instance->objectExists($urn));

		// succeeds if already gone without throwing exception
		$instance->deleteObject($urn);

		// TODO: Test failure propagation in backend-specific tests.
	}

	public function testCopyObject(): void {
		$instance = $this->instance;

		$source = __FUNCTION__ . '-source-' . bin2hex(random_bytes(16));
		$target = __FUNCTION__ . '-target-' . bin2hex(random_bytes(16));
		$this->cleanupAfter($source);
		$this->cleanupAfter($target);
		$stream = $this->stringToStream('foobar');

		$this->assertFalse($instance->objectExists($source));
		$instance->writeObject($source, $stream);
		$this->assertTrue($instance->objectExists($source));

		// @param $from is copied successfully to @param $to
		$this->assertFalse($instance->objectExists($target));
		$instance->copyObject($source, $target);
		$this->assertTrue($instance->objectExists($target));
		$this->assertEquals('foobar', stream_get_contents($instance->readObject($target)));

		// TODO: Test @throws NotFoundException if @param $from does not exist
		// TODO: Test propagation of non-NotFound failures in backend-specific tests.
	}

	public function testFseekEnd(): void {
		$instance = $this->instance;

		$urn = __FUNCTION__ . '-' . bin2hex(random_bytes(16));
		$this->cleanupAfter($urn);
		$textFile = \OC::$SERVERROOT . '/tests/data/lorem.txt';
		$stream = fopen($textFile, 'r');
		$this->assertFalse($instance->objectExists($urn));
		$instance->writeObject($urn, $stream);
		$this->assertTrue($instance->objectExists($urn));

		// fseek seeks properly + ftell returns expected position
		$size = filesize($textFile);
		$fh = $instance->readObject($urn);
		fseek($fh, 0, SEEK_END);
		$pos = ftell($fh);
		$this->assertEquals($size, $pos);
	}
}
