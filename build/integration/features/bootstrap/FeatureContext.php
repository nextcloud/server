<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
use Behat\Behat\Context\Context;

require __DIR__ . '/autoload.php';

/**
 * Features context.
 */
class FeatureContext implements Context {
	use AppConfiguration;
	use OccRunner;
	use ContactsMenu;
	use ExternalStorage;
	use Search;
	use WebDav;
	use Trashbin;
	use TwoFactorAuth;

	protected function resetAppConfigs(): void {
		$this->deleteServerConfig('bruteForce', 'whitelist_0');
		$this->deleteServerConfig('bruteForce', 'whitelist_1');
		$this->deleteServerConfig('bruteforcesettings', 'apply_allowlist_to_ratelimit');
		$this->deleteServerConfig('core', 'shareapi_exclude_groups');
		$this->deleteServerConfig('core', 'shareapi_exclude_groups_list');
		$this->deleteServerConfig('core', 'shareapi_enabled');
		$this->deleteServerConfig('core', 'shareapi_allow_resharing');
		$this->deleteServerConfig('core', 'shareapi_only_share_with_group_members');
		$this->deleteServerConfig('dav', 'system_addressbook_exposed');
	}
}
