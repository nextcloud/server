<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC;

use OC\Route\Router;
use OC\Security\CSRF\CsrfTokenManager;
use OCA\Theming\ThemingDefaults;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use OCP\Authentication\IApacheBackend;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\INavigationManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use OCP\User\Backend\ICustomLogout;
use Override;
use RuntimeException;

class URLGenerator implements IURLGenerator {
	/** @var non-empty-string|null $baseUrl */
	private ?string $baseUrl = null;
	private ?IAppManager $appManager = null;
	private ?INavigationManager $navigationManager = null;
	/** @var array<string, string>|null $imagePaths Kept for the whole request, on the command line until the cache was cleared */
	private ?array $imagePaths = null;
	private string $imagePathsKey = '';

	public function __construct(
		private readonly IConfig $config,
		public IUserSession $userSession,
		private readonly ICacheFactory $cacheFactory,
		private readonly IRequest $request,
		private readonly Router $router,
	) {
	}

	private function getAppManager(): IAppManager {
		if ($this->appManager !== null) {
			return $this->appManager;
		}
		$this->appManager = Server::get(IAppManager::class);
		return $this->appManager;
	}

	private function getNavigationManager(): INavigationManager {
		if ($this->navigationManager !== null) {
			return $this->navigationManager;
		}
		$this->navigationManager = Server::get(INavigationManager::class);
		return $this->navigationManager;
	}

	#[\Override]
	public function linkToRoute(string $routeName, array $arguments = []): string {
		return $this->router->generate($routeName, $arguments);
	}

	#[\Override]
	public function linkToRouteAbsolute(string $routeName, array $arguments = []): string {
		return $this->getAbsoluteURL($this->linkToRoute($routeName, $arguments));
	}

	#[\Override]
	public function linkToOCSRouteAbsolute(string $routeName, array $arguments = []): string {
		// Returns `/subfolder/index.php/ocsapp/…` with `'htaccess.IgnoreFrontController' => false` in config.php
		// And `/subfolder/ocsapp/…` with `'htaccess.IgnoreFrontController' => true` in config.php
		$route = $this->router->generate('ocs.' . $routeName, $arguments, false);

		// Cut off `/subfolder`
		if (\OC::$WEBROOT !== '' && str_starts_with($route, \OC::$WEBROOT)) {
			$route = substr($route, \strlen(\OC::$WEBROOT));
		}

		if (str_starts_with($route, '/index.php/')) {
			$route = substr($route, 10);
		}

		// Remove `ocsapp/` bit
		$route = substr($route, 7);
		// Prefix with ocs/v2.php endpoint
		$route = '/ocs/v2.php' . $route;

		// Turn into an absolute URL
		return $this->getAbsoluteURL($route);
	}

	#[\Override]
	public function linkTo(string $appName, string $file, array $args = []): string {
		$frontControllerActive = ($this->config->getSystemValueBool('htaccess.IgnoreFrontController', false) || getenv('front_controller_active') === 'true');

		if ($appName !== '') {
			$app_path = $this->getAppManager()->getAppPath($appName);
			// Check if the app is in the app folder
			if (file_exists($app_path . '/' . $file)) {
				if (str_ends_with($file, 'php')) {
					$urlLinkTo = \OC::$WEBROOT . '/index.php/apps/' . $appName;
					if ($frontControllerActive) {
						$urlLinkTo = \OC::$WEBROOT . '/apps/' . $appName;
					}
					$urlLinkTo .= ($file !== 'index.php') ? '/' . $file : '';
				} else {
					$urlLinkTo = $this->getAppManager()->getAppWebPath($appName) . '/' . $file;
				}
			} else {
				$urlLinkTo = \OC::$WEBROOT . '/' . $appName . '/' . $file;
			}
		} else {
			if (file_exists(\OC::$SERVERROOT . '/core/' . $file)) {
				$urlLinkTo = \OC::$WEBROOT . '/core/' . $file;
			} else {
				if ($frontControllerActive && $file === 'index.php') {
					$urlLinkTo = \OC::$WEBROOT . '/';
				} else {
					$urlLinkTo = \OC::$WEBROOT . '/' . $file;
				}
			}
		}

		if ($args && $query = http_build_query($args, '', '&')) {
			$urlLinkTo .= '?' . $query;
		}

		return $urlLinkTo;
	}

	/**
	 * All known image paths are one cache entry, as every page needs dozens of them.
	 */
	private function getImagePathCache(): ICache {
		return $this->cacheFactory->createDistributed('imagePath-' . md5($this->getBaseUrl()) . '-');
	}

