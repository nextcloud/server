<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** @var array{scripts?: array<string, mixed>}|false $status */
$status = opcache_get_status(true);
if ($status === false) {
	return;
}

// Drop only scripts that changed since they were cached, so the rest of the cache stays warm.
// Config files are forced because occ may rewrite them within the same second.
foreach (array_keys($status['scripts'] ?? []) as $script) {
	opcache_invalidate($script, str_ends_with($script, 'config.php'));
}
