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
use Psr\Log\LoggerInterface;

class GrantableApps {
	/**
	 * Apps whose data is reached through scopes, like DAV for calendars and contacts
	 *
	 * AppAPI and Assistant hand work to ExApps, which call back as the user without the app password's scopes
	 */
	private const EXCLUDED = ['app_api', 'assistant', 'calendar', 'contacts', 'dav', 'files', 'files_sharing', 'files_trashbin', 'files_versions', 'notifications', 'sharing', 'tasks'];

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
		$appIds = $this->getAppIds();
		$tokenScopes = $this->getTokenScopes($appIds);
		foreach ($appIds as $app) {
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
	 * @param list<string> $appIds
	 * @return array<string,list<array{id:string,name:string}>>
	 */
	private function getTokenScopes(array $appIds): array {
		$context = $this->coordinator->getRegistrationContext();
		if ($context === null) {
			return [];
		}

		$tokenScopes = [];
		foreach ($context->getTokenScopeProviders() as $registration) {
			$app = $registration->getAppId();
			if (!in_array($app, $appIds, true)) {
				continue;
			}
			try {
				$scopes = Server::get($registration->getService())->getScopes();
			} catch (\Throwable $e) {
				$this->logger->error('Could not load token scope provider: ' . $e->getMessage(), [
					'exception' => $e,
					'app' => $app,
				]);
				continue;
			}

			// The prefix keeps an app from offering another app's scopes under its own name
			foreach ($scopes as $scope) {
				if (is_string($scope['id'] ?? null) && is_string($scope['name'] ?? null)) {
					$tokenScopes[$app][] = ['id' => $app . ':' . $scope['id'], 'name' => $scope['name']];
				}
			}
		}

		return $tokenScopes;
	}
}
