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
	/** @var array<string, true> stylesheets appended from the assets manifest, relative to the server root */
	protected array $manifestCss = [];
	/** @var array<string, true> script slots that resolved to a dist entry */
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
		// dist entry go here, a script without one has no stylesheets
		if ($parts[1] === 'js') {
			if ($this->appendEntryCss($entry)) {
				$this->resolvedScriptSlots[$resource] = true;
			}
			return;
		}

		if ($this->appendIfExist($this->serverroot, $resource . '.css')
			|| $this->appendIfExist($this->serverroot, 'core/' . $resource . '.css')
			|| $this->appendEntryCss($entry)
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
	 * Append the stylesheets of a dist entry: those of its import closure from
	 * the assets manifest, each only once per page, or the generated
	 * entry-point css when the manifest does not cover the entry.
	 *
	 * @param string $entry entry name without extension, e.g. 'files-main'
	 * @return bool whether the entry exists
	 */
	protected function appendEntryCss(string $entry): bool {
		$closure = $this->assetsManifest->resolveEntry($this->getAssetsManifestPath(), $entry . '.mjs');
		if ($closure === null) {
			return $this->appendIfExist($this->serverroot, 'dist/' . $entry . '.css');
		}

		foreach ($closure['css'] as $css) {
			$file = 'dist/' . $css;
			if (!isset($this->manifestCss[$file])) {
				$this->manifestCss[$file] = true;
				$this->append($this->serverroot, $file, null, false);
			}
		}
		return true;
	}

	/**
	 * Whether a located stylesheet comes from the assets manifest. Its name is
	 * content-hashed, and its URL must match the one Vite's runtime preloader
	 * computes, so it must not get a version suffix.
	 */
	public function isManifestCss(string $file): bool {
		return isset($this->manifestCss[$file]);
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
