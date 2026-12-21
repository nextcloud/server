<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OC\Core\Sharing\Recipient;

use Exception;
use NCU\Sharing\Icon\ShareIconSVG;
use NCU\Sharing\Icon\ShareIconURL;
use NCU\Sharing\ISharingManager;
use NCU\Sharing\Recipient\AShareRecipientTypeSearchCollaborator;
use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\Recipient\TShareRecipientTypeDisplayNameAddressBook;
use NCU\Sharing\Recipient\TShareRecipientTypeValidateRemote;
use NCU\Sharing\ShareAccessContext;
use OC\Core\AppInfo\Application;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\BeforeGroupDeletedEvent;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\Interaction\InteractionReceiver;
use OCP\Interaction\Receivers\GroupReceiver;
use OCP\Interaction\Receivers\RemoteGroupReceiver;
use OCP\IUser;
use OCP\L10N\IFactory;
use OCP\Share\IShare;

/**
 * @template-implements IEventListener<BeforeGroupDeletedEvent>
 */
final class GroupShareRecipientType extends AShareRecipientTypeSearchCollaborator implements IEventListener {
	use TShareRecipientTypeDisplayNameAddressBook;
	use TShareRecipientTypeValidateRemote;

	public function __construct(
		IEventDispatcher $eventDispatcher,
		private readonly IDBConnection $dbConnection,
		private readonly IGroupManager $groupManager,
		private readonly ISharingManager $manager,
	) {
	}

	#[\Override]
	public function getDisplayName(IFactory $l10nFactory): string {
		return $l10nFactory->get(Application::APP_ID)->t('Group');
	}

	#[\Override]
	public function validateRecipient(string $recipient, ?string $instance): bool {
		if ($instance !== null) {
			return $this->validateRemoteRecipient($recipient, $instance);
		}

		return $this->groupManager->groupExists($recipient);
	}

	#[\Override]
	public function getRecipients(?IUser $currentUser, mixed $arguments): array {
		if (!$currentUser instanceof IUser) {
			return [];
		}

		return $this->groupManager->getUserGroupIds($currentUser);
	}

	#[\Override]
	public function getUsers(string $recipient): array {
		return array_values($this->groupManager->get($recipient)?->getUsers() ?? []);
	}

	#[\Override]
	public function getRecipientDisplayName(string $recipient, ?string $instance): ?string {
		if ($instance !== null) {
			return $this->getRecipientDisplayNameFromAddressBook($recipient . '@' . $instance, 'CLOUD');
		}

		$displayName = $this->groupManager->getDisplayName($recipient);
		if ($displayName === '') {
			return null;
		}

		return $displayName;
	}

	#[\Override]
	public function getRecipientIcon(string $recipient, ?string $instance): null|ShareIconSVG|ShareIconURL {
		return null;
	}

	#[\Override]
	public function getRecipientInteractionReceiver(string $recipient, ?string $instance): InteractionReceiver {
		if ($instance !== null) {
			return new RemoteGroupReceiver($recipient . '@' . $instance);
		}

		return new GroupReceiver($recipient);
	}

	#[\Override]
	public function getCollaboratorTypes(): array {
		return [IShare::TYPE_GROUP, IShare::TYPE_REMOTE_GROUP];
	}

	#[\Override]
	public function getCollaboratorKeys(): array {
		return ['groups', 'remote_groups'];
	}

	#[\Override]
	public function splitRemoteInstance(): bool {
		return true;
	}

	#[\Override]
	public function handle(Event $event): void {
		try {
			$this->dbConnection->beginTransaction();
			$this->manager->onRecipientDeleted(new ShareAccessContext(overrideChecks: true), new ShareRecipient(self::class, $event->getGroup()->getGID(), null));
			$this->dbConnection->commit();
		} catch (Exception $exception) {
			$this->dbConnection->rollBack();
			throw $exception;
		}
	}
}
