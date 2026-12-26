<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
use Behat\Behat\Context\Context;
use Behat\Hook\AfterScenario;

require __DIR__ . '/autoload.php';

/**
 * Features context.
 */
class SharingContext implements Context {
	use WebDav;
	use Trashbin;
	use AppConfiguration;
	use CommandLine;
	use Activity;

	protected function resetAppConfigs() {
		$this->deleteServerConfig('core', 'shareapi_default_permissions');
		$this->deleteServerConfig('core', 'shareapi_default_internal_expire_date');
		$this->deleteServerConfig('core', 'shareapi_internal_expire_after_n_days');
		$this->deleteServerConfig('core', 'internal_defaultExpDays');
		$this->deleteServerConfig('core', 'shareapi_enforce_links_password');
		$this->deleteServerConfig('core', 'shareapi_default_expire_date');
		$this->deleteServerConfig('core', 'shareapi_expire_after_n_days');
		$this->deleteServerConfig('core', 'link_defaultExpDays');
		$this->deleteServerConfig('core', 'shareapi_allow_federation_on_public_shares');
		$this->deleteServerConfig('files_sharing', 'outgoing_server2server_share_enabled');
		$this->deleteServerConfig('core', 'shareapi_allow_view_without_download');
		$this->deleteServerConfig('files_sharing', 'update_cutoff_time');
		$this->deleteServerConfig('core', 'shareapi_exclude_groups');
		$this->deleteServerConfig('core', 'shareapi_exclude_groups_list');
	}

	#[AfterScenario('@share_folder')]
	public function resetShareFolder(): void {
		$this->runOcc(['config:system:delete', 'share_folder']);
	}

	#[AfterScenario('@enable_share_mail')]
	public function resetEnableShareMail(): void {
		$this->runOcc(['config:system:delete', 'sharing.enable_share_mail']);
	}
}
