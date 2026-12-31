<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Calendar\OnlineMeeting;

use NCU\Calendar\OnlineMeeting\IOnlineMeetingProvider;
use OC\AppFramework\Bootstrap\Coordinator;
use OC\AppFramework\Bootstrap\RegistrationContext;
use OC\AppFramework\Bootstrap\ServiceRegistration;
use OC\Calendar\OnlineMeeting\OnlineMeetingProviderRegistry;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class OnlineMeetingProviderRegistryTest extends TestCase {
	private Coordinator&MockObject $coordinator;
	private ContainerInterface&MockObject $container;
	private LoggerInterface&MockObject $logger;
	private OnlineMeetingProviderRegistry $registry;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->coordinator = $this->createMock(Coordinator::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->registry = new OnlineMeetingProviderRegistry($this->coordinator, $this->container, $this->logger);
	}

	private function provider(string $id): IOnlineMeetingProvider&MockObject {
		$provider = $this->createMock(IOnlineMeetingProvider::class);
		$provider->method('getId')->willReturn($id);
		return $provider;
	}

	public function testProvidersAreKeyedByIdAndLoadedOnce(): void {
		$cms = $this->provider('cms');
		$meet = $this->provider('meet');
		$context = $this->createMock(RegistrationContext::class);
		$context->method('getOnlineMeetingProviders')->willReturn([
			new ServiceRegistration('integration_cms', 'CmsProvider'),
			new ServiceRegistration('integration_meet', 'MeetProvider'),
		]);
		$this->coordinator->expects(self::once())->method('getRegistrationContext')->willReturn($context);
		$this->container->expects(self::exactly(2))->method('get')->willReturnMap([
			['CmsProvider', $cms],
			['MeetProvider', $meet],
		]);

		self::assertSame(['cms' => $cms, 'meet' => $meet], $this->registry->getProviders());
		self::assertSame($meet, $this->registry->getProvider('meet'));
		self::assertNull($this->registry->getProvider('talk'));
	}

	public function testBrokenProviderIsSkippedAndLogged(): void {
		$cms = $this->provider('cms');
		$context = $this->createMock(RegistrationContext::class);
		$context->method('getOnlineMeetingProviders')->willReturn([
			new ServiceRegistration('broken_app', 'BrokenProvider'),
			new ServiceRegistration('integration_cms', 'CmsProvider'),
		]);
		$this->coordinator->method('getRegistrationContext')->willReturn($context);
		$this->container->method('get')->willReturnCallback(fn (string $class) => match ($class) {
			'CmsProvider' => $cms,
			default => throw new \RuntimeException('missing dependency'),
		});
		$this->logger->expects(self::once())->method('error')
			->with('Could not load an online meeting provider', self::callback(fn (array $context) => $context['app'] === 'broken_app'));

		self::assertSame(['cms' => $cms], $this->registry->getProviders());
	}

	public function testNothingIsCachedBeforeAppsAreRegistered(): void {
		$cms = $this->provider('cms');
		$context = $this->createMock(RegistrationContext::class);
		$context->method('getOnlineMeetingProviders')->willReturn([
			new ServiceRegistration('integration_cms', 'CmsProvider'),
		]);
		$this->coordinator->method('getRegistrationContext')->willReturnOnConsecutiveCalls(null, $context);
		$this->container->method('get')->willReturn($cms);

		self::assertSame([], $this->registry->getProviders());
		self::assertSame(['cms' => $cms], $this->registry->getProviders());
	}
}
