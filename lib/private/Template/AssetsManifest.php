<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Template;

use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;

/**
 * Reads an assets-manifest.json and resolves the static import closure of an
 * entry script.
 *
 * The manifest is a bundler-independent contract: each record is keyed by its
 * source path (entries) or chunk key (chunks) and has a `file` (output path
 * relative to the build outDir), optionally `isEntry`, `imports` (record keys
 * of statically imported chunks) and `css` (output stylesheets).
 * All other fields are ignored.
 *
 * Resolved closures are cached per entry in the local cache, keyed by manifest
 * path, mtime, size and server version, so rebuilds and upgrades bust the cache.
 */
class AssetsManifest {
	protected ICache $cache;

	/** @var array<string, array<string, array>|null> manifest memoized per request, keyed by path */
	protected array $manifests = [];
	/** @var array<string, array{preloads: string[], css: string[]}|null> resolved entries memoized per request */
	protected array $resolved = [];

	public function __construct(
		ICacheFactory $cacheFactory,
		protected IConfig $config,
	) {
		$this->cache = $cacheFactory->createLocal('assets-manifest_');
	}

	/**
	 * Resolve the closure of an entry.
	 *
	 * Manifest records are keyed by their source path (entries) or chunk key
	 * (chunks), while `imports` values reference those keys — not the `file`
	 * output names. Traversal therefore goes by key, and results are reported
	 * as output files.
	 *
	 * Returns the output files of the entry's first-level static imports and
	 * of the stylesheets of its import closure, or null when the manifest or
	 * entry is missing.
	 *
	 * @param string $manifestPath absolute path of assets-manifest.json
	 * @param string $entryFile entry output file, e.g. 'files-main.mjs'
	 * @return null|array{preloads: string[], css: string[]}
	 */
	public function resolveEntry(string $manifestPath, string $entryFile): ?array {
		$memoKey = $manifestPath . ':' . $entryFile;
		if (!array_key_exists($memoKey, $this->resolved)) {
			$this->resolved[$memoKey] = $this->resolveEntryCached($manifestPath, $entryFile);
		}
		return $this->resolved[$memoKey];
	}

	/**
	 * @return null|array{preloads: string[], css: string[]}
	 */
	private function resolveEntryCached(string $manifestPath, string $entryFile): ?array {
		$versionKey = $this->versionKey($manifestPath);
		if ($versionKey === null) {
			return null;
		}
		$cacheKey = $versionKey !== '' ? $versionKey . $entryFile : null;
		if ($cacheKey !== null) {
			$cached = $this->cache->get($cacheKey);
			if (is_array($cached)) {
				return $cached;
			}
			// files that are no entry are cached as false, so looking them up
			// does not load the manifest
			if ($cached === false) {
				return null;
			}
		}

		$result = $this->resolveFromManifest($manifestPath, $entryFile);
		if ($cacheKey !== null && ($result !== null || $this->loadManifest($manifestPath) !== null)) {
			$this->cache->set($cacheKey, $result ?? false, 86400);
		}
		return $result;
	}

	/**
	 * @return null|array{preloads: string[], css: string[]}
	 */
	private function resolveFromManifest(string $manifestPath, string $entryFile): ?array {
		$manifest = $this->loadManifest($manifestPath);
		if ($manifest === null) {
			return null;
		}

		// index JS records by key and map output file back to key
		$byKey = [];
		$fileToKey = [];
		foreach ($manifest as $key => $record) {
			if (isset($record['file']) && is_string($record['file']) && preg_match('/\.m?js$/', $record['file'])) {
				$byKey[$key] = $record;
				$fileToKey[$record['file']] = $key;
			}
		}

		if (!isset($fileToKey[$entryFile])) {
			return null;
		}
		$entryKey = $fileToKey[$entryFile];

		$css = [];
		$visited = [];
		$this->collectCss($byKey, $entryKey, $visited, $css);

		// The entry's first-level static imports; the entry itself is loaded by
		// its script tag. Browsers need not fetch the imports of a preloaded
		// module (Chromium does not), so each of them gets its own preload.
		$preloads = [];
		foreach ($byKey[$entryKey]['imports'] ?? [] as $import) {
			if (is_string($import) && isset($byKey[$import])) {
				$preloads[] = $byKey[$import]['file'];
			}
		}

		return [
			'preloads' => $preloads,
			'css' => array_values($css),
		];
	}

	/**
	 * Collect the stylesheets of a chunk's static import closure in cascade
	 * order, as Vite emits them: the stylesheets of all imported chunks (depth
	 * first) before the chunk's own. Cycle-safe; a stylesheet keeps the position
	 * of its first occurrence.
	 *
	 * @param array<string, array> $byKey JS records by key
	 * @param array<string, true> $visited
	 * @param array<string, string> $css
	 */
	private function collectCss(array $byKey, string $key, array &$visited, array &$css): void {
		$visited[$key] = true;
		foreach ($byKey[$key]['imports'] ?? [] as $import) {
			if (is_string($import) && isset($byKey[$import]) && !isset($visited[$import])) {
				$this->collectCss($byKey, $import, $visited, $css);
			}
		}
		foreach ($byKey[$key]['css'] ?? [] as $cssFile) {
			if (is_string($cssFile)) {
				$css[$cssFile] = $cssFile;
			}
		}
	}

	/**
	 * Cache key prefix identifying the current manifest version: null when the
	 * manifest does not exist, empty string when caching is disabled (debug).
	 * mtime and size identify rebuilds (mtime alone collides on same-second
	 * rebuilds), the server version busts the cache on upgrades.
	 */
	private function versionKey(string $manifestPath): ?string {
		$mtime = @filemtime($manifestPath);
		$size = @filesize($manifestPath);
		if ($mtime === false || $size === false) {
			return null;
		}
		if ($this->config->getSystemValueBool('debug', false)) {
			return '';
		}
		return $manifestPath . ':' . $mtime . ':' . $size . ':' . $this->config->getSystemValueString('version', '') . ':';
	}

	/**
	 * Load and memoize a manifest; null when missing or corrupt.
	 *
	 * @return array<string, array<string, mixed>>|null
	 */
	protected function loadManifest(string $manifestPath): ?array {
		if (array_key_exists($manifestPath, $this->manifests)) {
			return $this->manifests[$manifestPath];
		}
		$manifest = null;
		$raw = @file_get_contents($manifestPath);
		if (is_string($raw)) {
			$decoded = json_decode($raw, true);
			if (is_array($decoded)) {
				$manifest = $decoded;
			}
		}
		return $this->manifests[$manifestPath] = $manifest;
	}
}
