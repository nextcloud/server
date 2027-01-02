<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Optional script for the PHP setting "opcache.preload"
 *
 * PHP has to be restarted after every change of the Nextcloud code.
 */

require_once __DIR__ . '/private/Preloader.php';

\OC\Preloader::preload(dirname(__DIR__));
