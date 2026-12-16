<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Nextcloud\Rector\Rector\ImportNextcloudNamesRector;
use Nextcloud\Rector\Set\NextcloudSets;
use Rector\Config\RectorConfig;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\PHPUnit\Set\PHPUnitSetList;

$nextcloudDir = dirname(__DIR__);

$config = RectorConfig::configure()
	->withPaths([
		$nextcloudDir . '/apps',
		$nextcloudDir . '/core',
		$nextcloudDir . '/ocs',
		$nextcloudDir . '/ocs-provider',
		$nextcloudDir . '/console.php',
		$nextcloudDir . '/cron.php',
		$nextcloudDir . '/index.php',
		$nextcloudDir . '/occ',
		$nextcloudDir . '/public.php',
		$nextcloudDir . '/remote.php',
		$nextcloudDir . '/status.php',
		$nextcloudDir . '/version.php',
		$nextcloudDir . '/lib/private/Share20/ProviderFactory.php',
		$nextcloudDir . '/lib/private/Template',
		$nextcloudDir . '/tests',
		// $nextcloudDir . '/config',
		// $nextcloudDir . '/lib',
		// $nextcloudDir . '/themes',
	])
	->withSkip([
		$nextcloudDir . '/apps/*/3rdparty/*',
		$nextcloudDir . '/apps/*/build/stubs/*',
		$nextcloudDir . '/apps/*/composer/*',
		$nextcloudDir . '/apps/*/config/*',
		// The mock classes are excluded, as the tests explicitly test the annotations which should not be migrated to attributes
		$nextcloudDir . '/tests/lib/AppFramework/Middleware/Mock/*',
		$nextcloudDir . '/tests/lib/AppFramework/Middleware/Security/Mock/*',
	])
	// uncomment to reach your current PHP version
	// ->withPhpSets()
	->withImportNames(importNames: false, importDocBlockNames: false, removeUnusedImports: true)
	->withRules([
		ImportNextcloudNamesRector::class,
	])
	->withTypeCoverageLevel(0)
	->withConfiguredRule(ClassPropertyAssignToConstructorPromotionRector::class, [
		'inline_public' => true,
		'rename_property' => true,
	])
	->withSets([
		NextcloudSets::NEXTCLOUD_27,
		PHPUnitSetList::COMPOSER_BASED,
	]);

/* Ignore all files ignored by git */
$ignoredEntries = shell_exec('git status --porcelain --ignored ' . escapeshellarg($nextcloudDir));
$ignoredEntries = explode("\n", $ignoredEntries);
$ignoredEntries = array_filter($ignoredEntries, static fn (string $line) => str_starts_with($line, '!! '));
$ignoredEntries = array_map(static fn (string $line) => substr($line, 3), $ignoredEntries);
$ignoredEntries = array_values($ignoredEntries);

foreach ($ignoredEntries as $ignoredEntry) {
	if (str_ends_with($ignoredEntry, '/')) {
		$config->withSkip([$ignoredEntry . '*']);
	} else {
		$config->withSkip([$ignoredEntry . '/*']);
	}
}

return $config;
