<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AdminAudit\Listener;

use OC\Files\Node\NonExistingFile;
use OCA\AdminAudit\Actions\Action;
use OCA\AdminAudit\IAuditLogger;
use OCA\AdminAudit\Operation;
use OCA\Files_Versions\Events\VersionDeletedEvent;
use OCA\Files_Versions\Events\VersionRestoredEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\BeforeNodeReadEvent;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;
use OCP\Preview\BeforePreviewFetchedEvent;
use Psr\Log\LoggerInterface;

/**
 * @template-implements IEventListener<BeforePreviewFetchedEvent|VersionRestoredEvent|VersionDeletedEvent|NodeRenamedEvent|NodeCreatedEvent|NodeCopiedEvent|NodeWrittenEvent|BeforeNodeReadEvent|BeforeNodeDeletedEvent>
 */
class FileEventListener extends Action implements IEventListener {
	public function __construct(
		IAuditLogger $logger,
		private LoggerInterface $systemLogger,
	) {
		parent::__construct($logger);
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof BeforePreviewFetchedEvent) {
			$this->beforePreviewFetched($event);
		} elseif ($event instanceof VersionRestoredEvent) {
			$this->versionRestored($event);
		} elseif ($event instanceof VersionDeletedEvent) {
			$this->versionDeleted($event);
		} elseif ($event instanceof NodeRenamedEvent) {
			$this->nodeRenamed($event);
		} elseif ($event instanceof NodeCreatedEvent) {
			$this->nodeCreated($event);
		} elseif ($event instanceof NodeCopiedEvent) {
			$this->nodeCopied($event);
		} elseif ($event instanceof NodeWrittenEvent) {
			$this->nodeWritten($event);
		} elseif ($event instanceof BeforeNodeReadEvent) {
			$this->beforeNodeRead($event);
		} elseif ($event instanceof BeforeNodeDeletedEvent) {
			$this->beforeNodeDeleted($event);
		}
	}

	/**
	 * Logs preview access to a file
	 */
	private function beforePreviewFetched(BeforePreviewFetchedEvent $event): void {
		try {
			$file = $event->getNode();
			$params = [
				'id' => $file->getId(),
				'width' => $event->getWidth(),
				'height' => $event->getHeight(),
				'crop' => $event->isCrop(),
				'mode' => $event->getMode(),
				'path' => $file->getPath(),
			] + $this->getRealPathParam('realPath', $file)
				+ $this->getOwnerPathParam('ownerPath', $file);
			$this->log(
				Operation::PreviewAccessed,
				$this->appendRealPathText('Preview accessed: (id: "%s", width: "%s", height: "%s" crop: "%s", mode: "%s", path: "%s")', $params),
				$params,
				array_keys($params)
			);
		} catch (InvalidPathException|NotFoundException $e) {
			$this->systemLogger->error(
				'Exception thrown in file preview: ' . $e->getMessage(), ['app' => 'admin_audit', 'exception' => $e]
			);
			return;
		}
	}

	/**
	 * Logs when a version is restored
	 */
	private function versionRestored(VersionRestoredEvent $event): void {
		$version = $event->getVersion();
		$this->log(Operation::VersionRestored, 'Version "%s" of "%s" was restored.',
			[
				'version' => $version->getRevisionId(),
				'path' => $version->getVersionPath()
			],
			['version', 'path']
		);
	}

	private function versionDeleted(VersionDeletedEvent $event): void {
		$this->log(Operation::VersionDeleted, 'Version "%s" was deleted.',
			['path' => $event->getPath() . '.v' . $event->getRevision()],
			['path']
		);
	}

	/**
	 * Logs file rename actions
	 */
	private function nodeRenamed(NodeRenamedEvent $event): void {
		try {
			$target = $event->getTarget();
			$source = $event->getSource();
			$params = [
				'newid' => $target->getId(),
				'oldpath' => $source->getPath(),
				'newpath' => $target->getPath(),
			] + $this->getRealPathParam('oldRealPath', $source)
				+ $this->getRealPathParam('newRealPath', $target)
				+ $this->getOwnerPathParam('oldOwnerPath', $source)
				+ $this->getOwnerPathParam('newOwnerPath', $target);
		} catch (InvalidPathException|NotFoundException $e) {
			$this->systemLogger->error(
				'Exception thrown in file rename: ' . $e->getMessage(), ['app' => 'admin_audit', 'exception' => $e]
			);
			return;
		}

		$this->log(
			Operation::FileRenamed,
			$this->appendRealPathText('File renamed with id "%s" from "%s" to "%s"', $params),
			$params,
			array_keys($params)
		);
	}

	/**
	 * Logs creation of files
	 */
	private function nodeCreated(NodeCreatedEvent $event): void {
		try {
			$node = $event->getNode();
			$params = [
				'id' => $node->getId(),
				'path' => $node->getPath(),
			] + $this->getRealPathParam('realPath', $node)
				+ $this->getOwnerPathParam('ownerPath', $node);
		} catch (InvalidPathException|NotFoundException $e) {
			$this->systemLogger->error(
				'Exception thrown in file create: ' . $e->getMessage(), ['app' => 'admin_audit', 'exception' => $e]
			);
			return;
		}
		if ($params['path'] === '/' || $params['path'] === '') {
			return;
		}
		$this->log(
			Operation::FileCreated,
			$this->appendRealPathText('File with id "%s" created: "%s"', $params),
			$params,
			array_keys($params)
		);
	}

	/**
	 * Logs copying of files
	 */
	private function nodeCopied(NodeCopiedEvent $event): void {
		try {
			$source = $event->getSource();
			$target = $event->getTarget();
			$params = [
				'oldid' => $source->getId(),
				'newid' => $target->getId(),
				'oldpath' => $source->getPath(),
				'newpath' => $target->getPath(),
			] + $this->getRealPathParam('oldRealPath', $source)
				+ $this->getRealPathParam('newRealPath', $target)
				+ $this->getOwnerPathParam('oldOwnerPath', $source)
				+ $this->getOwnerPathParam('newOwnerPath', $target);
		} catch (InvalidPathException|NotFoundException $e) {
			$this->systemLogger->error(
				'Exception thrown in file copy: ' . $e->getMessage(), ['app' => 'admin_audit', 'exception' => $e]
			);
			return;
		}
		$this->log(
			Operation::FileCopied,
			$this->appendRealPathText('File id copied from: "%s" to "%s", path from "%s" to "%s"', $params),
			$params,
			array_keys($params)
		);
	}

	/**
	 * Logs writing of files
	 */
	private function nodeWritten(NodeWrittenEvent $event): void {
		try {
			$node = $event->getNode();
			$params = [
				'id' => $node->getId(),
				'path' => $node->getPath(),
			] + $this->getRealPathParam('realPath', $node)
				+ $this->getOwnerPathParam('ownerPath', $node);
		} catch (InvalidPathException|NotFoundException $e) {
			$this->systemLogger->error(
				'Exception thrown in file write: ' . $e->getMessage(), ['app' => 'admin_audit', 'exception' => $e]
			);
			return;
		}
		if ($params['path'] === '/' || $params['path'] === '') {
			return;
		}

		$this->log(
			Operation::FileWritten,
			$this->appendRealPathText('File with id "%s" written to: "%s"', $params),
			$params,
			array_keys($params)
		);
	}

	/**
	 * Logs file read actions
	 */
	private function beforeNodeRead(BeforeNodeReadEvent $event): void {
		try {
			$node = $event->getNode();
			$params = [
				'id' => $node instanceof NonExistingFile ? 'not-yet-assigned' : $node->getId(),
				'path' => $node->getPath(),
			] + $this->getRealPathParam('realPath', $node)
				+ $this->getOwnerPathParam('ownerPath', $node);
		} catch (InvalidPathException|NotFoundException $e) {
			$this->systemLogger->error(
				'Exception thrown in file read: ' . $e->getMessage(), ['app' => 'admin_audit', 'exception' => $e]
			);
			return;
		}
		$this->log(
			Operation::FileRead,
			$this->appendRealPathText('File with id "%s" accessed: "%s"', $params),
			$params,
			array_keys($params)
		);
	}

	/**
	 * Logs deletions of files
	 */
	private function beforeNodeDeleted(BeforeNodeDeletedEvent $event): void {
		try {
			$node = $event->getNode();
			$params = [
				'id' => $node->getId(),
				'path' => $node->getPath(),
			] + $this->getRealPathParam('realPath', $node)
				+ $this->getOwnerPathParam('ownerPath', $node);
		} catch (InvalidPathException|NotFoundException $e) {
			$this->systemLogger->error(
				'Exception thrown in file delete: ' . $e->getMessage(), ['app' => 'admin_audit', 'exception' => $e]
			);
			return;
		}
		$this->log(
			Operation::FileDeleted,
			$this->appendRealPathText('File with id "%s" deleted: "%s"', $params),
			$params,
			array_keys($params)
		);
	}
}
