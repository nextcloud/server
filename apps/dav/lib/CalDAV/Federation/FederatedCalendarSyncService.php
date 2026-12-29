<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Federation;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\Service\ASyncService;
use OCP\AppFramework\Http;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Exception\BadRequest;

class FederatedCalendarSyncService extends ASyncService {
	private const string SYNC_TOKEN_PREFIX = 'http://sabre.io/ns/sync/';

	public function __construct(
		IClientService $clientService,
		IConfig $config,
		private readonly FederatedCalendarMapper $federatedCalendarMapper,
		private readonly LoggerInterface $logger,
		private readonly CalDavBackend $backend,
		private readonly ICloudIdManager $cloudIdManager,
	) {
		parent::__construct($clientService, $config);
	}

	/**
	 * Extract and encode credentials from a federated calendar entity.
	 *
	 * @return array{username: string, remoteUrl: string, token: string}
	 */
	private function getCredentials(FederatedCalendarEntity $calendar): array {
		[,, $sharedWith] = explode('/', $calendar->getPrincipaluri());
		$calDavUser = $this->cloudIdManager->getCloudId($sharedWith, null)->getId();

		// Need to encode the cloud id as it might contain a colon which is not allowed in basic
		// auth according to RFC 7617
		$calDavUser = base64_encode($calDavUser);

		return [
			'username' => $calDavUser,
			'remoteUrl' => $calendar->getRemoteUrl(),
			'token' => $calendar->getToken(),
		];
	}

	/**
	 * Build the absolute url of an object in the remote calendar.
	 *
	 * The name is a single path segment and not a uri reference, so it may contain characters
	 * like colons. prepareUri() is only meant for hrefs.
	 *
	 * @throws BadRequest If the name can't be the name of an object in the calendar.
	 */
	private function prepareObjectUri(string $remoteUrl, string $name): string {
		// The names of synced objects might be stored percent-encoded, see getLocalObjectUri()
		$decodedName = rawurldecode($name);
		if (in_array($decodedName, ['', '.', '..'], true) || str_contains($decodedName, '/')) {
			throw new BadRequest('Invalid calendar object name');
		}

		return rtrim($remoteUrl, '/') . '/' . rawurlencode($decodedName);
	}

	/**
	 * Get the name under which an object of the remote calendar is stored locally.
	 *
	 * Objects created by the sharee are stored under their decoded name, so synced objects have to
	 * use it as well. Objects synced by older versions might still be stored percent-encoded.
	 */
	private function getLocalObjectUri(FederatedCalendarEntity $calendar, string $resource): string {
		$encodedName = basename($resource);
		$decodedName = rawurldecode($encodedName);
		if ($decodedName === $encodedName) {
			return $encodedName;
		}

		// Keep names encoded that would be ambiguous or no valid name of an object otherwise
		if (rawurldecode($decodedName) !== $decodedName
			|| in_array($decodedName, ['.', '..'], true)
			|| str_contains($decodedName, '/')) {
			return $encodedName;
		}

		$isStored = fn (string $name): bool => $this->backend->getCalendarObject(
			$calendar->getId(),
			$name,
			CalDavBackend::CALENDAR_TYPE_FEDERATED,
		) !== null;
		return !$isStored($decodedName) && $isStored($encodedName) ? $encodedName : $decodedName;
	}

