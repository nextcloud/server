<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OCP\Config\Lexicon\Entry;
use OCP\Config\Lexicon\ILexicon;
use OCP\Config\Lexicon\Preset;
use OCP\Exceptions\AppConfigIncorrectTypeException;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\Exceptions\AppConfigUnknownKeyException;
use OCP\IAppConfig;
use OCP\IConfig;

/**
 * In-memory IAppConfig for tests, no database or cache involved.
 *
 * Values are stored as strings with their type, like \OC\AppConfig does,
 * so type conflicts, bool parsing and lazy loading behave the same way.
 * Lexicon defaults, types, lazy and sensitive flags are applied for the
 * given lexicons. Lexicon aliases and strictness are not supported.
 *
 *     $appConfig = new FakeAppConfig(['core' => ['encryption_enabled' => true]]);
 *     $appConfig = new FakeAppConfig(lexicons: ['dav' => new \OCA\DAV\ConfigLexicon()]);
 */
class FakeAppConfig implements IAppConfig {
	/** @var array<string, array<string, array{value: string, type: int, lazy: bool}>> */
	private array $config = [];

	/**
	 * @param array<string, array<string, string|int|float|bool|array>> $values [app => [key => value]], typed from the PHP type
	 * @param array<string, ILexicon> $lexicons [app => lexicon]
	 */
	public function __construct(
		array $values = [],
		private readonly array $lexicons = [],
	) {
		$this->setValues($values);
	}

	/**
	 * @param array<string, array<string, string|int|float|bool|array>> $values [app => [key => value]], typed from the PHP type
	 */
	public function setValues(array $values): void {
		foreach ($values as $app => $keys) {
			foreach ($keys as $key => $value) {
				match (true) {
					is_bool($value) => $this->setValueBool($app, $key, $value),
					is_int($value) => $this->setValueInt($app, $key, $value),
					is_float($value) => $this->setValueFloat($app, $key, $value),
					is_array($value) => $this->setValueArray($app, $key, $value),
					default => $this->setValueString($app, $key, $value),
				};
			}
		}
	}

	#[\Override]
	public function getApps(): array {
		$apps = array_keys(array_filter($this->config));
		sort($apps);
		return $apps;
	}

	#[\Override]
	public function getKeys(string $app): array {
		$keys = array_keys($this->config[$app] ?? []);
		sort($keys);
		return $keys;
	}

	#[\Override]
	public function searchKeys(string $app, string $prefix = '', bool $lazy = false): array {
		$keys = array_filter(
			$this->getKeys($app),
			fn (string $key): bool => $this->config[$app][$key]['lazy'] === $lazy && str_starts_with($key, $prefix),
		);
		return array_values($keys);
	}

	#[\Override]
	public function hasKey(string $app, string $key, ?bool $lazy = false): bool {
		$entry = $this->config[$app][$key] ?? null;
		return $entry !== null && ($lazy === null || $entry['lazy'] === $lazy);
	}

	#[\Override]
	public function isSensitive(string $app, string $key, ?bool $lazy = false): bool {
		return ($this->getEntry($app, $key)['type'] & self::VALUE_SENSITIVE) !== 0;
	}

	#[\Override]
	public function isLazy(string $app, string $key): bool {
		return $this->getEntry($app, $key)['lazy'];
	}

	#[\Override]
	public function getAllValues(string $app, string $prefix = '', bool $filtered = false): array {
		$values = [];
		foreach ($this->config[$app] ?? [] as $key => $entry) {
			if (!str_starts_with((string)$key, $prefix)) {
				continue;
			}
			$values[$key] = ($filtered && ($entry['type'] & self::VALUE_SENSITIVE))
				? IConfig::SENSITIVE_VALUE
				: $this->convert($entry['value'], $entry['type']);
		}
		return $values;
	}

	#[\Override]
	public function searchValues(string $key, bool $lazy = false, ?int $typedAs = null): array {
		$values = [];
		foreach ($this->config as $app => $keys) {
			$entry = $keys[$key] ?? null;
			if ($entry !== null && $entry['lazy'] === $lazy) {
				$values[$app] = $this->convert($entry['value'], $typedAs ?? $entry['type']);
			}
		}
		return $values;
	}

	/** Same as \OC\AppConfig::getValueMixed(), used by the deprecated IAppConfig::getAppValue() of the app framework. */
	public function getValueMixed(string $app, string $key, string $default = '', ?bool $lazy = false): string {
		return $this->getTypedValue($app, $key, $default, $lazy ?? true, self::VALUE_MIXED);
	}

	#[\Override]
	public function getValueString(string $app, string $key, string $default = '', bool $lazy = false): string {
		return $this->getTypedValue($app, $key, $default, $lazy, self::VALUE_STRING);
	}

	#[\Override]
	public function getValueInt(string $app, string $key, int $default = 0, bool $lazy = false): int {
		return (int)$this->getTypedValue($app, $key, (string)$default, $lazy, self::VALUE_INT);
	}

