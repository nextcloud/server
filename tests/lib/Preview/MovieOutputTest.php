<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Preview;

use OC\Preview\Movie;
use OCP\Files\File;
use OCP\Files\Storage\IStorage;
use OCP\IImage;
use OCP\ITempManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Runs a shell script instead of ffmpeg, to control what is written to the output.
 */
#[RequiresOperatingSystemFamily('Linux')]
class MovieOutputTest extends TestCase {
	private string $binDir;
	/** @var list<string> */
	private array $loggedOutput = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->binDir = rtrim(Server::get(ITempManager::class)->getTemporaryFolder(), '/');
		$this->writeScript('ffprobe', 'exit 0');

		$logger = $this->createStub(LoggerInterface::class);
		$logger->method('debug')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
			if (isset($context['output'])) {
				$this->loggedOutput[] = $context['output'];
			}
		});
		$this->overwriteService(LoggerInterface::class, $logger);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->restoreService(LoggerInterface::class);
		parent::tearDown();
	}

	public function testOutputOfAFailedAttemptIsLogged(): void {
		$this->writeScript('ffmpeg', 'sleep 0.2; echo "Invalid data found" >&2; exit 1');

		$this->assertNull($this->getThumbnail());
		$this->assertSame(array_fill(0, count(Movie::TIME_ATTEMPTS), 'Invalid data found'), $this->loggedOutput);
	}

	public static function dataLargeOutput(): array {
		return [
			'stderr' => ['>&2'],
			'stdout' => [''],
		];
	}

	#[DataProvider('dataLargeOutput')]
	public function testLargeOutputDoesNotStopTheCommand(string $redirect): void {
		// More than fits in the buffer of a pipe, so the command only gets to the end if its output is read.
		// "timeout" makes the attempt fail instead of blocking the test.
		$image = escapeshellarg(\OC::$SERVERROOT . '/tests/data/testimage.jpg');
		$this->writeScript('ffmpeg', <<<SH
			sleep 0.2
			timeout 5 head -c 300000 /dev/zero $redirect || exit 1
			for target; do :; done
			cp $image "\$target"
			SH);

		$this->assertNotNull($this->getThumbnail());
		$this->assertCount(1, $this->loggedOutput);
	}

	private function writeScript(string $name, string $script): void {
		file_put_contents($this->binDir . '/' . $name, "#!/bin/sh\n" . $script . "\n");
		chmod($this->binDir . '/' . $name, 0700);
	}

	private function getThumbnail(): ?IImage {
		$storage = $this->createStub(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getDirectDownloadById')->willReturn(false);
		$storage->method('getLocalFile')->willReturn(\OC::$SERVERROOT . '/tests/data/testimage.mp4');
		$file = $this->createStub(File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('testimage.mp4');

		return (new Movie(['movieBinary' => $this->binDir . '/ffmpeg']))->getThumbnail($file, 256, 256);
	}
}
