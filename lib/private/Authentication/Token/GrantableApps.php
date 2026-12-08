<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Authentication\Token;

use OC\AppFramework\Bootstrap\Coordinator;
use OCP\App\IAppManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Server;
use Psr\Container\ContainerExceptionInterface;
use Psr\Log\LoggerInterface;

class GrantableApps {
	/**
	 * Apps whose data is reached through scopes, like DAV for calendars and contacts
	 */
	private const EXCLUDED = ['calendar', 'contacts', 'dav', 'files', 'files_sharing', 'files_trashbin', 'files_versions', 'notifications', 'tasks'];

	public function __construct(
		private IAppManager $appManager,
		private IUserSession $userSession,
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
		private Coordinator $coordinator,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return list<string>
	 */
	public function getAppIds(): array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return [];
		}
		return array_values(array_diff($this->appManager->getEnabledAppsForUser($user), self::EXCLUDED));
	}

	/**
	 * Sorted by name, for the picker
	 *
	 * @return list<array{id: string, name: string, icon: string, scopes: list<array{id: string, name: string}>}>
	 */
	public function entries(): array {
		$language = $this->l10nFactory->findLanguage();
		$entries = [];
		$tokenScopes = $this->getTokenScopes();
		foreach ($this->getAppIds() as $app) {
			$name = $this->appManager->getAppInfo($app, false, $language)['name'] ?? null;
			$entries[] = [
				'id' => $app,
				'name' => is_string($name) ? $name : $app,
				'icon' => $this->appManager->getAppIcon($app) ?? $this->urlGenerator->imagePath('core', 'places/default-app-icon.svg'),
				'scopes' => $tokenScopes[$app] ?? [],
			];
		}
		usort($entries, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
		return $entries;
	}

	/**
	 * @return array<string,list<array{id:string,name:string}>>
	 */
	private function getTokenScopes(): array {
		$context = $this->coordinator->getRegistrationContext();
		if ($context === null) {
			// Apps are not registered yet, so don't cache the empty list
			return [];
		}

		$tokenScopes = [];
		foreach ($context->getTokenScopeProviders() as $registration) {
			try {
				$provider = Server::get($registration->getService());
				$tokenScopes[$registration->getAppId()] = $provider->getScopes();
			} catch (ContainerExceptionInterface $e) {
				$this->logger->error('Could not load token scope provider: ' . $e->getMessage(), [
					'exception' => $e,
					'app' => $registration->getAppId(),
				]);
			}
		}

		return $tokenScopes;
	}
}
