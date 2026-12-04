<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OC\AppFramework\Bootstrap\Coordinator;
use OC\Preview\GeneratorHelper;
use OC\Preview\IMagickSupport;
use OC\Preview\Movie;
use OC\Preview\MovieRemote;
use OC\Preview\PNG;
use OC\PreviewManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\NotFoundException;
use OCP\IBinaryFinder;
use OCP\IConfig;
use OCP\Preview\IProviderV2;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class PreviewManagerTest extends TestCase {
	private IConfig&MockObject $config;
	private LoggerInterface&MockObject $logger;
	private GeneratorHelper&MockObject $helper;
	private PreviewManager $previewManager;
	private array $systemConfig = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getSystemValueBool')->willReturn(true);
		$this->config->method('getSystemValue')->willReturnCallback(fn (string $key, mixed $default) => $this->systemConfig[$key] ?? $default);
		$this->config->method('getSystemValueString')->willReturnCallback(fn (string $key, string $default) => $this->systemConfig[$key] ?? $default);

		$this->logger = $this->createMock(LoggerInterface::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(LoggerInterface::class)->willReturn($this->logger);
		$binaryFinder = $this->createMock(IBinaryFinder::class);
		$binaryFinder->method('findBinaryPath')->willReturn(false);
		$this->helper = $this->createMock(GeneratorHelper::class);

		$this->previewManager = new PreviewManager(
			$this->config,
			$this->createMock(IRootFolder::class),
			$this->createMock(IEventDispatcher::class),
			$this->helper,
			null,
			$this->createMock(Coordinator::class),
			$container,
			$binaryFinder,
			$this->createMock(IMagickSupport::class),
		);
	}

	/**
	 * @return list<class-string>
	 */
	private function getVideoProviders(): array {
		return array_map(fn (\Closure $provider): string => $provider()::class, $this->previewManager->getProviders()['/video\/.*/'] ?? []);
	}

	public function testMovieRemoteIsTriedBeforeMovie(): void {
		$this->systemConfig = [
			'enabledPreviewProviders' => [Movie::class, MovieRemote::class],
			'preview_ffmpeg_path' => '/usr/bin/ffmpeg',
			'preview_ffmpeg_address' => 'ffmpeg-over-ip:5050',
		];

		$this->assertSame([MovieRemote::class, Movie::class], $this->getVideoProviders());
	}

	public function testMovieRemoteWithoutAddress(): void {
		$this->systemConfig = [
			'enabledPreviewProviders' => [MovieRemote::class],
		];
		$this->logger->expects($this->once())
			->method('error')
			->with($this->stringContains('preview_ffmpeg_address'));

		$this->assertSame([], $this->getVideoProviders());
		$this->assertFalse($this->previewManager->isMimeSupported('video/mp4'));
	}

	public function testUnavailableProviderRejectsPreview(): void {
		$this->systemConfig = ['enabledPreviewProviders' => [PNG::class]];

		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getOption')->with('previews', true)->willReturn(true);
		$file = $this->createMock(File::class);
		$file->method('getMimeType')->willReturn('image/png');
		$file->method('getMountPoint')->willReturn($mount);

		$provider = $this->createMock(IProviderV2::class);
		$provider->expects($this->exactly(2))
			->method('isAvailable')->with($file)->willReturn(false);
		$this->helper->expects($this->exactly(2))
			->method('getProvider')->willReturn($provider);
		$this->helper->expects($this->never())->method('getThumbnail');

		$this->assertTrue($this->previewManager->isMimeSupported('image/png'));
		$this->assertFalse($this->previewManager->isAvailable($file));

		$this->expectException(NotFoundException::class);
		$this->previewManager->getPreview($file);
	}

	public function testGloballyDisabledPreviews(): void {
		$config = $this->createMock(IConfig::class);
		$config->expects($this->once())
			->method('getSystemValueBool')
			->with('enable_previews', true)
			->willReturn(false);

		$helper = $this->createMock(GeneratorHelper::class);
		$helper->expects($this->never())->method('getProvider');

		$manager = new PreviewManager(
			$config,
			$this->createMock(IRootFolder::class),
			$this->createMock(IEventDispatcher::class),
			$helper,
			null,
			$this->createMock(Coordinator::class),
			$this->createMock(ContainerInterface::class),
			$this->createMock(IBinaryFinder::class),
			$this->createMock(IMagickSupport::class),
		);

		$file = $this->createMock(File::class);
		$file->expects($this->never())->method('getMimeType');

		$this->assertFalse($manager->isMimeSupported('image/png'));
		$this->assertFalse($manager->isAvailable($file));
		$this->assertSame([], $manager->getProviders());

		$this->expectException(NotFoundException::class);
		$manager->getPreview($file);
	}

	public function testMountCanDisablePreviews(): void {
		$this->systemConfig = [
			'enabledPreviewProviders' => [PNG::class],
		];

		$mount = $this->createMock(IMountPoint::class);
		$mount->expects($this->exactly(2))
			->method('getOption')
			->with('previews', true)
			->willReturn(false);

		$file = $this->createMock(File::class);
		$file->method('getMimeType')->willReturn('image/png');
		$file->method('getMountPoint')->willReturn($mount);

		$this->assertTrue($this->previewManager->isMimeSupported('image/png'));
		$this->assertFalse($this->previewManager->isAvailable($file));

		$this->expectException(NotFoundException::class);
		$this->previewManager->getPreview($file);
	}

	public function testAvailabilityUsesMimeTypeOverride(): void {
		$this->systemConfig = ['enabledPreviewProviders' => [PNG::class]];

		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getOption')->with('previews', true)->willReturn(true);
		$file = $this->createMock(File::class);
		$file->expects($this->never())->method('getMimeType');
		$file->method('getMountPoint')->willReturn($mount);

		$provider = $this->createMock(IProviderV2::class);
		$provider->expects($this->once())
			->method('isAvailable')->with($file)->willReturn(true);
		$this->helper->expects($this->once())
			->method('getProvider')->willReturn($provider);

		$this->assertTrue($this->previewManager->isAvailable($file, 'image/png'));
		$this->assertFalse($this->previewManager->isAvailable($file, 'text/plain'));
	}

	#[\PHPUnit\Framework\Attributes\TestWith([false])]
	#[\PHPUnit\Framework\Attributes\TestWith([true])]
	public function testAvailabilityFallsBackToNextProvider(bool $firstIsUnavailable): void {
		$this->systemConfig = [
			'enabledPreviewProviders' => [Movie::class, MovieRemote::class],
			'preview_ffmpeg_path' => '/usr/bin/ffmpeg',
			'preview_ffmpeg_address' => 'ffmpeg-over-ip:5050',
		];

		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getOption')->with('previews', true)->willReturn(true);
		$file = $this->createMock(File::class);
		$file->method('getMimeType')->willReturn('video/mp4');
		$file->method('getMountPoint')->willReturn($mount);

		$unavailable = $this->createMock(IProviderV2::class);
		$unavailable->expects($firstIsUnavailable ? $this->once() : $this->never())
			->method('isAvailable')->with($file)->willReturn(false);
		$available = $this->createMock(IProviderV2::class);
		$available->expects($this->once())
			->method('isAvailable')->with($file)->willReturn(true);

		$this->helper->expects($this->exactly(2))
			->method('getProvider')
			->willReturnOnConsecutiveCalls($firstIsUnavailable ? $unavailable : false, $available);

		$this->assertTrue($this->previewManager->isAvailable($file));
	}
}
