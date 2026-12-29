<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Connector\Sabre;

use Sabre\CalDAV\ICalendarObject;
use Sabre\CalDAV\ICalendarObjectContainer;
use Sabre\CardDAV\IAddressBook;
use Sabre\CardDAV\ICard;
use Sabre\DAV\Exception\UnsupportedMediaType;
use Sabre\DAV\Server;
use Sabre\DAV\Tree;
use function Sabre\Uri\split;

class CachingTree extends Tree {
	/**
	 * Store a node in the cache
	 */
	public function cacheNode(Node $node, ?string $path = null): void {
		if (is_null($path)) {
			$path = $node->getPath();
		}
		$this->cache[trim($path, '/')] = $node;
	}

	/**
	 * @param string $path
	 * @return void
	 */
	#[\Override]
	public function markDirty($path) {
		// We don't care enough about sub-paths
		// flushing the entire cache
		$path = trim($path, '/');
		foreach ($this->cache as $nodePath => $node) {
			$nodePath = (string)$nodePath;
			if ($path === '' || $nodePath === $path || str_starts_with($nodePath, $path . '/')) {
				unset($this->cache[$nodePath]);
			}
		}
	}

	/**
	 * A copy writes the source data straight into the destination collection,
	 * without the checks a PUT goes through. This is also the fallback of a
	 * move, so only allow it into address books and calendars when the source
	 * is a contact or a calendar object, whose data was checked when it was stored.
	 *
	 * @throws UnsupportedMediaType
	 */
	#[\Override]
	public function copy($sourcePath, $destinationPath, int $depth = Server::DEPTH_INFINITY): void {
		[$destinationDir] = split($destinationPath);
		$destinationParent = $this->getNodeForPath((string)$destinationDir);

		if ($destinationParent instanceof IAddressBook) {
			if (!$this->getNodeForPath($sourcePath) instanceof ICard) {
				throw new UnsupportedMediaType('Only contacts can be copied into an address book');
			}
		} elseif ($destinationParent instanceof ICalendarObjectContainer) {
			if (!$this->getNodeForPath($sourcePath) instanceof ICalendarObject) {
				throw new UnsupportedMediaType('Only calendar objects can be copied into a calendar');
			}
		}

		parent::copy($sourcePath, $destinationPath, $depth);
	}
}
