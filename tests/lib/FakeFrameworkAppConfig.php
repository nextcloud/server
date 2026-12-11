<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OCP\AppFramework\Services\IAppConfig;

/**
 * In-memory app framework IAppConfig for tests, backed by a FakeAppConfig.
 *
 *     $appConfig = new FakeFrameworkAppConfig('dav', ['enableCalendarFederation' => true]);
 *
 * Pass a shared FakeAppConfig when the tested code also uses \OCP\IAppConfig.
 * User values are not supported, use \OCP\Config\IUserConfig instead.
 */
class FakeFrameworkAppConfig implements IAppConfig {
	/**
	 * @param array<string, string|int|float|bool|array> $values [key => value] for $appId, typed from the PHP type
	 */
	public function __construct(
		private readonly string $appId,
		array $values = [],
		private readonly FakeAppConfig $appConfig = new FakeAppConfig(),
	) {
		$this->appConfig->setValues([$appId => $values]);
	}

	#[\Override]
	public function getAppKeys(): array {
		return $this->appConfig->getKeys($this->appId);
	}

	#[\Override]
	public function hasAppKey(string $key, ?bool $lazy = false): bool {
		return $this->appConfig->hasKey($this->appId, $key, $lazy);
	}

	#[\Override]
	public function isSensitive(string $key, ?bool $lazy = false): bool {
		return $this->appConfig->isSensitive($this->appId, $key, $lazy);
	}

	#[\Override]
	public function isLazy(string $key): bool {
		return $this->appConfig->isLazy($this->appId, $key);
	}

	#[\Override]
	public function getAllAppValues(string $key = '', bool $filtered = false): array {
		return $this->appConfig->getAllValues($this->appId, $key, $filtered);
	}

	#[\Override]
	public function setAppValue(string $key, string $value): void {
		$this->appConfig->setValueMixed($this->appId, $key, $value);
	}

	#[\Override]
	public function setAppValueString(string $key, string $value, bool $lazy = false, bool $sensitive = false): bool {
		return $this->appConfig->setValueString($this->appId, $key, $value, $lazy, $sensitive);
	}

	#[\Override]
	public function setAppValueInt(string $key, int $value, bool $lazy = false, bool $sensitive = false): bool {
		return $this->appConfig->setValueInt($this->appId, $key, $value, $lazy, $sensitive);
	}

	#[\Override]
	public function setAppValueFloat(string $key, float $value, bool $lazy = false, bool $sensitive = false): bool {
		return $this->appConfig->setValueFloat($this->appId, $key, $value, $lazy, $sensitive);
	}

	#[\Override]
	public function setAppValueBool(string $key, bool $value, bool $lazy = false): bool {
		return $this->appConfig->setValueBool($this->appId, $key, $value, $lazy);
	}

	#[\Override]
	public function setAppValueArray(string $key, array $value, bool $lazy = false, bool $sensitive = false): bool {
		return $this->appConfig->setValueArray($this->appId, $key, $value, $lazy, $sensitive);
	}

	#[\Override]
	public function getAppValue(string $key, string $default = ''): string {
		return $this->appConfig->getValueMixed($this->appId, $key, $default);
	}

	#[\Override]
	public function getAppValueString(string $key, string $default = '', bool $lazy = false): string {
		return $this->appConfig->getValueString($this->appId, $key, $default, $lazy);
	}

	#[\Override]
	public function getAppValueInt(string $key, int $default = 0, bool $lazy = false): int {
		return $this->appConfig->getValueInt($this->appId, $key, $default, $lazy);
	}

	#[\Override]
	public function getAppValueFloat(string $key, float $default = 0, bool $lazy = false): float {
		return $this->appConfig->getValueFloat($this->appId, $key, $default, $lazy);
	}

	#[\Override]
	public function getAppValueBool(string $key, bool $default = false, bool $lazy = false): bool {
		return $this->appConfig->getValueBool($this->appId, $key, $default, $lazy);
	}

	#[\Override]
	public function getAppValueArray(string $key, array $default = [], bool $lazy = false): array {
		return $this->appConfig->getValueArray($this->appId, $key, $default, $lazy);
	}

	#[\Override]
	public function deleteAppValue(string $key): void {
		$this->appConfig->deleteKey($this->appId, $key);
	}

	#[\Override]
	public function deleteAppValues(): void {
		$this->appConfig->deleteApp($this->appId);
	}

	#[\Override]
	public function setUserValue(string $userId, string $key, string $value, ?string $preCondition = null): void {
		throw new \LogicException('User values are not supported by FakeFrameworkAppConfig.');
	}

	#[\Override]
	public function getUserValue(string $userId, string $key, string $default = ''): string {
		throw new \LogicException('User values are not supported by FakeFrameworkAppConfig.');
	}

	#[\Override]
	public function deleteUserValue(string $userId, string $key): void {
		throw new \LogicException('User values are not supported by FakeFrameworkAppConfig.');
	}
}
