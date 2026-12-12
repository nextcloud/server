<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\DAV;

use Sabre\CalDAV\ICalendarObject;
use Sabre\CalDAV\ICalendarObjectContainer;
use Sabre\CardDAV\IAddressBook;
use Sabre\CardDAV\ICard;
use Sabre\DAV\Exception\UnsupportedMediaType;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use function Sabre\Uri\split;

/**
 * A COPY writes the source data straight into the destination collection,
 * without the checks a PUT goes through. Only allow it into address books
 * and calendars when the source is a contact or a calendar object, whose
 * data was checked when it was stored.
 */
class GroupwareCopyPlugin extends ServerPlugin {
	private Server $server;

	#[\Override]
	public function initialize(Server $server): void {
		$this->server = $server;
		$server->on('beforeCopy', [$this, 'beforeCopy']);
	}

	#[\Override]
	public function getPluginName(): string {
		return 'groupware-copy';
	}

	/**
	 * @throws UnsupportedMediaType
	 */
	public function beforeCopy(string $sourcePath, string $destinationPath): void {
		[$destinationParentPath] = split($destinationPath);
		$destinationParent = $this->server->tree->getNodeForPath((string)$destinationParentPath);

		if ($destinationParent instanceof IAddressBook) {
			$source = $this->server->tree->getNodeForPath($sourcePath);
			if (!$source instanceof ICard) {
				throw new UnsupportedMediaType('Only contacts can be copied into an address book');
			}
		} elseif ($destinationParent instanceof ICalendarObjectContainer) {
			$source = $this->server->tree->getNodeForPath($sourcePath);
			if (!$source instanceof ICalendarObject) {
				throw new UnsupportedMediaType('Only calendar objects can be copied into a calendar');
			}
		}
	}
}