	/**
	 * Load the known image paths, unless the ones of the current cache entry are already loaded.
	 * The entry gets a new name whenever the cache was cleared, so nothing reads
	 * what a request that is still running adds to the old entry.
	 */
	private function loadImagePaths(): void {
		$cache = $this->getImagePathCache();
		$key = $cache->get('key') ?: '';
		if ($key === '') {
			$key = 'paths-' . bin2hex(random_bytes(8));
			$cache->set('key', $key);
		}
		if ($key !== $this->imagePathsKey) {
			$this->imagePaths = $cache->get($key) ?: [];
			$this->imagePathsKey = $key;
		}
	}

	#[\Override]
	public function imagePath(string $appName, string $file): string {
		$cacheKey = $appName . '-' . $file;
		if ($this->imagePaths === null || \OC::$CLI) {
			$this->loadImagePaths();
		}
		if (isset($this->imagePaths[$cacheKey])) {
			return $this->imagePaths[$cacheKey];
		}

		// Read the selected theme from the config file
		$theme = \OC_Util::getTheme();

		//if a theme has a png but not an svg always use the png
		$basename = substr(basename($file), 0, -4);

		try {
			if ($appName === 'core' || $appName === '') {
				$appName = 'core';
				$appPath = false;
			} else {
				$appPath = $this->getAppManager()->getAppPath($appName);
			}
		} catch (AppPathNotFoundException $e) {
			throw new RuntimeException('image not found: image: ' . $file . ' webroot: ' . \OC::$WEBROOT . ' serverroot: ' . \OC::$SERVERROOT);
		}

		// Check if the app is in the app folder
		$path = '';
		$themingEnabled = $this->config->getSystemValueBool('installed', false) && $this->getAppManager()->isEnabledForUser('theming');
		$themingImagePath = false;
		if ($themingEnabled) {
			$themingDefaults = Server::get('ThemingDefaults');
			if ($themingDefaults instanceof ThemingDefaults) {
				$themingImagePath = $themingDefaults->replaceImagePath($appName, $file);
			}
		}

		if (file_exists(\OC::$SERVERROOT . "/themes/$theme/apps/$appName/img/$file")) {
			$path = \OC::$WEBROOT . "/themes/$theme/apps/$appName/img/$file";
		} elseif (!file_exists(\OC::$SERVERROOT . "/themes/$theme/apps/$appName/img/$basename.svg")
			&& file_exists(\OC::$SERVERROOT . "/themes/$theme/apps/$appName/img/$basename.png")) {
			$path = \OC::$WEBROOT . "/themes/$theme/apps/$appName/img/$basename.png";
		} elseif (!empty($appName) && file_exists(\OC::$SERVERROOT . "/themes/$theme/$appName/img/$file")) {
			$path = \OC::$WEBROOT . "/themes/$theme/$appName/img/$file";
		} elseif (!empty($appName) && (!file_exists(\OC::$SERVERROOT . "/themes/$theme/$appName/img/$basename.svg")
			&& file_exists(\OC::$SERVERROOT . "/themes/$theme/$appName/img/$basename.png"))) {
			$path = \OC::$WEBROOT . "/themes/$theme/$appName/img/$basename.png";
		} elseif (file_exists(\OC::$SERVERROOT . "/themes/$theme/core/img/$file")) {
			$path = \OC::$WEBROOT . "/themes/$theme/core/img/$file";
		} elseif (!file_exists(\OC::$SERVERROOT . "/themes/$theme/core/img/$basename.svg")
			&& file_exists(\OC::$SERVERROOT . "/themes/$theme/core/img/$basename.png")) {
			$path = \OC::$WEBROOT . "/themes/$theme/core/img/$basename.png";
		} elseif ($themingEnabled && $themingImagePath) {
			$path = $themingImagePath;
		} elseif ($appPath && file_exists($appPath . "/img/$file")) {
			$path = $this->getAppManager()->getAppWebPath($appName) . "/img/$file";
		} elseif ($appPath && !file_exists($appPath . "/img/$basename.svg")
			&& file_exists($appPath . "/img/$basename.png")) {
			$path = $this->getAppManager()->getAppWebPath($appName) . "/img/$basename.png";
		} elseif (!empty($appName) && file_exists(\OC::$SERVERROOT . "/$appName/img/$file")) {
			$path = \OC::$WEBROOT . "/$appName/img/$file";
		} elseif (!empty($appName) && (!file_exists(\OC::$SERVERROOT . "/$appName/img/$basename.svg")
				&& file_exists(\OC::$SERVERROOT . "/$appName/img/$basename.png"))) {
			$path = \OC::$WEBROOT . "/$appName/img/$basename.png";
		} elseif (file_exists(\OC::$SERVERROOT . "/core/img/$file")) {
			$path = \OC::$WEBROOT . "/core/img/$file";
		} elseif (!file_exists(\OC::$SERVERROOT . "/core/img/$basename.svg")
			&& file_exists(\OC::$SERVERROOT . "/core/img/$basename.png")) {
			$path = \OC::$WEBROOT . "/themes/$theme/core/img/$basename.png";
		}

		if ($path !== '') {
			$this->imagePaths[$cacheKey] = $path;
			$cache = $this->getImagePathCache();
			$cache->set($this->imagePathsKey, [$cacheKey => $path] + ($cache->get($this->imagePathsKey) ?: []));
			return $path;
		}

		throw new RuntimeException('image not found: image:' . $file . ' webroot:' . \OC::$WEBROOT . ' serverroot:' . \OC::$SERVERROOT);
	}