	/**
	 * @return int Downloaded event count (created or updated).
	 *
	 * @throws ClientExceptionInterface If syncing the calendar fails.
	 */
	public function syncOne(FederatedCalendarEntity $calendar): int {
		$credentials = $this->getCredentials($calendar);
		$syncToken = $calendar->getSyncTokenForSabre();

		try {
			$response = $this->requestSyncReport(
				$credentials['remoteUrl'],
				$credentials['username'],
				$credentials['token'],
				$syncToken,
			);
		} catch (ClientExceptionInterface $ex) {
			if ($ex->getCode() === Http::STATUS_UNAUTHORIZED) {
				// Remote server revoked access to the calendar => remove it
				$this->backend->deleteFederatedCalendar($calendar->getId());
				$this->logger->warning("Authorization failed, remove federated calendar: {$credentials['remoteUrl']}", [
					'app' => 'dav',
				]);
				return 0;
			}
			$this->logger->error('Client exception:', ['app' => 'dav', 'exception' => $ex]);
			throw $ex;
		}

		// Process changes from remote
		$downloadedEvents = 0;
		foreach ($response['response'] as $resource => $status) {
			$objectUri = $this->getLocalObjectUri($calendar, $resource);
			if (isset($status[200])) {
				// Object created or updated
				$absoluteUrl = $this->prepareUri($credentials['remoteUrl'], $resource);
				$calendarData = $this->requestGet($absoluteUrl, $credentials['username'], $credentials['token']);
				$existingObject = $this->backend->getCalendarObject(
					$calendar->getId(),
					$objectUri,
					CalDavBackend::CALENDAR_TYPE_FEDERATED
				);
				if (!$existingObject) {
					$this->backend->createCalendarObject(
						$calendar->getId(),
						$objectUri,
						$calendarData,
						CalDavBackend::CALENDAR_TYPE_FEDERATED
					);
				} else {
					$this->backend->updateCalendarObject(
						$calendar->getId(),
						$objectUri,
						$calendarData,
						CalDavBackend::CALENDAR_TYPE_FEDERATED
					);
				}
				$downloadedEvents++;
			} else {
				// Object deleted
				$this->backend->deleteCalendarObject(
					$calendar->getId(),
					$objectUri,
					CalDavBackend::CALENDAR_TYPE_FEDERATED,
					true
				);
			}
		}

		$newSyncToken = $response['token'];

		// Check sync token format and extract the actual sync token integer
		$matches = [];
		if (!preg_match('/^http:\/\/sabre\.io\/ns\/sync\/([0-9]+)$/', $newSyncToken, $matches)) {
			$this->logger->error("Failed to sync federated calendar at {$credentials['remoteUrl']}: New sync token has unexpected format: $newSyncToken", [
				'calendar' => $calendar->toCalendarInfo(),
				'newSyncToken' => $newSyncToken,
			]);
			return 0;
		}

		$newSyncToken = (int)$matches[1];
		if ($newSyncToken !== $calendar->getSyncToken()) {
			$this->federatedCalendarMapper->updateSyncTokenAndTime(
				$calendar->getId(),
				$newSyncToken,
			);
		} else {
			$this->logger->debug("Sync Token for {$credentials['remoteUrl']} unchanged from previous sync");
			$this->federatedCalendarMapper->updateSyncTime($calendar->getId());
		}

		return $downloadedEvents;
	}

	/**
	 * Create a calendar object on the remote server.
	 *
	 * @throws BadRequest If the name can't be the name of an object in the calendar.
	 * @throws ClientExceptionInterface If the remote request fails.
	 */
	public function createCalendarObject(FederatedCalendarEntity $calendar, string $name, string $data): string {
		$credentials = $this->getCredentials($calendar);
		$objectUrl = $this->prepareObjectUri($credentials['remoteUrl'], $name);

		return $this->requestPut(
			$objectUrl,
			$credentials['username'],
			$credentials['token'],
			$data,
			'text/calendar; charset=utf-8'
		);
	}

	/**
	 * Update a calendar object on the remote server.
	 *
	 * @throws BadRequest If the name can't be the name of an object in the calendar.
	 * @throws ClientExceptionInterface If the remote request fails.
	 */
	public function updateCalendarObject(FederatedCalendarEntity $calendar, string $name, string $data): string {
		$credentials = $this->getCredentials($calendar);
		$objectUrl = $this->prepareObjectUri($credentials['remoteUrl'], $name);

		return $this->requestPut(
			$objectUrl,
			$credentials['username'],
			$credentials['token'],
			$data,
			'text/calendar; charset=utf-8'
		);
	}

	/**
	 * Delete a calendar object on the remote server.
	 *
	 * @throws BadRequest If the name can't be the name of an object in the calendar.
	 * @throws ClientExceptionInterface If the remote request fails.
	 */
	public function deleteCalendarObject(FederatedCalendarEntity $calendar, string $name): void {
		$credentials = $this->getCredentials($calendar);
		$objectUrl = $this->prepareObjectUri($credentials['remoteUrl'], $name);

		$this->requestDelete($objectUrl, $credentials['username'], $credentials['token']);
	}
}
