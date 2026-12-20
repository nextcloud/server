<?php

/**
 * SPDX-FileCopyrightText: 2016-2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\FederatedFileSharing\AppInfo;

use Closure;
use NCU\Sharing\ISharingRegistry;
use OCA\FederatedFileSharing\Listeners\LoadAdditionalScriptsListener;
use OCA\FederatedFileSharing\Notifier;
use OCA\FederatedFileSharing\OCM\CloudFederationProviderFiles;
use OCA\FederatedFileSharing\Sharing\Source\RemoteNodeShareSourceType;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Server;

class Application extends App implements IBootstrap {

	public const APP_ID = 'federatedfilesharing';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, LoadAdditionalScriptsListener::class);
		$context->registerNotifierService(Notifier::class);

		Server::get(ISharingRegistry::class)->registerSourceType(Server::get(RemoteNodeShareSourceType::class));
	}

	#[\Override]
	public function boot(IBootContext $context): void {
		$context->injectFn(Closure::fromCallable([$this, 'registerCloudFederationProvider']));
	}

	private function registerCloudFederationProvider(ICloudFederationProviderManager $manager): void {
		$fileResourceTypes = ['file', 'folder'];
		foreach ($fileResourceTypes as $type) {
			$manager->addCloudFederationProvider($type,
				'Federated Files Sharing',
				function (): CloudFederationProviderFiles {
					return Server::get(CloudFederationProviderFiles::class);
				});
		}
	}
}