	#[\Override]
	public function getValueFloat(string $app, string $key, float $default = 0, bool $lazy = false): float {
		return (float)$this->getTypedValue($app, $key, (string)$default, $lazy, self::VALUE_FLOAT);
	}

	#[\Override]
	public function getValueBool(string $app, string $key, bool $default = false, bool $lazy = false): bool {
		return $this->convert($this->getTypedValue($app, $key, $default ? '1' : '0', $lazy, self::VALUE_BOOL), self::VALUE_BOOL);
	}

	#[\Override]
	public function getValueArray(string $app, string $key, array $default = [], bool $lazy = false): array {
		return $this->convert($this->getTypedValue($app, $key, json_encode($default), $lazy, self::VALUE_ARRAY), self::VALUE_ARRAY);
	}

	#[\Override]
	public function getValueType(string $app, string $key, ?bool $lazy = null): int {
		$entry = $this->getLexiconEntry($app, $key);
		if ($entry !== null) {
			return $entry->getValueType()->toAppConfigFlag();
		}
		return $this->getEntry($app, $key)['type'] & ~self::VALUE_SENSITIVE;
	}

	/** Same as \OC\AppConfig::setValueMixed(), used by the deprecated IAppConfig::setAppValue() of the app framework. */
	public function setValueMixed(string $app, string $key, string $value, bool $lazy = false, bool $sensitive = false): bool {
		return $this->setTypedValue($app, $key, $value, $lazy, self::VALUE_MIXED, $sensitive);
	}

	#[\Override]
	public function setValueString(string $app, string $key, string $value, bool $lazy = false, bool $sensitive = false): bool {
		return $this->setTypedValue($app, $key, $value, $lazy, self::VALUE_STRING, $sensitive);
	}

	#[\Override]
	public function setValueInt(string $app, string $key, int $value, bool $lazy = false, bool $sensitive = false): bool {
		return $this->setTypedValue($app, $key, (string)$value, $lazy, self::VALUE_INT, $sensitive);
	}

	#[\Override]
	public function setValueFloat(string $app, string $key, float $value, bool $lazy = false, bool $sensitive = false): bool {
		return $this->setTypedValue($app, $key, (string)$value, $lazy, self::VALUE_FLOAT, $sensitive);
	}

	#[\Override]
	public function setValueBool(string $app, string $key, bool $value, bool $lazy = false): bool {
		return $this->setTypedValue($app, $key, $value ? '1' : '0', $lazy, self::VALUE_BOOL, false);
	}

	#[\Override]
	public function setValueArray(string $app, string $key, array $value, bool $lazy = false, bool $sensitive = false): bool {
		return $this->setTypedValue($app, $key, json_encode($value, JSON_THROW_ON_ERROR), $lazy, self::VALUE_ARRAY, $sensitive);
	}

	#[\Override]
	public function updateSensitive(string $app, string $key, bool $sensitive): bool {
		if (!isset($this->config[$app][$key]) || $this->isSensitive($app, $key) === $sensitive) {
			return false;
		}
		$this->config[$app][$key]['type'] ^= self::VALUE_SENSITIVE;
		return true;
	}

	#[\Override]
	public function updateLazy(string $app, string $key, bool $lazy): bool {
		if (!isset($this->config[$app][$key]) || $this->config[$app][$key]['lazy'] === $lazy) {
			return false;
		}
		$this->config[$app][$key]['lazy'] = $lazy;
		return true;
	}

	#[\Override]
	public function getDetails(string $app, string $key): array {
		$entry = $this->getEntry($app, $key);
		$type = $entry['type'] & ~self::VALUE_SENSITIVE;
		return [
			'app' => $app,
			'key' => $key,
			'value' => $entry['value'],
			'type' => $type,
			'lazy' => $entry['lazy'],
			'typeString' => $this->convertTypeToString($type),
			'sensitive' => ($entry['type'] & self::VALUE_SENSITIVE) !== 0,
		];
	}

	#[\Override]
	public function getKeyDetails(string $app, string $key): array {
		try {
			return $this->getDetails($app, $key);
		} catch (AppConfigUnknownKeyException) {
			return ['app' => $app, 'key' => $key];
		}
	}

	#[\Override]
	public function convertTypeToInt(string $type): int {
		return match (strtolower($type)) {
			'mixed' => self::VALUE_MIXED,
			'string' => self::VALUE_STRING,
			'integer' => self::VALUE_INT,
			'float' => self::VALUE_FLOAT,
			'boolean' => self::VALUE_BOOL,
			'array' => self::VALUE_ARRAY,
			default => throw new AppConfigIncorrectTypeException('Unknown type ' . $type),
		};
	}

	#[\Override]
	public function convertTypeToString(int $type): string {
		return match ($type & ~self::VALUE_SENSITIVE) {
			self::VALUE_MIXED => 'mixed',
			self::VALUE_STRING => 'string',
			self::VALUE_INT => 'integer',
			self::VALUE_FLOAT => 'float',
			self::VALUE_BOOL => 'boolean',
			self::VALUE_ARRAY => 'array',
			default => throw new AppConfigIncorrectTypeException('Unknown numeric type ' . $type),
		};
	}

