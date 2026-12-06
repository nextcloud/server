<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files;

use OCA\Files\Service\FileOperationExecutionSettings;
use OCA\Files\Service\OperationDisplaySettings;
use OCP\Config\Lexicon\Entry;
use OCP\Config\Lexicon\ILexicon;
use OCP\Config\Lexicon\Strictness;
use OCP\Config\ValueType;

/**
 * Config Lexicon for files.
 *
 * Please Add & Manage your Config Keys in that file and keep the Lexicon up to date!
 *
 * {@see ILexicon}
 */
class ConfigLexicon implements ILexicon {
	public const OVERWRITES_HOME_FOLDERS = 'overwrites_home_folders';
	public const RECENT_LIMIT = 'recent_limit';
	public const GROUP_RECENT_FILES = 'group_recent_files';
	public const RECENT_FILES_GROUP_MIME_TYPES = 'recent_files_group_mime_types';
	public const RECENT_FILES_GROUP_TIMESPAN_MINUTES = 'recent_files_group_timespan_minutes';
	public const LOCAL_CLIENT_INTEGRATION = 'local_client_integration';

	#[\Override]
	public function getStrictness(): Strictness {
		return Strictness::IGNORE;
	}

	#[\Override]
	public function getAppConfigs(): array {
		return [
			new Entry(
				self::OVERWRITES_HOME_FOLDERS,
				ValueType::ARRAY,
				defaultRaw: [],
				definition: 'List of applications overwriting home folders',
				lazy: false,
				note: 'It will be populated with app IDs of mount providers that overwrite home folders. Currently, only files_external and groupfolders.',
			),
			new Entry(
				self::RECENT_LIMIT,
				ValueType::INT,
				defaultRaw: 100,
				definition: 'Maximum number of files to display on recent files view',
				lazy: false,
			),
			new Entry(
				self::GROUP_RECENT_FILES,
				ValueType::BOOL,
				defaultRaw: false,
				definition: 'Whether to group recent files by MIME type or not',
				lazy: false,
			),
			new Entry(
				self::RECENT_FILES_GROUP_MIME_TYPES,
				ValueType::ARRAY,
				defaultRaw: [],
				definition: 'Which MIME types to group in the recent files list',
				lazy: false,
			),
			new Entry(
				self::RECENT_FILES_GROUP_TIMESPAN_MINUTES,
				ValueType::INT,
				defaultRaw: 2,
				definition: 'Time window in minutes to group files uploaded close together in the recent files list',
				lazy: false,
			),
			new Entry(
				self::LOCAL_CLIENT_INTEGRATION,
				ValueType::BOOL,
				defaultRaw: true,
				definition: 'Whether to enable local client integration',
				lazy: false,
			),
			new Entry('operation_auto_open_default', ValueType::BOOL, defaultRaw: false, definition: 'Open active file operations automatically by default'),
			new Entry('show_dialog_deletion_default', ValueType::BOOL, defaultRaw: true, definition: 'Ask before moving files to the trash by default'),
			new Entry(
				OperationDisplaySettings::DEFAULT_KEY,
				ValueType::BOOL,
				defaultRaw: false,
				definition: 'Whether to enable the beta display for file operations by default',
			),
			new Entry(
				FileOperationExecutionSettings::CONFIG_KEY,
				ValueType::BOOL,
				defaultRaw: false,
				definition: 'Whether authenticated web Files operations are submitted to the server queue',
			),
		];
	}

	#[\Override]
	public function getUserConfigs(): array {
		return [
			new Entry('operation_auto_open', ValueType::STRING, definition: 'Open active file operations automatically (1 or 0)'),
			new Entry('show_dialog_deletion', ValueType::STRING, definition: 'Ask before moving files to the trash (1 or 0)'),
			new Entry(
				OperationDisplaySettings::PERSONAL_KEY,
				ValueType::STRING,
				definition: 'Whether to enable the beta display for file operations (1 or 0)',
			),
		];
	}
}
