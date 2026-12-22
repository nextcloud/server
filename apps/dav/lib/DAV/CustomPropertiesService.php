<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\DAV;

use OCA\DAV\Db\PropertyMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;

class CustomPropertiesService {
	/**
	 * Ignored properties
	 *
	 * @var string[]
	 */
	private const array IGNORED_PROPERTIES = [
		'{DAV:}getcontentlength',
		'{DAV:}getcontenttype',
		'{DAV:}getetag',
		'{DAV:}quota-used-bytes',
		'{DAV:}quota-available-bytes',
		'{DAV:}getlastmodified',
		'{DAV:}creationdate',
		'{DAV:}displayname',
		'{http://open-collaboration-services.org/ns}share-permissions',
	];

	/**
	 * Allowed properties for the oc/nc namespace, all other properties in the namespace are ignored
	 *
	 * @var string[]
	 */
	private const array ALLOWED_NC_PROPERTIES = [
		'{http://owncloud.org/ns}calendar-enabled',
		'{http://owncloud.org/ns}enabled',
	];

	/**
	 * Allowed properties for the dav namespace, all other properties in the namespace are ignored
	 *
	 * @var string[]
	 */
	private const ALLOWED_DAV_PROPERTIES = [
		'{DAV:}displayname',
	];

	public function __construct(
		private readonly PropertyMapper $propertyMapper,
	) {
	}

	/**
	 * Get the properties users have stored on the given paths
	 *
	 * @param array<string, string[]> $paths paths indexed by the user who stored the properties
	 * @return array<string, array<string, array<string, mixed>>> decoded property values indexed by user, path and property name
	 */
	public function getProperties(array $paths): array {
		$formattedPaths = [];
		foreach ($paths as $userId => $userPaths) {
			foreach ($userPaths as $path) {
				$formattedPaths[$userId][CustomPropertiesBackend::formatPath($path)] = $path;
			}
		}
		if ($formattedPaths === []) {
			return [];
		}

		// each query lists a user at most once and with at most MAX_IN_PARAMETERS paths
		$queries = [[]];
		foreach ($formattedPaths as $userId => $userPaths) {
			foreach (array_chunk(array_keys($userPaths), IQueryBuilder::MAX_IN_PARAMETERS) as $chunk) {
				if (isset($queries[array_key_last($queries)][$userId])) {
					$queries[] = [];
				}
				$queries[array_key_last($queries)][$userId] = $chunk;
			}
		}

		$properties = [];
		foreach ($queries as $queryPaths) {
			foreach ($this->propertyMapper->findPropertiesByPathsAndUsers($queryPaths) as $property) {
				$path = $formattedPaths[$property->getUserid()][$property->getPropertypath()] ?? null;
				if ($path !== null) {
					$properties[$property->getUserid()][$path][$property->getPropertyname()] = CustomPropertiesBackend::decodeValueFromDatabase($property->getPropertyvalue(), (int)$property->getValuetype());
				}
			}
		}

		return $properties;
	}

	/**
	 * Whether a stored property may be read back
	 */
	public static function isPropertyAllowed(string $property): bool {
		if (in_array($property, self::IGNORED_PROPERTIES, true)) {
			return false;
		}
		if (str_starts_with($property, '{http://open-collaboration-services.org/ns}')) {
			return false;
		}
		if (str_starts_with($property, '{DAV:}')) {
			return in_array($property, self::ALLOWED_DAV_PROPERTIES, true);
		}
		if (str_starts_with($property, '{http://owncloud.org/ns}') || str_starts_with($property, '{http://nextcloud.org/ns}')) {
			return in_array($property, self::ALLOWED_NC_PROPERTIES, true);
		}
		return true;
	}
}
