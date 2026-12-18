<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Calendar\Conference;

use NCU\Calendar\Conference\IConferenceProvider;
use NCU\Calendar\Conference\IConferenceProviderRegistry;
use OC\AppFramework\Bootstrap\Coordinator;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final class ConferenceProviderRegistry implements IConferenceProviderRegistry {
	/** @var array<non-empty-lowercase-string, IConferenceProvider>|null */
	private ?array $providers = null;

	public function __construct(
		private readonly Coordinator $coordinator,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function getProviders(): array {
		return $this->load();
	}

	#[\Override]
	public function getProvider(string $id): ?IConferenceProvider {
		return $this->load()[$id] ?? null;
	}

	/**
	 * @return array<non-empty-lowercase-string, IConferenceProvider>
	 */
	private function load(): array {
		if ($this->providers !== null) {
			return $this->providers;
		}

		$context = $this->coordinator->getRegistrationContext();
		if ($context === null) {
			// Not cached: nothing is registered yet this early in boot.
			return [];
		}

		$providers = [];
		foreach ($context->getConferenceProviders() as $registration) {
			try {
				/** @var IConferenceProvider $provider */
				$provider = $this->container->get($registration->getService());
			} catch (Throwable $e) {
				$this->logger->error('Could not load a conference provider', [
					'exception' => $e,
					'app' => $registration->getAppId(),
				]);

				continue;
			}
			$providers[$provider->getId()] = $provider;
		}

		$this->providers = $providers;

		return $providers;
	}
}
