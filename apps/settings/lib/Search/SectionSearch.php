<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\Search;

use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;
use OCP\Settings\IIconSection;
use OCP\Settings\IManager;

class SectionSearch implements IProvider {

	public function __construct(
		protected IManager $settingsManager,
		protected IGroupManager $groupManager,
		protected IURLGenerator $urlGenerator,
		protected IL10N $l,
	) {
	}

	/**
	 * @inheritDoc
	 */
	#[\Override]
	public function getId(): string {
		return 'settings';
	}

	/**
	 * @inheritDoc
	 */
	#[\Override]
	public function getName(): string {
		return $this->l->t('Settings');
	}

	/**
	 * @inheritDoc
	 */
	#[\Override]
	public function getOrder(string $route, array $routeParameters): int {
		if ($route === 'settings.PersonalSettings.index' || $route === 'settings.AdminSettings.index') {
			return -1;
		}
		// At the very bottom
		return 500;
	}

	/**
	 * @inheritDoc
	 */
	#[\Override]
	public function search(IUser $user, ISearchQuery $query): SearchResult {
		$isAdmin = $this->groupManager->isAdmin($user->getUID());

		$result = $this->searchSections(
			$query,
			$this->settingsManager->getPersonalSections(),
			$isAdmin ? $this->l->t('Personal') : '',
			'settings.PersonalSettings.index',
			fn (IIconSection $section): bool => !empty($this->settingsManager->getPersonalSettings($section->getID())),
		);

		if ($isAdmin) {
			$result = array_merge($result, $this->searchSections(
				$query,
				$this->settingsManager->getAdminSections(),
				$this->l->t('Administration'),
				'settings.AdminSettings.index',
				fn (IIconSection $section): bool => !empty($this->settingsManager->getAllowedAdminSettings($section->getID(), $user)),
			));
		}

		return SearchResult::complete(
			$this->l->t('Settings'),
			$result
		);
	}

	/**
	 * @param ISearchQuery $query
	 * @param IIconSection[][] $sections
	 * @param string $subline
	 * @param string $routeName
	 * @param \Closure(IIconSection): bool $hasSettings Expensive, so only called for sections matching the query
	 * @return SearchResultEntry[]
	 */
	private function searchSections(ISearchQuery $query, array $sections, string $subline, string $routeName, \Closure $hasSettings): array {
		$result = [];
		foreach ($sections as $priority => $sectionsByPriority) {
			foreach ($sectionsByPriority as $section) {
				if (
					stripos($section->getName(), $query->getTerm()) === false
					&& stripos($section->getID(), $query->getTerm()) === false
				) {
					continue;
				}

				if (!$hasSettings($section)) {
					continue;
				}

				// The section's own icon, or a generic cog fallback.
				$icon = $section->getIcon();
				if ($icon === '') {
					$icon = $this->urlGenerator->imagePath('settings', 'settings.svg');
				}

				$result[] = new SearchResultEntry(
					'',
					$section->getName(),
					$subline,
					$this->urlGenerator->linkToRouteAbsolute($routeName, ['section' => $section->getID()]),
					$icon,
				);
			}
		}

		return $result;
	}
}
