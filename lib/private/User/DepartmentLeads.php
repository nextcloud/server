<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\User;

use OCP\Config\IUserConfig;
use OCP\Config\ValueType;

/**
 * Who works in and who manages which department, read once per request.
 *
 * A department is a path of names from the top level down, like
 * ['Files department', 'Files team'].
 *
 * @psalm-type DepartmentPath = list<string>
 */
class DepartmentLeads {
	public const string CONFIG_KEY_DEPARTMENTS = 'departments';
	public const string CONFIG_KEY_MANAGED = 'managed_departments';

	/** @var array<string, list<string>>|null uids leading each department, by path key */
	private ?array $leads = null;

	public function __construct(
		private readonly IUserConfig $userConfig,
	) {
	}

	/**
	 * Drop the cached leads, after someone's managed departments changed.
	 */
	public function reset(): void {
		$this->leads = null;
	}

	/**
	 * Clean up a list of department paths: trimmed names, no empty name or path, no duplicate path.
	 *
	 * @param array<array-key, mixed> $departments
	 * @return list<list<string>>
	 */
	public static function normalize(array $departments): array {
		$paths = [];
		foreach ($departments as $department) {
			if (!is_array($department)) {
				continue;
			}
			$path = array_values(array_filter(
				array_map(static fn (mixed $name): string => is_string($name) ? trim($name) : '', $department),
				static fn (string $name): bool => $name !== '',
			));
			if ($path !== []) {
				$paths[self::key($path)] = $path;
			}
		}
		return array_values($paths);
	}

	/**
	 * @param list<string> $path
	 */
	public static function key(array $path): string {
		return json_encode($path, JSON_THROW_ON_ERROR);
	}

	/**
	 * The manager of someone working in $departments: a lead of their first
	 * department, or of the department above when they lead it themselves.
	 *
	 * @param list<list<string>> $departments
	 */
	public function getManagerUid(string $uid, array $departments): ?string {
		$path = $departments[0] ?? [];
		while ($path !== []) {
			$leads = array_values(array_diff($this->getLeads($path), [$uid]));
			if ($leads !== []) {
				return $leads[0];
			}
			$path = array_slice($path, 0, -1);
		}
		return null;
	}

	/**
	 * @param list<string> $path
	 * @return list<string>
	 */
	public function getLeads(array $path): array {
		if ($this->leads === null) {
			$this->leads = [];
			foreach ($this->userConfig->getValuesByUsers('settings', self::CONFIG_KEY_MANAGED, ValueType::ARRAY) as $uid => $managed) {
				foreach (self::normalize(is_array($managed) ? $managed : []) as $managedPath) {
					$this->leads[self::key($managedPath)][] = (string)$uid;
				}
			}
			foreach ($this->leads as &$uids) {
				sort($uids);
			}
		}
		return $this->leads[self::key($path)] ?? [];
	}

	/**
	 * The users working in one of $paths or in a department below them.
	 *
	 * @param list<list<string>> $paths
	 * @return list<string>
	 */
	public function getMembersBelow(array $paths): array {
		$members = [];
		foreach ($this->userConfig->getValuesByUsers('settings', self::CONFIG_KEY_DEPARTMENTS, ValueType::ARRAY) as $uid => $departments) {
			foreach (self::normalize(is_array($departments) ? $departments : []) as $department) {
				foreach ($paths as $path) {
					if (array_slice($department, 0, count($path)) === $path) {
						$members[] = (string)$uid;
						continue 3;
					}
				}
			}
		}
		return $members;
	}

	/**
	 * Every department path in use, with the departments above them,
	 * one spelling per path, to suggest them.
	 *
	 * @return list<list<string>>
	 */
	public function getAllPaths(): array {
		$paths = [];
		foreach ([self::CONFIG_KEY_DEPARTMENTS, self::CONFIG_KEY_MANAGED] as $key) {
			foreach ($this->userConfig->getValuesByUsers('settings', $key, ValueType::ARRAY) as $departments) {
				foreach (self::normalize(is_array($departments) ? $departments : []) as $department) {
					for ($length = 1; $length <= count($department); $length++) {
						$path = array_slice($department, 0, $length);
						$paths[mb_strtolower(implode("\n", $path))] ??= $path;
					}
				}
			}
		}
		ksort($paths, SORT_NATURAL);
		return array_values($paths);
	}
}
