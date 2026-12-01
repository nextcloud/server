<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Tests\Service;

use OCA\Theming\AppInfo\Application;
use OCA\Theming\Service\BackgroundService;
use OCP\Files\File;
use OCP\Files\IAppData;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class BackgroundServiceTest extends TestCase {
	private IConfig&MockObject $config;
	private IRootFolder&MockObject $rootFolder;
	private ISimpleFolder&MockObject $aliceFolder;
	private BackgroundService $service;

	/** @var array<string, array<string, string>> */
	private array $storedValues = [];

	protected function setUp(): void {
		parent::setUp();

		$this->aliceFolder = $this->createFolderWithBackground(0x12ab0c);
		$usersFolder = $this->createMock(ISimpleFolder::class);
		$usersFolder->method('getFolder')->willReturnMap([
			['alice', $this->aliceFolder],
			['bob', $this->createFolderWithBackground(0x00000a)],
		]);
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->with('users')->willReturn($usersFolder);
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('setUserValue')->willReturnCallback(function (string $userId, string $app, string $key, string $value): void {
			$this->assertSame(Application::APP_ID, $app);
			$this->storedValues[$userId][$key] = $value;
		});
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->service = new BackgroundService(
			$this->rootFolder,
			$appData,
			$this->createMock(IAppConfig::class),
			$this->config,
			null,
		);
	}

	private function createFolderWithBackground(int $color): ISimpleFolder&MockObject {
		$image = imagecreatetruecolor(100, 100);
		imagefill($image, 0, 0, $color);
		$stream = fopen('php://memory', 'w+b');
		imagepng($image, $stream);
		rewind($stream);
		$file = $this->createMock(ISimpleFile::class);
		$file->method('read')->willReturn($stream);
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getFile')->with('background.jpg')->willReturn($file);
		return $folder;
	}

	public function testRecalculateMeanColorOfSeveralUsersOnlySetsTheirBackgroundColor(): void {
		$this->service->recalculateMeanColor('alice');
		$this->service->recalculateMeanColor('bob');

		$this->assertSame([
			'alice' => ['background_color' => '#12ab0c'],
			'bob' => ['background_color' => '#00000a'],
		], $this->storedValues);
	}

	public function testSetFileBackground(): void {
		$stream = fopen('php://memory', 'rb');
		$file = $this->createMock(File::class);
		$file->method('fopen')->with('r')->willReturn($stream);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')->with('/image.png')->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);
		$this->aliceFolder->expects($this->once())->method('newFile')->with('background.jpg', $stream);

		$this->service->setFileBackground('/image.png', 'alice');

		$this->assertSame([
			'alice' => ['background_color' => '#12ab0c', 'background_image' => BackgroundService::BACKGROUND_CUSTOM],
		], $this->storedValues);
	}

	public function testGetBackgroundReturnsTheCustomImageOfTheUser(): void {
		$this->config->method('getUserValue')
			->with('alice', Application::APP_ID, 'background_image', BackgroundService::BACKGROUND_DEFAULT)
			->willReturn(BackgroundService::BACKGROUND_CUSTOM);

		$this->assertSame($this->aliceFolder->getFile('background.jpg'), $this->service->getBackground('alice'));
	}
}
