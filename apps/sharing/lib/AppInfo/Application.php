<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Sharing\AppInfo;

use NCU\Sharing\Event\PostShareRecipientAddedEvent;
use NCU\Sharing\Event\PostShareSourceAddedEvent;
use NCU\Sharing\Event\PostShareStateUpdatedEvent;
use OC\Sharing\SharingManager;
use OCA\Sharing\Capabilities;
use OCA\Sharing\Listener\SendFederatedShareListener;
use OCA\Sharing\Middleware\ShareApiEnabledMiddleware;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\User\Events\BeforeUserDeletedEvent;

final class Application extends App implements IBootstrap {
	public const string APP_ID = 'sharing';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerCapability(Capabilities::class);
		$context->registerMiddleware(ShareApiEnabledMiddleware::class);

		$context->registerEventListener(BeforeUserDeletedEvent::class, SharingManager::class);
		$context->registerEventListener(PostShareStateUpdatedEvent::class, SendFederatedShareListener::class);
		$context->registerEventListener(PostShareRecipientAddedEvent::class, SendFederatedShareListener::class);
		$context->registerEventListener(PostShareSourceAddedEvent::class, SendFederatedShareListener::class);
	}

	#[\Override]
	public function boot(IBootContext $context): void {
		// Nothing to do
	}
}
