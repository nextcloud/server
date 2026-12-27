<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

require_once __DIR__ . '/versioncheck.php';
require_once __DIR__ . '/OC.php';

\OC::boot();
\OC::initForRequest();
