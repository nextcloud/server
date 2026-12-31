<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Theming\Service;

use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Util;

class ThemeInjectionService {

	public function __construct(
		private IURLGenerator $urlGenerator,
		private ThemesService $themesService,
		private ThemeStylesheetService $themeStylesheetService,
		private IUserSession $userSession,
		private ISession $session,
		private IUserManager $userManager,
	) {
	}

	/**
	 * Inject the theme stylesheet and the theme meta headers into the rendered page
	 */
	public function injectHeaders(): void {
		Util::addHeader('link', [
			'rel' => 'stylesheet',
			'href' => $this->urlGenerator->linkToRoute('theming.Theming.getCombinedStylesheet', [
				'v' => $this->getStylesheetVersion(),
			]),
			'class' => 'theme',
		]);

		$this->addThemeMetaHeaders();
	}

	/**
	 * Get the hash of the stylesheet that the browser will receive for its session
	 *
	 * The stylesheet is requested with the session of the browser, also by pages
	 * that are rendered in incognito mode, like public shares, or for another user.
	 * While an upgrade is pending every request ignores the session.
	 */
	private function getStylesheetVersion(): string {
		if (Util::needUpgrade()) {
			return $this->themeStylesheetService->getCombinedCssHash();
		}

		$incognitoMode = $this->userSession->isIncognitoMode();
		$this->userSession->setIncognitoMode(false);
		try {
			$activeUser = $this->userSession->getUser();
			$this->userSession->setVolatileActiveUser($this->getSessionUser());
			try {
				return $this->themeStylesheetService->getCombinedCssHash();
			} finally {
				$this->userSession->setVolatileActiveUser($activeUser);
			}
		} finally {
			$this->userSession->setIncognitoMode($incognitoMode);
		}
	}

	private function getSessionUser(): ?IUser {
		$userId = $this->session->get('user_id');
		return $userId === null ? null : $this->userManager->get($userId);
	}

	/**
	 * Inject meta headers into rendered page
	 */
	private function addThemeMetaHeaders(): void {
		$metaHeaders = [];

		// Meta headers
		foreach ($this->themesService->getThemes() as $theme) {
			if (!empty($theme->getMeta())) {
				foreach ($theme->getMeta() as $meta) {
					if (!isset($meta['name']) || !isset($meta['content'])) {
						continue;
					}

					if (!isset($metaHeaders[$meta['name']])) {
						$metaHeaders[$meta['name']] = [];
					}
					$metaHeaders[$meta['name']][] = $meta['content'];
				}
			}
		}

		foreach ($metaHeaders as $name => $content) {
			Util::addHeader('meta', [
				'name' => $name,
				'content' => join(' ', array_unique($content)),
			]);
		}
	}
}
