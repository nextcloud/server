<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\AppInfo;

use OCP\Config\Lexicon\Entry;
use OCP\Config\Lexicon\ILexicon;
use OCP\Config\Lexicon\Preset;
use OCP\Config\Lexicon\Strictness;
use OCP\Config\ValueType;

/**
 * Config Lexicon for core.
 *
 * Please Add & Manage your Config Keys in that file and keep the Lexicon up to date!
 */
class ConfigLexicon implements ILexicon {
	public const SHAREAPI_ALLOW_FEDERATION_ON_PUBLIC_SHARES = 'shareapi_allow_federation_on_public_shares';
	public const SHARE_CUSTOM_TOKEN = 'shareapi_allow_custom_tokens';
	public const SHARE_LINK_PASSWORD_DEFAULT = 'shareapi_enable_link_password_by_default';
	public const SHARE_LINK_PASSWORD_ENFORCED = 'shareapi_enforce_links_password';
	public const SHARE_LINK_EXPIRE_DATE_DEFAULT = 'shareapi_default_expire_date';
	public const SHARE_LINK_EXPIRE_DATE_ENFORCED = 'shareapi_enforce_expire_date';
	public const SHARE_LOOKUP_LABEL_SHOW_EMAIL = 'shareapi_lookup_label_show_email';
	public const USER_LANGUAGE = 'lang';
	public const OCM_DISCOVERY_ENABLED = 'ocm_discovery_enabled';
	public const DAV_REPAIR_REMOVED_BROKEN_PROPERTIES = 'dav_repair_removed_broken_properties';
	public const SHARE_REPAIR_REMOVED_TRAILING_SLASHES = 'share_repair_removed_trailing_slashes';

	public const USER_LOCALE = 'locale';
	public const USER_TIMEZONE = 'timezone';

	public const UNIFIED_SEARCH_MIN_SEARCH_LENGTH = 'unified_search_min_search_length';
	public const UNIFIED_SEARCH_MAX_RESULTS_PER_REQUEST = 'unified_search_max_results_per_request';

	public const LASTCRON_TIMESTAMP = 'lastcron';

	public const ON_DEMAND_PREVIEW_MIGRATION = 'on_demand_preview_migration';
	public const PREVIEW_MIGRATION_MAX_PARALLEL_JOBS = 'preview_migration_max_parallel_jobs';

	public const APPSTORE_LINK_SHOWN = 'appstore_link_shown';

	public const INTEGRITY_CHECK_NOTIFIED_RESULT = 'integrity_check_notified_result';

	public const OBJECTSTORE_HASHED_STORAGES = 'objectstore_hashed_storages';
	public const AUTH_TOKEN_EXPIRY_NOTIFIED = 'auth_token_expiry_notified';

	#[\Override]
	public function getStrictness(): Strictness {
		return Strictness::IGNORE;
	}

