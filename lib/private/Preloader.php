<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC;

/**
 * Loads the classes that most requests need into the shared memory of OPcache
 *
 * This class is used before the autoloader is available, so it can not depend on other classes.
 */
final class Preloader {
	/** Name of a class that only exists if PHP was started with lib/preload.php */
	private const string MARKER = 'OC\PreloadedCode';

	/**
	 * Apps are not part of the list, because their classes would exist even if the app is disabled.
	 */
	private const array INCLUDED_PREFIXES = [
		'NCU\\',
		'OC\\',
		'OCP\\',
		'OC_',
		'Doctrine\\Common\\',
		'Doctrine\\DBAL\\',
		'Icewind\\Streams\\',
		'Psr\\',
		'Sabre\\',
		'Symfony\\Component\\EventDispatcher\\',
		'Symfony\\Component\\Routing\\',
		'Symfony\\Contracts\\EventDispatcher\\',
	];

	/** Code that web requests do not need or that has optional dependencies */
	private const array EXCLUDED_PREFIXES = [
		'OC\\Console\\',
		'OC\\Core\\Command\\',
		'OC\\Core\\Migrations\\',
		'OC\\Migration\\',
		'OC\\Repair\\',
		'OC\\Setup\\',
		'OC\\Updater\\',
		'OCP\\Migration\\',
		'Doctrine\\Common\\Lexer\\',
		'Doctrine\\DBAL\\Tools\\',
		'Psr\\Cache\\',
		'Psr\\Http\\Message\\',
		'Symfony\\Component\\EventDispatcher\\Debug\\',
		'Symfony\\Component\\EventDispatcher\\DependencyInjection\\',
		'Symfony\\Component\\Routing\\Annotation\\',
		'Symfony\\Component\\Routing\\Attribute\\',
		'Symfony\\Component\\Routing\\DependencyInjection\\',
		'Symfony\\Component\\Routing\\Loader\\',
	];

	/**
	 * Classes that depend on other packages, or whose file does more than declaring classes:
	 * preloading does not execute other statements, so they would be missing
	 */
	private const array EXCLUDED_CLASSES = [
		'OC\\Authentication\\WebAuthn\\CredentialRepository',
		'OC\\Files\\ObjectStore\\S3Signature',
		'OC\\Files\\ObjectStore\\Swift',
		'OC\\Files\\ObjectStore\\SwiftV2CachingAuthService',
		'OC\\Http\\Client\\SizeLimitedSink',
		'OC\\Image',
		'OC\\Repair',
		'OCP\\Image',
		'OCP\\Template',
		'Symfony\\Component\\Routing\\Matcher\\ExpressionLanguageProvider',
	];

	/**
	 * Entry point for lib/preload.php
	 */
	public static function preload(string $serverRoot): void {
		foreach (self::getFiles($serverRoot) as $file) {
			opcache_compile_file($file);
		}

		// Constants and static properties are lost after preloading, only the names of classes stay
		class_alias(self::class, self::MARKER);
		class_alias(self::class, self::getVersionMarker($serverRoot));
	}

	/**
	 * Whether PHP was started with the preloaded classes of another version or another installation
	 */
	public static function hasForeignCode(string $serverRoot): bool {
		return class_exists(self::MARKER, false)
			&& !class_exists(self::getVersionMarker($serverRoot), false);
	}

	/**
	 * @return list<string>
	 */
	public static function getFiles(string $serverRoot): array {
		$classMap = array_merge(
			require $serverRoot . '/3rdparty/composer/autoload_classmap.php',
			require $serverRoot . '/lib/composer/composer/autoload_classmap.php',
		);

		$files = [];
		foreach ($classMap as $class => $file) {
			if ($class !== self::class
				&& self::hasPrefix($class, self::INCLUDED_PREFIXES)
				&& !self::hasPrefix($class, self::EXCLUDED_PREFIXES)
				&& !in_array($class, self::EXCLUDED_CLASSES, true)) {
				$files[$file] = true;
			}
		}
		return array_keys($files);
	}

	/**
	 * @param list<string> $prefixes
	 */
	private static function hasPrefix(string $class, array $prefixes): bool {
		foreach ($prefixes as $prefix) {
			if (str_starts_with($class, $prefix)) {
				return true;
			}
		}
		return false;
	}

	private static function getVersionMarker(string $serverRoot): string {
		// Including version.php would preload it, and then a new version would never be noticed
		return self::MARKER . '_' . md5($serverRoot . (string)file_get_contents($serverRoot . '/version.php'));
	}
}
