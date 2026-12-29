<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Schedule;

use OCP\IConfig;
use OCP\Security\ICrypto;

/**
 * Encodes the input of the task that sends invitations.
 *
 * Users can schedule tasks of any type through the API. The input is encrypted
 * with a key of its own, so only input created by this class is accepted.
 *
 * @psalm-type InvitationMessage = array{uid: string, component: string, method: string, sequence: int, sender: string, senderName: ?string, recipient: string, recipientName: ?string, message: string}
 * @psalm-type InvitationData = array{userId: ?string, calendarId: ?int, objectUri: ?string, oldObject: ?string, messages: list<InvitationMessage>}
 */
class InvitationTaskInput {
	private const string KEY_PURPOSE = 'dav-send-invitations';

	public function __construct(
		private readonly ICrypto $crypto,
		private readonly IConfig $config,
	) {
	}

	/**
	 * @param InvitationData $data
	 * @throws \JsonException
	 */
	public function encode(array $data): string {
		return $this->crypto->encrypt(json_encode($data, JSON_THROW_ON_ERROR), $this->getKey());
	}

	/**
	 * @return InvitationData
	 * @throws \Exception when the input was not created by this server
	 */
	public function decode(string $input): array {
		return json_decode($this->crypto->decrypt($input, $this->getKey()), true, flags: JSON_THROW_ON_ERROR);
	}

	private function getKey(): string {
		return $this->config->getSystemValueString('secret') . self::KEY_PURPOSE;
	}
}
