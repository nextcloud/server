<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Listener;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\FilesMetadata\Exceptions\FilesMetadataException;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\IUserSession;
use Override;
use Psr\Log\LoggerInterface;

/**
 * Stores the creator of a node into its metadata, so it's never lost on storages
 * with no owner and traceability can be maintained.
 *
 * @template-implements IEventListener<NodeCreatedEvent>
 */
class CreatorMetadataListener implements IEventListener {

	public const string METADATA_CREATOR_KEY = 'files-creator';

	public function __construct(
		private readonly IUserSession $userSession,
		private readonly IFilesMetadataManager $metadataManager,
		private readonly LoggerInterface $logger,
	) {
	}

	#[Override]
	public function handle(Event $event): void {
		if (!$event instanceof NodeCreatedEvent) {
			return;
		}

		$user = $this->userSession->getUser();
		if ($user === null) {
			return;
		}

		$metadata = $this->metadataManager->getMetadataForNode($event->getNode(), true);
		$metadata->setString(self::METADATA_CREATOR_KEY, $user->getUID());

		try {
			$this->metadataManager->saveMetadata($metadata);
		} catch (FilesMetadataException $e) {
			$this->logger->error('Could not store creator metadata for a file', ['exception' => $e, 'path' => $event->getNode()->getPath()]);
		}
	}
}
