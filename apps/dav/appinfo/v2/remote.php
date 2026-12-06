<?php

use OCA\DAV\Server;
use OCP\IRequest;

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */
// no php execution timeout for webdav
if (!str_contains(@ini_get('disable_functions'), 'set_time_limit')) {
	@set_time_limit(0);
}
ignore_user_abort(true);

// Turn off output buffering to prevent memory problems
while (ob_get_level()) {
	ob_end_clean();
}

$request = \OCP\Server::get(IRequest::class);
/** @var string $baseuri defined in remote.php */
$server = new Server($request, $baseuri);
if ($request->getHeader('X-NC-Operation-Queue') === '1' && \OCP\Server::get(\OCP\App\IAppManager::class)->isEnabledForUser('files')) {
	\OCP\Server::get(\OCA\Files\Service\DavFileOperationQueue::class)->register($server->server);
}
$server->exec();
