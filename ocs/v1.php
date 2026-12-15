<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */
use OC\NavigationManager;
use OC\OCS\ApiHelper;
use OC\Route\Router;
use OC\SystemConfig;
use OC\User\LoginException;
use OCP\App\Events\AppsLoadedEvent;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\OCSController;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IRequest;
use OCP\Security\Bruteforce\MaxDelayReached;
use OCP\Server;
use OCP\Util;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

require_once __DIR__ . '/../lib/versioncheck.php';
require_once __DIR__ . '/../lib/OC.php';

\OC::boot();

\OC::handleRequests(static function (): void {
	\OC::initForRequest();
	$request = Server::get(IRequest::class);

	$serveAppApiDuringMaintenance = false;
	if (!Util::needUpgrade() && Server::get(IConfig::class)->getSystemValueBool('maintenance')) {
		$pathInfo = $request->getPathInfo();
		// AppAPI must keep serving HaRP traffic (signed OCS calls and ExApp callbacks)
		$serveAppApiDuringMaintenance
			= ($pathInfo === '/apps/app_api' || str_starts_with($pathInfo, '/apps/app_api/'))
			&& Server::get(IAppManager::class)->isEnabledForAnyone('app_api');
	}

	if ((Util::needUpgrade()
		|| (Server::get(IConfig::class)->getSystemValueBool('maintenance') && !$serveAppApiDuringMaintenance))
		&& $request->getPathInfo() !== '/core/update') {
		// since the behavior of apps or remotes are unpredictable during
		// an upgrade, return a 503 directly
		ApiHelper::respond(503, 'Service unavailable', ['X-Nextcloud-Maintenance-Mode' => '1'], 503);
		exit;
	}

	/*
	* Try the appframework routes
	*/
	try {
		$appManager = Server::get(IAppManager::class);
		$appManager->loadApps(['session']);
		$appManager->loadApps(['authentication']);
		$appManager->loadApps(['extended_authentication']);

		$request->throwDecodingExceptionIfAny();

		if ($request->getPathInfo() !== '/core/update') {
			if ($serveAppApiDuringMaintenance) {
				// loadApps() below is a no-op during maintenance, load app_api explicitly
				$appManager->loadApp('app_api');
			}
			// load all apps to get all api routes properly setup
			// FIXME: this should ideally appear after handleLogin but will cause
			// side effects in existing apps
			$appManager->loadApps();
			$userSession = Server::get(\OC\User\Session::class);
			if (!$userSession->isLoggedIn()) {
				$userSession->handleLogin($request);
			}
		} else {
			$appManager->loadApps(['core']);
		}

		// All apps are now loaded to handle the request
		Server::get(NavigationManager::class)->setup();
		Server::get(IEventDispatcher::class)->dispatchTyped(new AppsLoadedEvent());

		Server::get(Router::class)->match('/ocsapp' . $request->getRawPathInfo());
	} catch (MaxDelayReached $ex) {
		ApiHelper::respond(Http::STATUS_TOO_MANY_REQUESTS, $ex->getMessage());
	} catch (ResourceNotFoundException $e) {
		$txt = 'Invalid query, please check the syntax. API specifications are here:'
			. ' http://www.freedesktop.org/wiki/Specifications/open-collaboration-services.' . "\n";
		ApiHelper::respond(OCSController::RESPOND_NOT_FOUND, $txt);
	} catch (MethodNotAllowedException $e) {
		ApiHelper::setContentType();
		http_response_code(405);
	} catch (LoginException $e) {
		ApiHelper::respond(OCSController::RESPOND_UNAUTHORISED, 'Unauthorised');
	} catch (\Exception $e) {
		Server::get(LoggerInterface::class)->error($e->getMessage(), ['exception' => $e]);

		$txt = 'Internal Server Error' . "\n";
		try {
			if (Server::get(SystemConfig::class)->getValue('debug', false)) {
				$txt .= $e->getMessage();
			}
		} catch (\Throwable $e) {
			// Just to be save
		}
		ApiHelper::respond(OCSController::RESPOND_SERVER_ERROR, $txt);
	}
});
