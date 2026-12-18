<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesReminders\Service;

use DateTime;
use DateTimeZone;
use OCA\FilesReminders\AppInfo\Application;
use OCA\FilesReminders\Db\Reminder;
use OCA\FilesReminders\Db\ReminderMapper;
use OCA\FilesReminders\Exception\NodeNotFoundException;
use OCA\FilesReminders\Exception\ReminderNotFoundException;
use OCA\FilesReminders\Model\RichReminder;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use OCP\User\Exceptions\UserNotFoundException;
use Psr\Log\LoggerInterface;
use Throwable;

class ReminderService {

	private ICache $cache;

	/**
	 * Reminders preloaded for whole folders, not capped like $cache
	 * so listings of large folders don't fall back to one query per file.
	 *
	 * @var array<string, Reminder|false>
	 */
	private array $folderCache = [];

	public function __construct(
		protected IUserManager $userManager,
		protected IURLGenerator $urlGenerator,
		protected INotificationManager $notificationManager,
		protected ReminderMapper $reminderMapper,
		protected IRootFolder $root,
		protected LoggerInterface $logger,
		protected ICacheFactory $cacheFactory,
	) {
		$this->cache = $this->cacheFactory->createInMemory();
	}

	public function cacheFolder(IUser $user, Folder $folder): void {
		$reminders = $this->reminderMapper->findAllInFolder($user, $folder);
		$reminderMap = [];
		foreach ($reminders as $reminder) {
			$reminderMap[$reminder->getFileId()] = $reminder;
		}

		$nodes = $folder->getDirectoryListing();
		foreach ($nodes as $node) {
			$this->folderCache["{$user->getUID()}-{$node->getId()}"] = $reminderMap[$node->getId()] ?? false;
		}
	}

	/**
	 * @throws NodeNotFoundException
	 */
	public function getDueForUser(IUser $user, int $fileId, bool $checkNode = true): ?RichReminder {
		if ($checkNode) {
			$this->checkNode($user, $fileId);
		}
		$reminder = $this->findDueReminder($user, $fileId);
		return $reminder === null ? null : new RichReminder($reminder, $this->root);
	}

	private function findDueReminder(IUser $user, int $fileId): ?Reminder {
		$cacheKey = "{$user->getUID()}-$fileId";
		/** @var null|false|Reminder $cachedReminder */
		$cachedReminder = $this->folderCache[$cacheKey] ?? $this->cache->get($cacheKey);
		if ($cachedReminder === false) {
			return null;
		}
		if ($cachedReminder instanceof Reminder) {
			if ($cachedReminder->getDueDate() < new DateTime()) {
				$this->cache->remove($cacheKey);
				unset($this->folderCache[$cacheKey]);
				return null;
			}
			return $cachedReminder;
		}

		try {
			$reminder = $this->reminderMapper->findDueForUser($user, $fileId);
			// If reminder is in the past, do not return it and do not cache it.
			if ($reminder->getDueDate() < new DateTime()) {
				return null;
			}

			$this->setCached($user->getUID(), $fileId, $reminder);
			return $reminder;
		} catch (DoesNotExistException $e) {
			$this->setCached($user->getUID(), $fileId, false);
			return null;
		}
	}

	/**
	 * @return RichReminder[]
	 */
	public function getAll(?IUser $user = null) {
		$reminders = ($user !== null)
			? $this->reminderMapper->findAllForUser($user)
			: $this->reminderMapper->findAll();
		return array_map(
			fn (Reminder $reminder) => new RichReminder($reminder, $this->root),
			$reminders,
		);
	}

	/**
	 * @return bool true if created, false if updated
	 *
	 * @throws NodeNotFoundException
	 */
	public function createOrUpdate(IUser $user, int $fileId, DateTime $dueDate): bool {
		$now = new DateTime('now', new DateTimeZone('UTC'));
		$this->checkNode($user, $fileId);
		$reminder = $this->findDueReminder($user, $fileId);
		if ($reminder === null) {
			$reminder = new Reminder();
			$reminder->setUserId($user->getUID());
			$reminder->setFileId($fileId);
			$reminder->setDueDate($dueDate);
			$reminder->setUpdatedAt($now);
			$reminder->setCreatedAt($now);
			$this->reminderMapper->insert($reminder);
			$this->setCached($user->getUID(), $fileId, $reminder);
			return true;
		}
		$reminder->setDueDate($dueDate);
		$reminder->setUpdatedAt($now);
		$this->reminderMapper->update($reminder);
		$this->setCached($user->getUID(), $fileId, $reminder);
		return false;
	}

	/**
	 * @throws NodeNotFoundException
	 * @throws ReminderNotFoundException
	 */
	public function remove(IUser $user, int $fileId): void {
		$this->checkNode($user, $fileId);
		$reminder = $this->getDueForUser($user, $fileId);
		if ($reminder === null) {
			throw new ReminderNotFoundException();
		}
		$this->deleteReminder($reminder);
	}

	public function removeAllForNode(Node $node): void {
		$reminders = $this->reminderMapper->findAllForNode($node);
		foreach ($reminders as $reminder) {
			$this->deleteReminder($reminder);
		}
	}

	public function removeAllForUser(IUser $user): void {
		$reminders = $this->reminderMapper->findAllForUser($user);
		foreach ($reminders as $reminder) {
			$this->deleteReminder($reminder);
		}
	}

	/**
	 * @throws DoesNotExistException
	 * @throws UserNotFoundException
	 */
	public function send(Reminder $reminder): void {
		if ($reminder->getNotified()) {
			return;
		}

		$user = $this->userManager->get($reminder->getUserId());
		if ($user === null) {
			throw UserNotFoundException::createForUser($reminder->getUserId());
		}

		$notification = $this->notificationManager->createNotification();
		$notification
			->setApp(Application::APP_ID)
			->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath('files', 'folder.svg')))
			->setUser($user->getUID())
			->setObject('reminder', (string)$reminder->getId())
			->setSubject('reminder-due', [
				'fileId' => $reminder->getFileId(),
			])
			->setDateTime($reminder->getDueDate());

		try {
			$this->notificationManager->notify($notification);
			$this->reminderMapper->markNotified($reminder);
			$this->setCached($user->getUID(), $reminder->getFileId(), $reminder);
		} catch (Throwable $th) {
			$this->logger->error($th->getMessage(), $th->getTrace());
		}
	}

	public function cleanUp(?int $limit = null): void {
		$buffer = (new DateTime())
			->setTimezone(new DateTimeZone('UTC'))
			->modify('-1 day');
		$reminders = $this->reminderMapper->findNotified($buffer, $limit);
		foreach ($reminders as $reminder) {
			$this->deleteReminder($reminder);
		}
	}

	private function deleteReminder(Reminder $reminder): void {
		$this->reminderMapper->delete($reminder);
		$this->setCached($reminder->getUserId(), $reminder->getFileId(), false);
	}

	private function setCached(string $userId, int $fileId, Reminder|false $reminder): void {
		$this->cache->set("$userId-$fileId", $reminder);
		unset($this->folderCache["$userId-$fileId"]);
	}

	/**
	 * @throws NodeNotFoundException
	 */
	private function checkNode(IUser $user, int $fileId): void {
		$userFolder = $this->root->getUserFolder($user->getUID());
		$node = $userFolder->getFirstNodeById($fileId);
		if ($node === null) {
			throw new NodeNotFoundException();
		}
	}
}
