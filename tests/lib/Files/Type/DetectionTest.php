<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Test\Files\Type;

use OC\Files\Type\Detection;
use OCP\IURLGenerator;
use OCP\Server;
use Psr\Log\LoggerInterface;

class DetectionTest extends \Test\TestCase {
	/** @var Detection */
	private $detection;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->detection = new Detection(
			Server::get(IURLGenerator::class),
			Server::get(LoggerInterface::class),
			\OC::$SERVERROOT . '/config/',
			\OC::$SERVERROOT . '/resources/config/'
		);
	}

	public static function dataDetectPath(): array {
		return [
			['foo.txt', 'text/plain'],
			['foo.png', 'image/png'],
			['foo.bar.png', 'image/png'],
			['.hidden.png', 'image/png'],
			['.hidden.foo.png', 'image/png'],
			['.hidden/foo.png', 'image/png'],
			['.hidden/.hidden.png', 'image/png'],
			['test.jpg/foo.png', 'image/png'],
			['.png', 'application/octet-stream'],
			['..hidden', 'application/octet-stream'],
			['foo', 'application/octet-stream'],
			['', 'application/octet-stream'],
			['foo.png.ocTransferId123456789.part', 'image/png'],
			['foo.png.v1234567890', 'image/png'],
		];
	}

	/**
	 *
	 * @param string $path
	 * @param string $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataDetectPath')]
	public function testDetectPath(string $path, string $expected): void {
		$this->assertEquals($expected, $this->detection->detectPath($path));
	}

	public static function dataDetectContent(): array {
		return [
			['/', 'httpd/unix-directory'],
			['/data.tar.gz', 'application/gzip'],
			['/data.zip', 'application/zip'],
			['/testimage.mp3', 'audio/mpeg'],
			['/testimage.png', 'image/png'],
		];
	}

	/**
	 *
	 * @param string $path
	 * @param string $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataDetectContent')]
	public function testDetectContent(string $path, string $expected): void {
		$this->assertEquals($expected, $this->detection->detectContent(\OC::$SERVERROOT . '/tests/data' . $path));
	}

	public static function dataDetect(): array {
		return [
			['/', 'httpd/unix-directory'],
			['/data.tar.gz', 'application/gzip'],
			['/data.zip', 'application/zip'],
			['/testimagelarge.svg', 'image/svg+xml'],
			['/testimage.png', 'image/png'],
		];
	}

	/**
	 *
	 * @param string $path
	 * @param string $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataDetect')]
	public function testDetect(string $path, string $expected): void {
		$this->assertEquals($expected, $this->detection->detect(\OC::$SERVERROOT . '/tests/data' . $path));
	}

	public function testDetectString(): void {
		$result = $this->detection->detectString('/data/data.tar.gz');
		$expected = 'text/plain';
		$this->assertEquals($expected, $result);
	}

	public function testDetectStringIcon(): void {
		$result = $this->detection->detectString(file_get_contents(\OC::$SERVERROOT . '/tests/data/media/image.ico'));
		$this->assertEquals('image/vnd.microsoft.icon', $result);
	}

	public static function dataMimeTypeCustom(): array {
		return [
			['123', 'foobar/123'],
			['a123', 'foobar/123'],
			['bar', 'foobar/bar'],
		];
	}

	/**
	 *
	 * @param string $ext
	 * @param string $mime
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataMimeTypeCustom')]
	public function testDetectMimeTypeCustom(string $ext, string $mime): void {
		$tmpDir = sys_get_temp_dir() . '/nc-detect-' . uniqid('', true);
		mkdir($tmpDir, 0700);

		try {
			// Create a default / shipped mapping file (dist)
			file_put_contents($tmpDir . '/mimetypemapping.dist.json', json_encode([]));

			// Create new custom mapping file that should be picked up by Detection
			file_put_contents($tmpDir . '/mimetypemapping.json', json_encode([$ext => [$mime]]));

			/** @var IURLGenerator $urlGenerator */
			$urlGenerator = $this->getMockBuilder(IURLGenerator::class)
				->disableOriginalConstructor()
				->getMock();

			/** @var LoggerInterface $logger */
			$logger = $this->createMock(LoggerInterface::class);

			$detection = new Detection($urlGenerator, $logger, $tmpDir, $tmpDir);
			$mappings = $detection->getAllMappings();

			$this->assertArrayHasKey($ext, $mappings);
			$this->assertEquals($mime, $detection->detectPath('foo.' . $ext));
		} finally {
			// cleanup
			@unlink($tmpDir . '/mimetypemapping.json');
			@unlink($tmpDir . '/mimetypemapping.dist.json');
			@rmdir($tmpDir);
		}
	}

	public function testDetectMimeTypePreservesLeadingZeroKeys(): void {
		$tmpDir = sys_get_temp_dir() . '/nc-detect-' . uniqid();
		mkdir($tmpDir, 0700);
		try {
			// Create a default / shipped mapping file (dist)
			file_put_contents($tmpDir . '/mimetypemapping.dist.json', json_encode([]));

			// Create new custom mapping file with potentially problematic keys
			$mappings = [
				'001' => ['application/x-zeroone', null],
				'1' => ['application/x-one', null],
			];
			file_put_contents($tmpDir . '/mimetypemapping.json', json_encode($mappings));

			/** @var IURLGenerator $urlGenerator */
			$urlGenerator = $this->getMockBuilder(IURLGenerator::class)
				->disableOriginalConstructor()
				->getMock();

			/** @var LoggerInterface $logger */
			$logger = $this->createMock(LoggerInterface::class);

			$detection = new Detection($urlGenerator, $logger, $tmpDir, $tmpDir);
			$mappings = $detection->getAllMappings();

			$this->assertArrayHasKey('001', $mappings, 'Expected mapping to contain key "001"');
			$this->assertArrayHasKey('1', $mappings, 'Expected mapping to contain key "1"');

			$this->assertEquals('application/x-zeroone', $detection->detectPath('foo.001'));
			$this->assertEquals('application/x-one', $detection->detectPath('foo.1'));
		} finally {
			@unlink($tmpDir . '/mimetypemapping.json');
			@unlink($tmpDir . '/mimetypemapping.dist.json');
			@rmdir($tmpDir);
		}
	}

	public static function dataGetSecureMimeType(): array {
		return [
			['image/svg+xml', 'text/plain'],
			['image/png', 'image/png'],
		];
	}

	/**
	 *
	 * @param string $mimeType
	 * @param string $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataGetSecureMimeType')]
	public function testGetSecureMimeType(string $mimeType, string $expected): void {
		$this->assertEquals($expected, $this->detection->getSecureMimeType($mimeType));
	}

	public function testMimeTypeIcon(): void {
		if (!class_exists('org\\bovigo\\vfs\\vfsStream')) {
			$this->markTestSkipped('Package vfsStream not installed');
		}
		$confDir = \org\bovigo\vfs\vfsStream::setup();
		$mimetypealiases_dist = \org\bovigo\vfs\vfsStream::newFile('mimetypealiases.dist.json')->at($confDir);

		//Empty alias file
		$mimetypealiases_dist->setContent(json_encode([], JSON_FORCE_OBJECT));


		/*
		 * Test dir mimetype
		 */

		//Mock UrlGenerator
		$urlGenerator = $this->getMockBuilder(IURLGenerator::class)
			->disableOriginalConstructor()
			->getMock();

		/** @var LoggerInterface $logger */
		$logger = $this->createMock(LoggerInterface::class);

		//Only call the url generator once
		$urlGenerator->expects($this->once())
			->method('imagePath')
			->with($this->equalTo('core'), $this->equalTo('filetypes/folder.png'))
			->willReturn('folder.svg');

		$detection = new Detection($urlGenerator, $logger, $confDir->url(), $confDir->url());
		$mimeType = $detection->mimeTypeIcon('dir');
		$this->assertEquals('folder.svg', $mimeType);


		/*
		 * Test dir-shareed mimetype
		 */
		//Mock UrlGenerator
		$urlGenerator = $this->getMockBuilder(IURLGenerator::class)
			->disableOriginalConstructor()
			->getMock();

		//Only call the url generator once
		$urlGenerator->expects($this->once())
			->method('imagePath')
			->with($this->equalTo('core'), $this->equalTo('filetypes/folder-shared.png'))
			->willReturn('folder-shared.svg');

		$detection = new Detection($urlGenerator, $logger, $confDir->url(), $confDir->url());
		$mimeType = $detection->mimeTypeIcon('dir-shared');
		$this->assertEquals('folder-shared.svg', $mimeType);


		/*
		 * Test dir external
		 */

		//Mock UrlGenerator
		$urlGenerator = $this->getMockBuilder(IURLGenerator::class)
			->disableOriginalConstructor()
			->getMock();

		//Only call the url generator once
		$urlGenerator->expects($this->once())
			->method('imagePath')
			->with($this->equalTo('core'), $this->equalTo('filetypes/folder-external.png'))
			->willReturn('folder-external.svg');

		$detection = new Detection($urlGenerator, $logger, $confDir->url(), $confDir->url());
		$mimeType = $detection->mimeTypeIcon('dir-external');
		$this->assertEquals('folder-external.svg', $mimeType);


		/*
		 * Test complete mimetype
		 */

		//Mock UrlGenerator
		$urlGenerator = $this->getMockBuilder(IURLGenerator::class)
			->disableOriginalConstructor()
			->getMock();

		//Only call the url generator once
		$urlGenerator->expects($this->once())
			->method('imagePath')
			->with($this->equalTo('core'), $this->equalTo('filetypes/my-type.png'))
			->willReturn('my-type.svg');

		$detection = new Detection($urlGenerator, $logger, $confDir->url(), $confDir->url());
		$mimeType = $detection->mimeTypeIcon('my-type');
		$this->assertEquals('my-type.svg', $mimeType);


		/*
		 * Test subtype
		 */

		//Mock UrlGenerator
		$urlGenerator = $this->getMockBuilder(IURLGenerator::class)
			->disableOriginalConstructor()
			->getMock();

		//Only call the url generator once
		$calls = [
			['core', 'filetypes/my-type.png'],
			['core', 'filetypes/my.png'],
		];
		$urlGenerator->expects($this->exactly(2))
			->method('imagePath')
			->willReturnCallback(
				function ($appName, $file) use (&$calls) {
					$expected = array_shift($calls);
					$this->assertEquals($expected, [$appName, $file]);
					if ($file === 'filetypes/my.png') {
						return 'my.svg';
					}
					throw new \RuntimeException();
				}
			);

		$detection = new Detection($urlGenerator, $logger, $confDir->url(), $confDir->url());
		$mimeType = $detection->mimeTypeIcon('my-type');
		$this->assertEquals('my.svg', $mimeType);


		/*
		 * Test default mimetype
		 */

		//Mock UrlGenerator
		$urlGenerator = $this->getMockBuilder(IURLGenerator::class)
			->disableOriginalConstructor()
			->getMock();

		//Only call the url generator once
		$calls = [
			['core', 'filetypes/foo-bar.png'],
			['core', 'filetypes/foo.png'],
			['core', 'filetypes/file.png'],
		];
		$urlGenerator->expects($this->exactly(3))
			->method('imagePath')
			->willReturnCallback(
				function ($appName, $file) use (&$calls) {
					$expected = array_shift($calls);
					$this->assertEquals($expected, [$appName, $file]);
					if ($file === 'filetypes/file.png') {
						return 'file.svg';
					}
					throw new \RuntimeException();
				}
			);

		$detection = new Detection($urlGenerator, $logger, $confDir->url(), $confDir->url());
		$mimeType = $detection->mimeTypeIcon('foo-bar');
		$this->assertEquals('file.svg', $mimeType);

		/*
		 * Test chaching
		 */

		//Mock UrlGenerator
		$urlGenerator = $this->getMockBuilder(IURLGenerator::class)
			->disableOriginalConstructor()
			->getMock();

		//Only call the url generator once
		$urlGenerator->expects($this->once())
			->method('imagePath')
			->with($this->equalTo('core'), $this->equalTo('filetypes/foo-bar.png'))
			->willReturn('foo-bar.svg');

		$detection = new Detection($urlGenerator, $logger, $confDir->url(), $confDir->url());
		$mimeType = $detection->mimeTypeIcon('foo-bar');
		$this->assertEquals('foo-bar.svg', $mimeType);
		$mimeType = $detection->mimeTypeIcon('foo-bar');
		$this->assertEquals('foo-bar.svg', $mimeType);



		/*
		 * Test aliases
		 */

		//Put alias
		$mimetypealiases_dist->setContent(json_encode(['foo' => 'foobar/baz'], JSON_FORCE_OBJECT));

		//Mock UrlGenerator
		$urlGenerator = $this->getMockBuilder(IURLGenerator::class)
			->disableOriginalConstructor()
			->getMock();

		//Only call the url generator once
		$urlGenerator->expects($this->once())
			->method('imagePath')
			->with($this->equalTo('core'), $this->equalTo('filetypes/foobar-baz.png'))
			->willReturn('foobar-baz.svg');

		$detection = new Detection($urlGenerator, $logger, $confDir->url(), $confDir->url());
		$mimeType = $detection->mimeTypeIcon('foo');
		$this->assertEquals('foobar-baz.svg', $mimeType);
	}
}
