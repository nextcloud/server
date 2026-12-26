<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OCA\Files\Service\OwnershipTransferService;
use OCP\Console\IOutput;
use OCP\Constants;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\Mount\IMountManager;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Interaction\Actions\ShareAction;
use OCP\Interaction\InteractionRestrictedException;
use OCP\Interaction\Receivers\UserReceiver;
use OCP\Interaction\RestrictInteractionEvent;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
final class OwnershipTransferServiceTest extends TestCase {
	private IUser $sourceUser;
	private IUser $targetUser;
	private ?IUser $shareOwner = null;
	private ?IUser $reshareRecipient = null;
	/** @var list<string> */
	private array $outputLines = [];
	/** @var list<RestrictInteractionEvent> */
	private array $restrictInteractionEvents = [];
	private IEventDispatcher&MockObject $eventDispatcher;
	private OwnershipTransferService $service;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$userManager = Server::get(IUserManager::class);
		$this->sourceUser = $userManager->createUser(static::getUniqueID('transfer-source'), 'test');
		$this->targetUser = $userManager->createUser(static::getUniqueID('transfer-target'), 'test');
		// Object storage reports unlimited space as SPACE_UNLIMITED, which the quota check does not accept
		$this->targetUser->setQuota('1 GB');

		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->service = new OwnershipTransferService(
			Server::get(IEncryptionManager::class),
			Server::get(IShareManager::class),
			Server::get(IMountManager::class),
			Server::get(IUserMountCache::class),
			$userManager,
			Server::get(IFactory::class),
			Server::get(IRootFolder::class),
			$this->eventDispatcher,
			Server::get(IDBConnection::class),
			Server::get(ISetupManager::class),
			Server::get(IAppConfig::class),
		);
	}

	#[\Override]
	protected function tearDown(): void {
		Server::get(IAppConfig::class)->deleteKey('core', 'shareapi_allow_resharing');
		Server::get(IAppConfig::class)->deleteKey('core', 'shareapi_enabled');
		$this->restoreService(IEventDispatcher::class);
		$this->shareOwner?->delete();
		$this->reshareRecipient?->delete();
		$this->sourceUser->delete();
		$this->targetUser->delete();
		parent::tearDown();
	}

	/**
	 * Collect the dispatched RestrictInteractionEvents in $restrictInteractionEvents
	 *
	 * @param bool $restricted Whether the sharing restrictions refuse the interaction
	 */
	private function interceptRestrictInteractionEvents(bool $restricted): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use ($restricted): void {
				if (!$event instanceof RestrictInteractionEvent) {
					return;
				}
				$this->restrictInteractionEvents[] = $event;
				if ($restricted) {
					throw new InteractionRestrictedException('Restricted.', 'Sharing is restricted');
				}
			});
		// The event dispatches itself through the server container
		$this->overwriteService(IEventDispatcher::class, $dispatcher);
	}

	public function testGetTransferRestrictionChecksSharingWithRecipient(): void {
		$this->interceptRestrictInteractionEvents(false);

		$this->assertFalse($this->service->getTransferRestriction($this->sourceUser, $this->targetUser));

		$this->assertCount(1, $this->restrictInteractionEvents);
		$this->assertSame($this->sourceUser->getUID(), $this->restrictInteractionEvents[0]->userId);
		// The home folder may be transferred, but not shared, so no node is checked
		$this->assertSame([], $this->restrictInteractionEvents[0]->resources);
		$this->assertInstanceOf(ShareAction::class, $this->restrictInteractionEvents[0]->action);
		$this->assertCount(1, $this->restrictInteractionEvents[0]->receivers);
		$this->assertInstanceOf(UserReceiver::class, $this->restrictInteractionEvents[0]->receivers[0]);
		$this->assertSame($this->targetUser->getUID(), $this->restrictInteractionEvents[0]->receivers[0]->getID());
	}

	public function testGetTransferRestrictionReturnsHint(): void {
		$this->interceptRestrictInteractionEvents(true);

		$this->assertSame('Sharing is restricted', $this->service->getTransferRestriction($this->sourceUser, $this->targetUser));
	}

	public function testGetTransferRestrictionWithShareApiDisabled(): void {
		$this->interceptRestrictInteractionEvents(true);
		Server::get(IAppConfig::class)->setValueString('core', 'shareapi_enabled', 'no');

		$this->assertFalse($this->service->getTransferRestriction($this->sourceUser, $this->targetUser));
		$this->assertSame([], $this->restrictInteractionEvents);
	}

	public function testTransferLogsCriticalAction(): void {
		$this->loginAsUser($this->sourceUser->getUID());
		Server::get(IRootFolder::class)
			->getUserFolder($this->sourceUser->getUID())
			->newFolder('transfer')
			->newFile('a.txt', 'content');

		/** @var list<Event> $events */
		$events = [];
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(function (Event $event) use (&$events): void {
				$events[] = $event;
			});

		$this->service->transfer($this->sourceUser, $this->targetUser, 'transfer', null, true);

		$auditEvents = array_values(array_filter($events, static fn (Event $event): bool => $event instanceof CriticalActionPerformedEvent));
		$this->assertCount(1, $auditEvents);
		$this->assertSame('files.ownership.transferred', $auditEvents[0]->getOperation());
		$this->assertSame('Ownership of "%s" was transferred from user "%s" to user "%s" into "%s"', $auditEvents[0]->getLogMessage());
		$this->assertSame([
			'path' => 'transfer',
			'sourceUser' => $this->sourceUser->getUID(),
			'targetUser' => $this->targetUser->getUID(),
			'targetPath' => $this->targetUser->getUID() . '/files/',
			'move' => true,
		], $auditEvents[0]->getParameters());
	}

	public static function dataTransferIncomingShares(): array {
		return [
			'admin transfer hands over every share' => [Constants::PERMISSION_READ, true, false, true],
			'share with share permission' => [Constants::PERMISSION_READ | Constants::PERMISSION_SHARE, true, true, true],
			'share without share permission' => [Constants::PERMISSION_READ, true, true, false],
			'resharing disabled' => [Constants::PERMISSION_ALL, false, true, false],
		];
	}

	/**
	 * The source user moves a received share into an own folder and transfers that folder
	 */
	#[DataProvider('dataTransferIncomingShares')]
	public function testTransferIncomingShares(int $permissions, bool $allowResharing, bool $onlyReshareable, bool $expectHandedOver): void {
		$share = $this->transferFolderWithIncomingShare($permissions, $allowResharing, $onlyReshareable);

		if ($expectHandedOver) {
			$this->assertSame($this->targetUser->getUID(), $share->getSharedWith());
		} else {
			$this->assertSame($this->sourceUser->getUID(), $share->getSharedWith());
			// The folder the share was moved into is gone, so it is moved to the root
			$this->assertSame('/shared', $share->getTarget());
		}
	}

	public function testTransferKeepsIncomingShareWithUniqueName(): void {
		$this->loginAsUser($this->sourceUser->getUID());
		Server::get(IRootFolder::class)->getUserFolder($this->sourceUser->getUID())->newFolder('shared');

		$share = $this->transferFolderWithIncomingShare(Constants::PERMISSION_READ, true, true);

		$this->assertSame($this->sourceUser->getUID(), $share->getSharedWith());
		$this->assertSame('/shared (2)', $share->getTarget());
	}

	public function testTransferKeepsResharesOfIncomingShareThatStays(): void {
		$this->reshareRecipient = Server::get(IUserManager::class)->createUser(static::getUniqueID('transfer-reshare'), 'test');
		$shareManager = Server::get(IShareManager::class);

		$reshare = null;
		// The whole home folder is transferred, so all shares of the user are handed over
		$share = $this->transferFolderWithIncomingShare(Constants::PERMISSION_ALL, false, true, wrapFolder: null, beforeTransfer: function (Folder $sharedFolder) use ($shareManager, &$reshare): void {
			$reshare = $shareManager->newShare();
			$reshare->setNode($sharedFolder->get('file.txt'))
				->setShareType(IShare::TYPE_USER)
				->setSharedWith($this->reshareRecipient->getUID())
				->setSharedBy($this->sourceUser->getUID())
				->setPermissions(Constants::PERMISSION_READ);
			$reshare = $shareManager->createShare($reshare);
		});

		$this->assertSame($this->sourceUser->getUID(), $share->getSharedWith());
		$this->assertSame($this->sourceUser->getUID(), $shareManager->getShareById($reshare->getFullId())->getSharedBy());
		// The reshare is left alone instead of failing to hand it to a user who cannot access its node
		$this->assertSame([], array_values(array_filter($this->outputLines, static fn (string $line): bool => str_contains($line, '<error>'))));
	}

	/**
	 * Share a folder "shared" with the source user, who moves it into the folder $wrapFolder and transfers that folder
	 *
	 * @param ?string $wrapFolder Folder to move the share into and to transfer, or null to transfer the whole home folder
	 * @param ?\Closure(Folder): void $beforeTransfer Called with the received folder before it is moved and transferred
	 * @return IShare The share after the transfer
	 */
	private function transferFolderWithIncomingShare(int $permissions, bool $allowResharing, bool $onlyReshareable, ?string $wrapFolder = 'own', ?\Closure $beforeTransfer = null): IShare {
		$this->shareOwner = Server::get(IUserManager::class)->createUser(static::getUniqueID('transfer-owner'), 'test');
		$rootFolder = Server::get(IRootFolder::class);
		$shareManager = Server::get(IShareManager::class);

		$this->loginAsUser($this->shareOwner->getUID());
		$share = $shareManager->newShare();
		$sharedFolder = $rootFolder->getUserFolder($this->shareOwner->getUID())->newFolder('shared');
		$sharedFolder->newFile('file.txt', 'content');
		$share->setNode($sharedFolder)
			->setShareType(IShare::TYPE_USER)
			->setSharedWith($this->sourceUser->getUID())
			->setSharedBy($this->shareOwner->getUID())
			->setPermissions($permissions);
		$share = $shareManager->createShare($share);

		$this->loginAsUser($this->sourceUser->getUID());
		$sourceFolder = $rootFolder->getUserFolder($this->sourceUser->getUID());
		$receivedTarget = $shareManager->getShareById($share->getFullId(), $this->sourceUser->getUID())->getTarget();
		if ($beforeTransfer !== null) {
			$beforeTransfer($sourceFolder->get($receivedTarget));
		}
		if ($wrapFolder !== null) {
			$sourceFolder->newFolder($wrapFolder);
			$sourceFolder->get($receivedTarget)->move($sourceFolder->getPath() . '/' . $wrapFolder . '/shared');
		}

		Server::get(IAppConfig::class)->setValueBool('core', 'shareapi_allow_resharing', $allowResharing);

		$output = $this->createMock(IOutput::class);
		$output->method('writeln')
			->willReturnCallback(function (string|iterable $messages): void {
				$this->outputLines[] = is_string($messages) ? $messages : implode("\n", [...$messages]);
			});

		$this->service->transfer($this->sourceUser, $this->targetUser, $wrapFolder ?? '', $output, true, onlyReshareableIncomingShares: $onlyReshareable);

		return $shareManager->getShareById($share->getFullId(), $this->sourceUser->getUID());
	}
}
