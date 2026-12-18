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

class CSSResourceLocator extends ResourceLocator {
	/** @var array<string, true> absolute paths of the stylesheets appended from assets manifests */
	protected array $manifestCss = [];
	/** @var array<string, true> generated entry-point stylesheets appended without a manifest */
	protected array $entryCss = [];
	/** @var array<string, true> script slots that resolved to a build entry */
	protected array $resolvedScriptSlots = [];
	/** @var array<string, true> style resources already looked up in the theme */
	protected array $themeLookups = [];

	public function __construct(
		LoggerInterface $logger,
		IConfig $config,
		protected IAppManager $appManager,
		protected AssetsManifest $assetsManifest,
	) {
		parent::__construct($logger, $config);
	}

	#[\Override]
	public function doFind(string $resource): void {
		$parts = explode('/', $resource);
		if (count($parts) < 2) {
			return;
		}
		$app = $parts[0];
		$filename = $parts[array_key_last($parts)];
		$entry = $app . '-' . $filename;

		// Slot reserved by Util::addScript(): the stylesheets of the script's
		// build entry go here, a script without one has no stylesheets
		if ($parts[1] === 'js') {
			if ($this->appendEntryCss($entry) || $this->appendAppEntryCss($app, $resource)) {
				$this->resolvedScriptSlots[$resource] = true;
			}
			return;
		}

		if ($this->appendIfExist($this->serverroot, $resource . '.css')
			|| $this->appendIfExist($this->serverroot, 'core/' . $resource . '.css')
			|| $this->appendEntryCss($entry)
			|| ($parts[1] === 'css' && $this->appendAppEntryCss($app, $app . '/js/' . implode('/', array_slice($parts, 2))))
		) {
			return;
		}
		try {
			$app_path = $this->appManager->getAppPath($app);
			$app_url = $this->appManager->getAppWebPath($app);
		} catch (AppPathNotFoundException $e) {
			$this->logger->error('Could not find resource {resource} to load', [
				'resource' => $resource . '.css',
				'app' => 'cssresourceloader',
				'exception' => $e,
			]);
			return;
		}

		// Account for the possibility of having symlinks in app path. Doing
		// this here instead of above as an empty argument to realpath gets
		// turned into cwd.
		$app_path = realpath($app_path);

		$this->append($app_path, join('/', array_slice($parts, 1)) . '.css', $app_url);
	}

	/**
	 * Append the stylesheets of a server dist entry: those of its import
	 * closure from the assets manifest, or the generated entry-point css when
	 * the manifest does not cover the entry. Each only once per page.
	 *
	 * @param string $entry entry name without extension, e.g. 'files-main'
	 * @return bool whether the entry exists
	 */
	protected function appendEntryCss(string $entry): bool {
		if ($this->appendManifestCss($this->getAssetsManifestPath(), $this->serverroot, 'dist/', $entry . '.mjs')) {
			return true;
		}

		// the script slot and Util::addStyle() of the same entry resolve to the same file
		$file = 'dist/' . $entry . '.css';
		if (isset($this->entryCss[$file])) {
			return true;
		}
		if ($this->appendIfExist($this->serverroot, $file)) {
			$this->entryCss[$file] = true;
			return true;
		}
		return false;
	}

	/**
	 * Append the stylesheets of an app entry from the app's assets manifest
	 *
	 * @param string $script script resource of the entry, e.g. 'myapp/js/myapp-main'
	 * @return bool whether the app's manifest covers the entry
	 */
	protected function appendAppEntryCss(string $app, string $script): bool {
		try {
			$appPath = realpath($this->appManager->getAppPath($app));
			$appUrl = $this->appManager->getAppWebPath($app);
		} catch (AppPathNotFoundException) {
			return false;
		}
		if ($appPath === false) {
			return false;
		}
		$entryFile = substr($script, strlen($app) + 1) . '.mjs';
		return $this->appendManifestCss($this->getAppAssetsManifestPath($appPath), $appPath, '', $entryFile, $appUrl);
	}

	/**
	 * Append the stylesheets of an entry's import closure from an assets
	 * manifest, each only once per page.
	 *
	 * @param string $manifestPath absolute path of the assets manifest
	 * @param string $root root the manifest paths are appended to
	 * @param string $prefix path of the manifest's base directory within $root, e.g. 'dist/'
	 * @param string $entryFile entry output file as listed in the manifest
	 * @return bool whether the manifest covers the entry
	 */
	protected function appendManifestCss(string $manifestPath, string $root, string $prefix, string $entryFile, ?string $webRoot = null): bool {
		$closure = $this->assetsManifest->resolveEntry($manifestPath, $entryFile);
		if ($closure === null) {
			return false;
		}

		foreach ($closure['css'] as $css) {
			$file = $prefix . $css;
			if (!isset($this->manifestCss[$root . '/' . $file])) {
				$this->manifestCss[$root . '/' . $file] = true;
				$this->append($root, $file, $webRoot, false);
			}
		}
		return true;
	}

	/**
	 * Whether a located stylesheet comes from an assets manifest. Its name is
	 * content-hashed, and its URL must match the one Vite's runtime preloader
	 * computes, so it must not get a version suffix.
	 */
	public function isManifestCss(string $root, string $file): bool {
		return isset($this->manifestCss[$root . '/' . $file]);
	}

	#[\Override]
	public function doFindTheme(string $resource): void {
		$parts = explode('/', $resource);
		if (count($parts) > 1 && $parts[1] === 'js') {
			// theme overrides of an entry's stylesheet are keyed by its style resource
			if (!isset($this->resolvedScriptSlots[$resource])) {
				return;
			}
			$parts[1] = 'css';
			$resource = implode('/', $parts);
		}
		if (isset($this->themeLookups[$resource])) {
			return;
		}
		$this->themeLookups[$resource] = true;

		$theme_dir = 'themes/' . $this->theme . '/';
		$this->appendIfExist($this->serverroot, $theme_dir . 'apps/' . $resource . '.css')
			|| $this->appendIfExist($this->serverroot, $theme_dir . $resource . '.css')
			|| $this->appendIfExist($this->serverroot, $theme_dir . 'core/' . $resource . '.css');
	}

	#[\Override]
	public function append(string $root, string $file, ?string $webRoot = null, bool $throw = true, bool $scss = false): void {
		if (!$scss) {
			parent::append($root, $file, $webRoot, $throw);
		} else {
			if ($webRoot === null || $webRoot === '') {
				$webRoot = $this->findWebRoot($root);

				if ($webRoot === null) {
					$webRoot = '';
					$this->logger->error('ResourceLocator can not find a web root (root: {root}, file: {file}, webRoot: {webRoot}, throw: {throw})', [
						'app' => 'lib',
						'root' => $root,
						'file' => $file,
						'webRoot' => $webRoot,
						'throw' => $throw ? 'true' : 'false'
					]);

					if ($throw && $root === '/') {
						throw new ResourceNotFoundException($file, $webRoot);
					}
				}
			}

			$this->resources[] = [$webRoot ?: \OC::$WEBROOT, $webRoot, $file];
		}
	}
}
