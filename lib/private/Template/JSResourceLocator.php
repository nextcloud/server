<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Template;

use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

class JSResourceLocator extends ResourceLocator {
	/** @var array<string, true> web paths of modulepreload targets collected from manifests */
	protected array $manifestPreloads = [];

	public function __construct(
		LoggerInterface $logger,
		IConfig $config,
		protected JSCombiner $jsCombiner,
		protected IAppManager $appManager,
		protected AssetsManifest $assetsManifest,
	) {
		parent::__construct($logger, $config);
	}

	/**
	 * Modulepreload targets collected from the assets manifest while resolving
	 * scripts: the first-level imports of the resolved entries, except the
	 * page's own scripts, which their script tags load. Paths are web root
	 * relative (e.g. dist/...).
	 *
	 * @return list<string>
	 */
	public function getManifestPreloads(): array {
		$scripts = array_column($this->resources, 2);
		return array_values(array_diff(array_keys($this->manifestPreloads), $scripts));
	}

	#[\Override]
	public function doFind(string $resource): void {
		$theme_dir = 'themes/' . $this->theme . '/';

		// Extracting the appId and the script file name
		[$app] = explode('/', $resource, 2);
		$scriptName = basename($resource);
		// Get the app root path
		$appRoot = $this->serverroot . '/apps/';
		$appWebRoot = null;
		try {
			// We need the dir name as getAppPath appends the appid
			$appRoot = dirname($this->appManager->getAppPath($app));
			// Only do this if $app_path is set, because an empty argument to realpath gets turned into cwd.
			if ($appRoot) {
				// Handle symlinks
				$appRoot = realpath($appRoot);
			}
			// Get the app webroot
			$appWebRoot = dirname($this->appManager->getAppWebPath($app));
		} catch (AppPathNotFoundException $e) {
			// ignore
		}

		if (str_contains($resource, '/l10n/')) {
			// For language files we try to load them all, so themes can overwrite
			// single l10n strings without having to translate all of them.
			$found = $this->appendScriptIfExist($this->serverroot, 'core/' . $resource)
				|| $this->appendScriptIfExist($this->serverroot, $theme_dir . 'core/' . $resource)
				|| $this->appendScriptIfExist($this->serverroot, $resource)
				|| $this->appendScriptIfExist($this->serverroot, $theme_dir . $resource)
				|| $this->appendScriptIfExist($appRoot, $resource, $appWebRoot)
				|| $this->appendScriptIfExist($this->serverroot, $theme_dir . 'apps/' . $resource);

			if ($found) {
				return;
			}
		} elseif ($this->appendScriptIfExist($this->serverroot, $theme_dir . 'apps/' . $resource)
			|| $this->appendScriptIfExist($this->serverroot, $theme_dir . $resource)
			|| $this->appendScriptIfExist($this->serverroot, $resource)
			|| $this->appendScriptIfExist($this->serverroot, $theme_dir . "dist/$app-$scriptName")
			|| $this->appendFromManifest($app . '-' . $scriptName . '.mjs')
			|| $this->appendScriptIfExist($this->serverroot, "dist/$app-$scriptName")
			|| $this->appendScriptIfExist($appRoot, $resource, $appWebRoot)
			|| $this->cacheAndAppendCombineJsonIfExist($this->serverroot, $resource . '.json')
			|| $this->cacheAndAppendCombineJsonIfExist($appRoot, $resource . '.json', $app)
			|| $this->appendScriptIfExist($this->serverroot, $theme_dir . 'core/' . $resource)
			|| $this->appendScriptIfExist($this->serverroot, 'core/' . $resource)
			|| $this->appendScriptIfExist($this->serverroot, $theme_dir . "dist/core-$scriptName")
			|| $this->appendFromManifest('core-' . $scriptName . '.mjs')
			|| $this->appendScriptIfExist($this->serverroot, "dist/core-$scriptName")
			|| $this->cacheAndAppendCombineJsonIfExist($this->serverroot, 'core/' . $resource . '.json')
		) {
			return;
		}

		// missing translations files will be ignored
		if (str_contains($resource, '/l10n/')) {
			return;
		}

		$this->logger->error('Could not find resource {resource} to load', [
			'resource' => $resource . '.js',
			'app' => 'jsresourceloader',
		]);
	}

	#[\Override]
	public function doFindTheme(string $resource): void {
	}

	/**
	 * Try to find ES6 script file (`.mjs`) with fallback to plain javascript (`.js`)
	 * @see appendIfExist()
	 */
	protected function appendScriptIfExist(string $root, string $file, ?string $webRoot = null): bool {
		if (!$this->appendIfExist($root, $file . '.mjs', $webRoot)) {
			return $this->appendIfExist($root, $file . '.js', $webRoot);
		}
		return true;
	}

	/**
	 * Resolve a dist entry through the server assets manifest and append it,
	 * collecting its preloads. Its stylesheets are emitted by the
	 * CSSResourceLocator at the style slot Util::addScript() reserved.
	 * Returns false when no manifest covers the entry, so the caller falls
	 * back to the regular file probes.
	 */
	protected function appendFromManifest(string $entryFile): bool {
		$closure = $this->assetsManifest->resolveEntry($this->getAssetsManifestPath(), $entryFile);
		if ($closure === null) {
			return false;
		}

		$this->append($this->serverroot, 'dist/' . $entryFile, null, false);
		foreach ($closure['preloads'] as $preload) {
			$this->manifestPreloads['dist/' . $preload] = true;
		}
		return true;
	}

	protected function cacheAndAppendCombineJsonIfExist(string $root, string $file, string $app = 'core'): bool {
		if (is_file($root . '/' . $file)) {
			if ($this->jsCombiner->process($root, $file, $app)) {
				$this->append($this->serverroot, $this->jsCombiner->getCachedJS($app, $file), null, false);
			} else {
				// Add all the files from the json
				$files = $this->jsCombiner->getContent($root, $file);
				$app_url = null;
				try {
					$app_url = $this->appManager->getAppWebPath($app);
				} catch (AppPathNotFoundException) {
					// pass
				}

				foreach ($files as $jsFile) {
					$this->append($root, $jsFile, $app_url);
				}
			}
			return true;
		}

		return false;
	}
}
