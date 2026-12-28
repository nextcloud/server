<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */
// use OCP namespace for all classes that are considered public.
// This means that they should be used by apps instead of the internal Nextcloud classes

namespace OCP;

use OCP\AppFramework\Attribute\Expensive;

/**
 * This interface defines method for accessing the file based user cache.
 * @since 6.0.0
 */
interface ICache {
	/**
	 * @since 30.0.0
	 */
	public const DEFAULT_TTL = 24 * 60 * 60;

	/**
	 * Get a value from the user cache
	 * @return mixed
	 * @since 6.0.0
	 */
	public function get(string $key);

	/**
	 * Set a value in the user cache
	 * @param mixed $value
	 * @param int $ttl Time To Live in seconds. Defaults to 60*60*24
	 * @return bool
	 * @since 6.0.0
	 */
	public function set(string $key, $value, int $ttl = 0);

	/**
	 * Check if a value is set in the user cache
	 * @return bool
	 * @since 6.0.0
	 * @deprecated 9.1.0 Directly read from GET to prevent race conditions
	 */
	public function hasKey(string $key);

	/**
	 * Remove an item from the user cache
	 * @return bool
	 * @since 6.0.0
	 */
	public function remove(string $key);

	/**
	 * Clear the user cache of all entries starting with a prefix
	 *
	 * Distributed backends have to iterate their whole keyspace to find the
	 * entries (KEYS/SCAN on Redis), independent of how many entries match.
	 * Memcached also can not handle $prefix and simply purges all keys and
	 * instead always flushes everything.
	 *
	 * @return bool
	 * @since 6.0.0
	 */
	#[Expensive]
	public function clear(string $prefix = '');

	/**
	 * Check if the cache implementation is available
	 * @since 24.0.0
	 */
	public static function isAvailable(): bool;
}
