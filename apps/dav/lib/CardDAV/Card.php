<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\CardDAV;

use Sabre\CardDAV\Backend\BackendInterface;
use Sabre\DAV\IProperties;
use Sabre\DAV\PropPatch;

class Card extends \Sabre\CardDAV\Card implements IProperties {
	/**
	 * @param array<string, mixed> $additionalProperties properties the user has stored on the card
	 */
	public function __construct(
		BackendInterface $carddavBackend,
		array $addressBookInfo,
		array $cardData,
		private readonly array $additionalProperties = [],
	) {
		parent::__construct($carddavBackend, $addressBookInfo, $cardData);
	}

	public function getId(): int {
		return (int)$this->cardData['id'];
	}

	public function getUri(): string {
		return $this->cardData['uri'];
	}

	protected function isShared(): bool {
		if (!isset($this->cardData['{http://owncloud.org/ns}owner-principal'])) {
			return false;
		}

		return $this->cardData['{http://owncloud.org/ns}owner-principal'] !== $this->cardData['principaluri'];
	}

	public function getAddressbookId(): int {
		return (int)$this->cardData['addressbookid'];
	}

	public function getVersion(): ?string {
		preg_match('/^VERSION:([34])\.0/mi', $this->cardData['carddata'], $matches);
		return isset($matches[1]) ? $matches[1] . '.0' : null;
	}

	public function getPrincipalUri(): string {
		return $this->addressBookInfo['principaluri'];
	}

	#[\Override]
	public function getOwner(): ?string {
		if (isset($this->addressBookInfo['{http://owncloud.org/ns}owner-principal'])) {
			return $this->addressBookInfo['{http://owncloud.org/ns}owner-principal'];
		}
		return parent::getOwner();
	}

	#[\Override]
	public function getProperties($properties): array {
		return array_intersect_key($this->additionalProperties, array_flip($properties));
	}

	#[\Override]
	public function propPatch(PropPatch $propPatch): void {
		// stored by the custom properties backend
	}
}