	#[\Override]
	public function getAbsoluteURL(string $url): string {
		$separator = str_starts_with($url, '/') ? '' : '/';

		if (\OC::$CLI && !\defined('PHPUNIT_RUN')) {
			return rtrim($this->config->getSystemValueString('overwrite.cli.url'), '/') . '/' . ltrim($url, '/');
		}
		// The Nextcloud web root could already be prepended.
		if (\OC::$WEBROOT !== '' && str_starts_with($url, \OC::$WEBROOT)) {
			$url = substr($url, \strlen(\OC::$WEBROOT));
		}

		return $this->getBaseUrl() . $separator . $url;
	}

	#[\Override]
	public function linkToDocs(string $key): string {
		$theme = Server::get('ThemingDefaults');
		return $theme->buildDocLinkToKey($key);
	}

	#[\Override]
	public function linkToDefaultPageUrl(): string {
		// Deny the redirect if the URL contains a @
		// This prevents unvalidated redirects like ?redirect_url=:user@domain.com
		if (isset($_REQUEST['redirect_url']) && !str_contains($_REQUEST['redirect_url'], '@')) {
			return $this->getAbsoluteURL(urldecode($_REQUEST['redirect_url']));
		}

		$defaultPage = $this->config->getAppValue('core', 'defaultpage');
		if ($defaultPage) {
			return $this->getAbsoluteURL($defaultPage);
		}

		$entryId = $this->getNavigationManager()->getDefaultEntryIdForUser();
		$entry = $this->getNavigationManager()->get($entryId);
		$href = (string)$entry['href'];
		if ($href === '') {
			throw new \InvalidArgumentException('Default navigation entry is missing href: ' . $entryId);
		}

		if (str_starts_with($href, $this->getBaseUrl())) {
			return $href;
		}

		if (str_starts_with($href, '/index.php/') && ($this->config->getSystemValueBool('htaccess.IgnoreFrontController', false) || getenv('front_controller_active') === 'true')) {
			$href = substr($href, 10);
		}

		return $this->getAbsoluteURL($href);
	}

	#[\Override]
	public function getBaseUrl(): string {
		// BaseUrl can be equal to 'http(s)://' during the first steps of the initial setup.
		if ($this->baseUrl === null || $this->baseUrl === 'http://' || $this->baseUrl === 'https://') {
			$this->baseUrl = $this->request->getServerProtocol() . '://' . $this->request->getServerHost() . \OC::$WEBROOT;
		}
		return $this->baseUrl;
	}

	#[\Override]
	public function getWebroot(): string {
		return \OC::$WEBROOT;
	}

	#[Override]
	public function linkToRemote(string $service): string {
		$remoteBase = $this->linkTo('', 'remote.php') . '/' . $service;
		return $this->getAbsoluteURL(
			$remoteBase . (($service[strlen($service) - 1] !== '/') ? '/' : '')
		);
	}

	#[Override]
	public function getLogoutUrl(): string {
		$apacheBackend = null;
		foreach (Server::get(IUserManager::class)->getBackends() as $backend) {
			if ($backend instanceof IApacheBackend) {
				if ($backend->isSessionActive()) {
					$apacheBackend = $backend;
					break;
				}
			}
		}

		if ($apacheBackend) {
			return $apacheBackend->getLogoutUrl();
		}

		$user = $this->userSession->getUser();
		if ($user instanceof IUser) {
			$backend = $user->getBackend();
			if ($backend instanceof ICustomLogout) {
				$logoutUrl = $backend->getLogoutUrl();
				if ($logoutUrl !== '') {
					return $logoutUrl;
				}
			}
		}

		$logoutUrl = $this->linkToRoute('core.login.logout');
		$logoutUrl .= '?requesttoken=' . urlencode(Server::get(CsrfTokenManager::class)->getToken()->getEncryptedValue());

		return $logoutUrl;
	}
}