	#[\Override]
	public function getAppConfigs(): array {
		return [
			new Entry(
				key: self::SHAREAPI_ALLOW_FEDERATION_ON_PUBLIC_SHARES,
				type: ValueType::BOOL,
				defaultRaw: true,
				definition: 'adds share permission to public shares to allow adding them to your Nextcloud (federation)',
			),
			new Entry(
				key: self::SHARE_CUSTOM_TOKEN,
				type: ValueType::BOOL,
				defaultRaw: fn (Preset $p): bool => match ($p) {
					Preset::FAMILY, Preset::PRIVATE => true,
					default => false,
				},
				definition: 'Allow users to customize share URL',
				note: 'Shares with guessable tokens may be accessed easily. Shares with custom tokens will continue to be accessible after this setting has been disabled.',
			),
			new Entry(self::SHARE_LINK_PASSWORD_DEFAULT, ValueType::BOOL, false, 'Ask for a password when sharing document by default'),
			new Entry(
				key: self::SHARE_LINK_PASSWORD_ENFORCED,
				type: ValueType::BOOL,
				defaultRaw: fn (Preset $p): bool => match ($p) {
					Preset::SCHOOL, Preset::UNIVERSITY, Preset::SHARED, Preset::SMALL, Preset::MEDIUM, Preset::LARGE => true,
					default => false,
				},
				definition: 'Enforce password protection for shared documents'
			),
			new Entry(
				key: self::SHARE_LINK_EXPIRE_DATE_DEFAULT,
				type: ValueType::BOOL,
				defaultRaw: fn (Preset $p): bool => match ($p) {
					Preset::SHARED, Preset::SMALL, Preset::MEDIUM, Preset::LARGE => true,
					default => false,
				},
				definition: 'Default expiration date for shares via link or mail'
			),
			new Entry(
				key: self::SHARE_LINK_EXPIRE_DATE_ENFORCED,
				type: ValueType::BOOL,
				defaultRaw: fn (Preset $p): bool => match ($p) {
					Preset::SHARED, Preset::SMALL, Preset::MEDIUM, Preset::LARGE => true,
					default => false,
				},
				definition: 'Enforce expiration date for shares via link or mail'
			),
			new Entry(
				key: self::SHARE_LOOKUP_LABEL_SHOW_EMAIL,
				type: ValueType::BOOL,
				defaultRaw: false,
				definition: 'Show the email address instead of the federated cloud ID in the label of lookup server results (Global Scale)',
			),
			new Entry(self::LASTCRON_TIMESTAMP, ValueType::INT, 0, 'timestamp of last cron execution'),
			new Entry(self::OCM_DISCOVERY_ENABLED, ValueType::BOOL, true, 'enable/disable OCM'),
			new Entry(self::UNIFIED_SEARCH_MIN_SEARCH_LENGTH, ValueType::INT, 1, 'Minimum search length to trigger the request', rename: 'unified-search.min-search-length'),
			new Entry(self::UNIFIED_SEARCH_MAX_RESULTS_PER_REQUEST, ValueType::INT, 25, 'Maximum results returned per search request', rename: 'unified-search.max-results-per-request'),
			new Entry(
				key: self::ON_DEMAND_PREVIEW_MIGRATION,
				type: ValueType::BOOL,
				defaultRaw: true,
				definition: 'Whether on demand preview migration is enabled.'
			),
			new Entry(
				key: self::PREVIEW_MIGRATION_MAX_PARALLEL_JOBS,
				type: ValueType::INT,
				defaultRaw: 2,
				definition: 'Maximum number of preview migration background jobs running in parallel, -1 for no limit and 0 to disable the migration.',
			),
			new Entry(
				key: self::APPSTORE_LINK_SHOWN,
				type: ValueType::BOOL,
				defaultRaw: fn (Preset $p): bool => match ($p) {
					Preset::NONE, Preset::PRIVATE, Preset::FAMILY, Preset::CLUB => true,
					default => false,
				},
				definition: 'Show the app store link in the app menu to accounts without admin rights',
				note: 'When this key is not set, the link is also hidden while a valid subscription is available or while "appstoreenabled" is disabled. Setting this key explicitly takes precedence over both.',
			),
			new Entry(
				key: self::DAV_REPAIR_REMOVED_BROKEN_PROPERTIES,
				type: ValueType::BOOL,
				defaultRaw: false,
				definition: 'Whether the RemoveBrokenProperties repair step has already been run.',
				lazy: true,
			),
			new Entry(
				key: self::SHARE_REPAIR_REMOVED_TRAILING_SLASHES,
				type: ValueType::BOOL,
				defaultRaw: false,
				definition: 'Whether the repair step stripping trailing slashes from share targets has already been run.',
				lazy: true,
			),
			new Entry(
				key: self::INTEGRITY_CHECK_NOTIFIED_RESULT,
				type: ValueType::STRING,
				defaultRaw: '',
				definition: 'Fingerprint of the code integrity check result admins were last notified about, empty when the check passed.',
				lazy: true,
			),
			new Entry(
				key: self::OBJECTSTORE_HASHED_STORAGES,
				type: ValueType::ARRAY,
				defaultRaw: [],
				definition: 'Hashed ids of primary object store storages, counted against the objectstore totalSizeLimit.',
				lazy: true,
			),
		];
	}

	#[\Override]
	public function getUserConfigs(): array {
		return [
			new Entry(self::USER_LANGUAGE, ValueType::STRING, definition: 'language'),
			new Entry(self::USER_LOCALE, ValueType::STRING, definition: 'locale'),
			new Entry(self::USER_TIMEZONE, ValueType::STRING, definition: 'timezone'),
			new Entry(self::AUTH_TOKEN_EXPIRY_NOTIFIED, ValueType::ARRAY, [], 'last expiry notification sent per auth token id', lazy: true),
		];
	}
}