	#[\Override]
	public function deleteKey(string $app, string $key): void {
		unset($this->config[$app][$key]);
	}

	#[\Override]
	public function deleteApp(string $app): void {
		unset($this->config[$app]);
	}

	#[\Override]
	public function clearCache(bool $reload = false): void {
	}

	#[\Override]
	public function getValues($app, $key) {
		if (($app !== false) === ($key !== false)) {
			return false;
		}
		if (!$app) {
			return $this->searchValues($key, false, self::VALUE_MIXED);
		}
		return $this->getAllValues($app, $key === false ? '' : $key);
	}

	#[\Override]
	public function getFilteredValues($app) {
		return $this->getAllValues($app, filtered: true);
	}

	#[\Override]
	public function getAppInstalledVersions(bool $onlyEnabled = false): array {
		$versions = $this->searchValues('installed_version', false, self::VALUE_STRING);
		if ($onlyEnabled) {
			return array_filter($versions, fn (string $app): bool => $this->getValueString($app, 'enabled', 'no') !== 'no', ARRAY_FILTER_USE_KEY);
		}
		return $versions;
	}

	/**
	 * @return array{value: string, type: int, lazy: bool}
	 */
	private function getEntry(string $app, string $key): array {
		return $this->config[$app][$key] ?? throw new AppConfigUnknownKeyException('unknown config key');
	}

	private function getLexiconEntry(string $app, string $key): ?Entry {
		foreach (isset($this->lexicons[$app]) ? $this->lexicons[$app]->getAppConfigs() : [] as $entry) {
			if ($entry->getKey() === $key) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Overrides type, lazy, default and sensitive with the values from the lexicon entry, if any.
	 */
	private function applyLexicon(string $app, string $key, int &$type, bool &$lazy, ?string &$default = null, bool &$sensitive = false): void {
		$entry = $this->getLexiconEntry($app, $key);
		if ($entry === null) {
			return;
		}
		$lexiconType = $entry->getValueType()->toAppConfigFlag();
		if ($type === self::VALUE_MIXED) {
			$type = $lexiconType;
		} elseif ($type !== $lexiconType) {
			throw new AppConfigTypeConflictException('The app config key ' . $app . '/' . $key . ' is typed incorrectly in relation to the config lexicon');
		}
		$lazy = $entry->isLazy();
		$default = $entry->getDefault(Preset::NONE) ?? $default;
		$sensitive = $sensitive || $entry->isFlagged(self::FLAG_SENSITIVE);
	}

	private function getTypedValue(string $app, string $key, string $default, bool $lazy, int $type): string {
		$this->applyLexicon($app, $key, $type, $lazy, $default);
		$entry = $this->config[$app][$key] ?? null;
		if ($entry === null) {
			return $default;
		}
		$storedType = $entry['type'] & ~self::VALUE_SENSITIVE;
		if ($type !== self::VALUE_MIXED && $storedType !== self::VALUE_MIXED && $storedType !== $type) {
			throw new AppConfigTypeConflictException('Config value ' . $app . '/' . $key . ' is stored as ' . $this->convertTypeToString($storedType) . ' but was requested as ' . $this->convertTypeToString($type));
		}
		// A lazy value is only loaded when explicitly asked for.
		if ($entry['lazy'] && !$lazy) {
			return $default;
		}
		return $entry['value'];
	}

	private function setTypedValue(string $app, string $key, string $value, bool $lazy, int $type, bool $sensitive): bool {
		$this->applyLexicon($app, $key, $type, $lazy, sensitive: $sensitive);
		$current = $this->config[$app][$key] ?? null;
		if ($current !== null) {
			$currentType = $current['type'] & ~self::VALUE_SENSITIVE;
			if ($currentType !== self::VALUE_MIXED && $currentType !== $type) {
				throw new AppConfigTypeConflictException('conflict between new type (' . $this->convertTypeToString($type) . ') and old type (' . $this->convertTypeToString($currentType) . ')');
			}
			$wasSensitive = ($current['type'] & self::VALUE_SENSITIVE) !== 0;
			if ($current['value'] === $value && $current['lazy'] === $lazy && ($wasSensitive || !$sensitive)) {
				return false;
			}
			$sensitive = $sensitive || $wasSensitive;
		}
		$this->config[$app][$key] = [
			'value' => $value,
			'type' => $type | ($sensitive ? self::VALUE_SENSITIVE : 0),
			'lazy' => $lazy,
		];
		return true;
	}

	private function convert(string $value, int $type): string|int|float|bool|array {
		return match ($type & ~self::VALUE_SENSITIVE) {
			self::VALUE_INT => (int)$value,
			self::VALUE_FLOAT => (float)$value,
			self::VALUE_BOOL => in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true),
			self::VALUE_ARRAY => is_array($decoded = json_decode($value, true)) ? $decoded : [],
			default => $value,
		};
	}
}
