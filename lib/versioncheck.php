<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
// Show warning if a PHP version below 8.3 is used,
if (PHP_VERSION_ID < 80300) {
	http_response_code(500);
	echo 'This version of Nextcloud requires at least PHP 8.3<br/>';
	echo 'You are currently running ' . PHP_VERSION . '. Please update your PHP version.';
	exit(1);
}

// Show warning if >= PHP 8.7 is used as Nextcloud is not compatible with >= PHP 8.7 for now
if (PHP_VERSION_ID >= 80700) {
	http_response_code(500);
	echo 'This version of Nextcloud is not compatible with PHP>=8.7.<br/>';
	echo 'You are currently running ' . PHP_VERSION . '.';
	exit(1);
}

// Preloaded classes stay in memory until PHP is restarted, do not mix them with the files of another version
if (class_exists(\OC\Preloader::class, false) && \OC\Preloader::hasForeignCode(dirname(__DIR__))) {
	http_response_code(503);
	echo '<!DOCTYPE html><html lang="en"><head><title>PHP restart required - Nextcloud</title></head><body><main>';
	echo '<h1>PHP restart required</h1>';
	echo '<p>PHP has preloaded the code of another version or installation of Nextcloud.</p>';
	echo '<p>Please restart PHP, for example the PHP-FPM service.</p>';
	echo '</main></body></html>';
	exit(1);
}
