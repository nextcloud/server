<?php

/**
 * SPDX-FileCopyrightText: 2016-2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Sharing\Tests\Controller;

use OC\Files\Cache\CacheDependencies;
use OC\Files\Storage\Wrapper\Wrapper;
use OC\Files\View;
use OC\OneTimePassword\OneTimePassword;
use OCA\Federation\TrustedServers;
use OCA\Files_Sharing\Controller\ShareAPIController;
use OCA\Files_Sharing\External\Storage;
use OCA\Files_Sharing\SharedMount;
use OCA\Files_Sharing\SharedStorage;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\Constants;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Mount\IShareOwnerlessMount;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDateTimeZone;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IPreview;
use OCP\IRequest;
use OCP\ITagManager;
use OCP\ITags;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use OCP\Mail\IMailer;
use OCP\OneTimePassword\IManager as IOTPManager;
use OCP\Security\ISecureRandom;
use OCP\Server;
use OCP\Share\Exceptions\GenericShareException;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IAttributes as IShareAttributes;
use OCP\Share\IManager;
use OCP\Share\IProviderFactory;
use OCP\Share\IShare;
use OCP\UserStatus\IManager as IUserStatusManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Test\TestCase;
use Test\Traits\EmailValidatorTrait;

/**
 * Internal mock to allow mocking the Talk controller used for room shares,
 * needed when Talk is not installed during tests (PHPUnit does not allow mocking of non-existing classes).
 */
interface InternalTalkShareAPIController {
	public function formatShare(IShare $share): array;
	public function canAccessShare(IShare $share, string $user): bool;
	public function createShare(IShare $share, string $shareWith, int $permissions, string $expireDate): void;
}

/**
 * Class ShareAPIControllerTest
 *
 * @package OCA\Files_Sharing\Tests\Controller
 */
class ShareAPIControllerTest extends TestCase {
	use EmailValidatorTrait;

	private string $appName = 'files_sharing';
	private string $currentUser;

	private ShareAPIController $ocs;

	private IManager&MockObject $shareManager;
	private IOTPManager&MockObject $otpManager;
	private IGroupManager&MockObject $groupManager;
	private IUserManager&MockObject $userManager;
	private IRequest&MockObject $request;
	private IRootFolder&MockObject $rootFolder;
	private IURLGenerator&MockObject $urlGenerator;
	private IL10N&MockObject $l;
	private IConfig&MockObject $config;
	private IAppConfig&MockObject $appConfig;
	private IAppManager&MockObject $appManager;
	private ContainerInterface&MockObject $serverContainer;
	private IUserStatusManager&MockObject $userStatusManager;
	private IPreview&MockObject $previewManager;
	private IDateTimeZone&MockObject $dateTimeZone;
	private LoggerInterface&MockObject $logger;
	private IProviderFactory&MockObject $factory;
	private IMailer&MockObject $mailer;
	private ITagManager&MockObject $tagManager;
	private TrustedServers&MockObject $trustedServers;

	protected function setUp(): void {
		parent::setUp();
		$this->shareManager = $this->createMock(IManager::class);
		$this->shareManager
			->expects($this->any())
			->method('shareApiEnabled')
			->willReturn(true);
		$this->shareManager
			->expects($this->any())
			->method('shareProviderExists')->willReturn(true);
		$this->otpManager = $this->createMock(IOTPManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->request = $this->createMock(IRequest::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->currentUser = 'currentUser';

		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')
			->willReturnCallback(function ($text, $parameters = []) {
				return vsprintf($text, $parameters);
			});
		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->serverContainer = $this->createMock(ContainerInterface::class);
		$this->userStatusManager = $this->createMock(IUserStatusManager::class);
		$this->previewManager = $this->createMock(IPreview::class);
		$this->previewManager->method('isAvailable')
			->willReturnCallback(function ($fileInfo) {
				return $fileInfo->getMimeType() === 'mimeWithPreview';
			});
		$this->dateTimeZone = $this->createMock(IDateTimeZone::class);
		$this->dateTimeZone->method('getTimeZone')
			->willReturn(new \DateTimeZone('UTC'));
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->factory = $this->createMock(IProviderFactory::class);
		$this->mailer = $this->createMock(IMailer::class);
		$this->tagManager = $this->createMock(ITagManager::class);
		$this->trustedServers = $this->createMock(TrustedServers::class);

		$this->ocs = new ShareAPIController(
			$this->appName,
			$this->request,
			$this->shareManager,
			$this->otpManager,
			$this->groupManager,
			$this->userManager,
			$this->rootFolder,
			$this->urlGenerator,
			$this->l,
			$this->config,
			$this->appConfig,
			$this->appManager,
			$this->serverContainer,
			$this->userStatusManager,
			$this->previewManager,
			$this->dateTimeZone,
			$this->logger,
			$this->factory,
			$this->mailer,
			$this->tagManager,
			$this->getEmailValidatorWithStrictEmailCheck(),
			$this->trustedServers,
			Server::get(ISecureRandom::class),
			$this->currentUser,
		);

	}

	private function mockFormatShare(): ShareAPIController&MockObject {
		return $this->getMockBuilder(ShareAPIController::class)
			->setConstructorArgs([
				$this->appName,
				$this->request,
				$this->shareManager,
				$this->otpManager,
				$this->groupManager,
				$this->userManager,
				$this->rootFolder,
				$this->urlGenerator,
				$this->l,
				$this->config,
				$this->appConfig,
				$this->appManager,
				$this->serverContainer,
				$this->userStatusManager,
				$this->previewManager,
				$this->dateTimeZone,
				$this->logger,
				$this->factory,
				$this->mailer,
				$this->tagManager,
				$this->getEmailValidatorWithStrictEmailCheck(),
				$this->trustedServers,
				Server::get(ISecureRandom::class),
				$this->currentUser,
			])->onlyMethods(['formatShare'])
			->getMock();
	}

	private function newShare() {
		return Server::get(IManager::class)->newShare();
	}

	private function mockShareAttributes() {
		$formattedShareAttributes = [
			[
				'scope' => 'permissions',
				'key' => 'download',
				'value' => true
			]
		];

		$shareAttributes = $this->createMock(IShareAttributes::class);
		$shareAttributes->method('toArray')->willReturn($formattedShareAttributes);
		$shareAttributes->method('getAttribute')->with('permissions', 'download')->willReturn(true);

		// send both IShare attributes class and expected json string
		return [$shareAttributes, \json_encode($formattedShareAttributes)];
	}

	public function testDeleteShareShareNotFound(): void {
		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Wrong share ID, share does not exist');

		$this->shareManager
			->expects($this->exactly(6))
			->method('getShareById')
			->willReturnCallback(function ($id): void {
				if ($id === 'ocinternal:42' || $id === 'ocRoomShare:42' || $id === 'ocFederatedSharing:42' || $id === 'ocCircleShare:42' || $id === 'ocMailShare:42' || $id === 'deck:42') {
					throw new ShareNotFound();
				} else {
					throw new \Exception();
				}
			});

		$this->shareManager->method('outgoingServer2ServerSharesAllowed')->willReturn(true);

		$this->ocs->deleteShare(42);
	}

	public function testDeleteShare(): void {
		$node = $this->getMockBuilder(File::class)->getMock();

		$share = $this->newShare();
		$share->setSharedBy($this->currentUser)
			->setNode($node)
			->setPermissions(Constants::PERMISSION_ALL);
		$this->shareManager
			->expects($this->once())
			->method('getShareById')
			->with('ocinternal:42')
			->willReturn($share);
		$this->shareManager
			->expects($this->once())
			->method('deleteShare')
			->with($share);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$expected = new DataResponse();
		$result = $this->ocs->deleteShare(42);

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testDeleteShareLocked(): void {
		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Could not delete share');

		$node = $this->getMockBuilder(File::class)->getMock();
		$node->method('getId')->willReturn(1);

		$share = $this->newShare();
		$share->setNode($node);

		$userFolder = $this->getMockBuilder(IUserFolder::class)->getMock();
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with($share->getNodeId())
			->willReturn([$node]);

		$this->shareManager
			->expects($this->once())
			->method('getShareById')
			->with('ocinternal:42')
			->willReturn($share);

		$this->shareManager
			->expects($this->never())
			->method('deleteShare')
			->with($share);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED)
			->willThrowException(new LockedException('mypath'));

		$this->assertFalse($this->invokePrivate($this->ocs, 'canDeleteFromSelf', [$share]));
		$this->assertFalse($this->invokePrivate($this->ocs, 'canDeleteShare', [$share]));

		$this->ocs->deleteShare(42);
	}

	/**
	 * You can always remove a share that was shared with you
	 */
	public function testDeleteShareWithMe(): void {
		$node = $this->getMockBuilder(File::class)->getMock();

		$share = $this->newShare();
		$share->setSharedWith($this->currentUser)
			->setShareType(IShare::TYPE_USER)
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($node);

		$this->shareManager
			->expects($this->once())
			->method('getShareById')
			->with('ocinternal:42')
			->willReturn($share);

		$this->shareManager
			->expects($this->once())
			->method('deleteShare')
			->with($share);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->assertFalse($this->invokePrivate($this->ocs, 'canDeleteFromSelf', [$share]));
		$this->assertTrue($this->invokePrivate($this->ocs, 'canDeleteShare', [$share]));

		$this->ocs->deleteShare(42);
	}

	/**
	 * You can always delete a share you own
	 */
	public function testDeleteShareOwner(): void {
		$node = $this->getMockBuilder(File::class)->getMock();

		$share = $this->newShare();
		$share->setSharedBy($this->currentUser)
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($node);

		$this->shareManager
			->expects($this->once())
			->method('getShareById')
			->with('ocinternal:42')
			->willReturn($share);

		$this->shareManager
			->expects($this->once())
			->method('deleteShare')
			->with($share);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->assertFalse($this->invokePrivate($this->ocs, 'canDeleteFromSelf', [$share]));
		$this->assertTrue($this->invokePrivate($this->ocs, 'canDeleteShare', [$share]));

		$this->ocs->deleteShare(42);
	}

	/**
	 * You can always delete a share when you own
	 * the file path it belong to
	 */
	public function testDeleteShareFileOwner(): void {
		$node = $this->getMockBuilder(File::class)->getMock();
		$node->method('getId')->willReturn(1);

		$share = $this->newShare();
		$share->setShareOwner($this->currentUser)
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($node);

		$this->shareManager
			->expects($this->once())
			->method('getShareById')
			->with('ocinternal:42')
			->willReturn($share);

		$this->shareManager
			->expects($this->once())
			->method('deleteShare')
			->with($share);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->assertFalse($this->invokePrivate($this->ocs, 'canDeleteFromSelf', [$share]));
		$this->assertTrue($this->invokePrivate($this->ocs, 'canDeleteShare', [$share]));

		$this->ocs->deleteShare(42);
	}

	/**
	 * You can remove (the mountpoint, not the share)
	 * a share if you're in the group the share is shared with
	 */
	public function testDeleteSharedWithMyGroup(): void {
		$node = $this->getMockBuilder(File::class)->getMock();
		$node->method('getId')->willReturn(1);

		$share = $this->newShare();
		$share->setShareType(IShare::TYPE_GROUP)
			->setSharedWith('group')
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($node);

		$this->shareManager
			->expects($this->once())
			->method('getShareById')
			->with('ocinternal:42')
			->willReturn($share);

		// canDeleteShareFromSelf
		$user = $this->createMock(IUser::class);
		$group = $this->getMockBuilder(IGroup::class)->getMock();
		$this->groupManager
			->method('get')
			->with('group')
			->willReturn($group);
		$this->userManager
			->method('get')
			->with($this->currentUser)
			->willReturn($user);
		$group->method('inGroup')
			->with($user)
			->willReturn(true);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$userFolder = $this->getMockBuilder(IUserFolder::class)->getMock();
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with($share->getNodeId())
			->willReturn([$share->getNode()]);

		$this->shareManager->expects($this->once())
			->method('deleteFromSelf')
			->with($share, $this->currentUser);

		$this->shareManager->expects($this->never())
			->method('deleteShare');

		$this->assertTrue($this->invokePrivate($this->ocs, 'canDeleteShareFromSelf', [$share]));
		$this->assertFalse($this->invokePrivate($this->ocs, 'canDeleteShare', [$share]));

		$this->ocs->deleteShare(42);
	}

	/**
	 * You cannot remove a share if you're not
	 * in the group the share is shared with
	 */
	public function testDeleteSharedWithGroupIDontBelongTo(): void {
		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Wrong share ID, share does not exist');

		$node = $this->getMockBuilder(File::class)->getMock();
		$node->method('getId')->willReturn(42);

		$share = $this->newShare();
		$share->setShareType(IShare::TYPE_GROUP)
			->setSharedWith('group')
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($node);

		$this->shareManager
			->expects($this->once())
			->method('getShareById')
			->with('ocinternal:42')
			->willReturn($share);

		// canDeleteShareFromSelf
		$user = $this->createMock(IUser::class);
		$group = $this->getMockBuilder(IGroup::class)->getMock();
		$this->groupManager
			->method('get')
			->with('group')
			->willReturn($group);
		$this->userManager
			->method('get')
			->with($this->currentUser)
			->willReturn($user);
		$group->method('inGroup')
			->with($user)
			->willReturn(false);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$userFolder = $this->getMockBuilder(IUserFolder::class)->getMock();
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with($share->getNodeId())
			->willReturn([$share->getNode()]);

		$this->shareManager->expects($this->never())
			->method('deleteFromSelf');

		$this->shareManager->expects($this->never())
			->method('deleteShare');

		$this->assertFalse($this->invokePrivate($this->ocs, 'canDeleteShareFromSelf', [$share]));
		$this->assertFalse($this->invokePrivate($this->ocs, 'canDeleteShare', [$share]));

		$this->ocs->deleteShare(42);
	}

	public function testDeleteShareOwnerless(): void {
		$ocs = $this->mockFormatShare();

		$mount = $this->createMock(IShareOwnerlessMount::class);

		$file = $this->createMock(File::class);
		$file
			->expects($this->exactly(2))
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_SHARE);
		$file
			->expects($this->once())
			->method('getMountPoint')
			->willReturn($mount);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getById')
			->with(2)
			->willReturn([$file]);
		$userFolder->method('getFirstNodeById')
			->with(2)
			->willReturn($file);

		$this->rootFolder
			->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$share = $this->createMock(IShare::class);
		$share
			->expects($this->once())
			->method('getNode')
			->willReturn($file);
		$share
			->expects($this->exactly(2))
			->method('getNodeId')
			->willReturn(2);
		$share
			->expects($this->exactly(2))
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_SHARE);

		$this->shareManager
			->expects($this->once())
			->method('getShareById')
			->with('ocinternal:1', $this->currentUser)
			->willReturn($share);

		$this->shareManager
			->expects($this->once())
			->method('deleteShare')
			->with($share);

		$result = $ocs->deleteShare(1);
		$this->assertInstanceOf(DataResponse::class, $result);
	}

	/*
	 * FIXME: Enable once we have a federated Share Provider

	public function testGetGetShareNotExists() {
		$this->shareManager
			->expects($this->once())
			->method('getShareById')
			->with('ocinternal:42', 'currentUser')
			->will($this->throwException(new \OC\Share20\Exception\ShareNotFound()));

		$expected = new \OC\OCS\Result(null, 404, 'wrong share ID, share does not exist.');
		$this->assertEquals($expected, $this->ocs->getShare(42));
	}
	*/

	public function createShare(
		string $id,
		int $shareType,
		?string $sharedWith,
		string $sharedBy,
		string $shareOwner,
		File|Folder|null $node,
		int $permissions,
		int $shareTime,
		?\DateTime $expiration,
		int $parent,
		string $target,
		int $mail_send,
		string $note = '',
		?string $token = null,
		?string $password = null,
		string $label = '',
		?IShareAttributes $attributes = null,
		?OneTimePassword $otp = null,
	): MockObject {
		$share = $this->createMock(IShare::class);
		$share->method('getId')->willReturn($id);
		$share->method('getShareType')->willReturn($shareType);
		$share->method('getSharedWith')->willReturn($sharedWith);
		$share->method('getSharedBy')->willReturn($sharedBy);
		$share->method('getShareOwner')->willReturn($shareOwner);
		$share->method('getNode')->willReturn($node);
		$share->method('getPermissions')->willReturn($permissions);
		$share->method('getNote')->willReturn($note);
		$share->method('getLabel')->willReturn($label);
		$share->method('getAttributes')->willReturn($attributes);
		$time = new \DateTime();
		$time->setTimestamp($shareTime);
		$share->method('getShareTime')->willReturn($time);
		$share->method('getExpirationDate')->willReturn($expiration);
		$share->method('getTarget')->willReturn($target);
		$share->method('getMailSend')->willReturn($mail_send);
		$share->method('getToken')->willReturn($token);
		$share->method('getPassword')->willReturn($password);
		$share->method('getOneTimePassword')->willReturn($otp);
		$share->method('isPasswordProtected')->willReturn(!empty($password) || $otp !== null);

		if ($shareType === IShare::TYPE_USER
			|| $shareType === IShare::TYPE_GROUP
			|| $shareType === IShare::TYPE_LINK) {
			$share->method('getFullId')->willReturn('ocinternal:' . $id);
		}

		return $share;
	}

	public static function dataGetShare(): array {
		$data = [];

		$file = [
			'class' => File::class,
			'id' => 1,
			'path' => 'file',
			'mimeType' => 'myMimeType',
		];

		$folder = [
			'class' => Folder::class,
			'id' => 2,
			'path' => 'folder',
			'mimeType' => 'myFolderMimeType',
		];

		// File shared with user
		$share = [
			'100',
			IShare::TYPE_USER,
			'userId',
			'initiatorId',
			'ownerId',
			$file,
			4,
			5,
			null,
			6,
			'target',
			0,
			'personal note',
			null,
			null,
			'',
			[],
		];
		$expected = [
			'id' => '100',
			'share_type' => IShare::TYPE_USER,
			'share_with' => 'userId',
			'share_with_displayname' => 'userDisplay',
			'share_with_displayname_unique' => 'userId@example.com',
			'uid_owner' => 'initiatorId',
			'displayname_owner' => 'initiatorDisplay',
			'item_type' => 'file',
			'item_source' => 1,
			'file_source' => 1,
			'file_target' => 'target',
			'file_parent' => 3,
			'token' => null,
			'expiration' => null,
			'permissions' => 4,
			'stime' => 5,
			'parent' => null,
			'storage_id' => 'STORAGE',
			'path' => 'file',
			'storage' => 101,
			'mail_send' => 0,
			'uid_file_owner' => 'ownerId',
			'note' => 'personal note',
			'label' => '',
			'displayname_file_owner' => 'ownerDisplay',
			'mimetype' => 'myMimeType',
			'has_preview' => false,
			'hide_download' => 0,
			'can_edit' => false,
			'can_delete' => false,
			'item_size' => 123465,
			'item_mtime' => 1234567890,
			'item_permissions' => 4,
			'is-mount-root' => false,
			'mount-type' => '',
			'original_displayname' => null,
			'otp_provider' => null,
			'otp_recipient' => null,
		];
		$data['File shared with user'] = [$share, $expected, true];

		// Folder shared with group
		$share = [
			'101',
			IShare::TYPE_GROUP,
			'groupId',
			'initiatorId',
			'ownerId',
			$folder,
			4,
			5,
			null,
			6,
			'target',
			0,
			'personal note',
			null,
			null,
			'',
			[],
		];
		$expected = [
			'id' => '101',
			'share_type' => IShare::TYPE_GROUP,
			'share_with' => 'groupId',
			'share_with_displayname' => 'groupId',
			'uid_owner' => 'initiatorId',
			'displayname_owner' => 'initiatorDisplay',
			'item_type' => 'folder',
			'item_source' => 2,
			'file_source' => 2,
			'file_target' => 'target',
			'file_parent' => 3,
			'token' => null,
			'expiration' => null,
			'permissions' => 4,
			'stime' => 5,
			'parent' => null,
			'storage_id' => 'STORAGE',
			'path' => 'folder',
			'storage' => 101,
			'mail_send' => 0,
			'uid_file_owner' => 'ownerId',
			'note' => 'personal note',
			'label' => '',
			'displayname_file_owner' => 'ownerDisplay',
			'mimetype' => 'myFolderMimeType',
			'has_preview' => false,
			'hide_download' => 0,
			'can_edit' => false,
			'can_delete' => false,
			'item_size' => 123465,
			'item_mtime' => 1234567890,
			'item_permissions' => 4,
			'is-mount-root' => false,
			'mount-type' => '',
			'original_displayname' => null,
			'otp_provider' => null,
			'otp_recipient' => null,
		];
		$data['Folder shared with group'] = [$share, $expected, true];

		// File shared by link with Expire
		$expire = \DateTime::createFromFormat('Y-m-d H:i:s', '2000-01-02 23:59:59');
		$share = [
			'101',
			IShare::TYPE_LINK,
			null,
			'initiatorId',
			'ownerId',
			$folder,
			4,
			5,
			$expire,
			6,
			'target',
			0,
			'personal note',
			'token',
			'password',
			'first link share',
			null,
			(new OneTimePassword('mock', 'recipient'))->setId(5)
		];
		$expected = [
			'id' => '101',
			'share_type' => IShare::TYPE_LINK,
			'password' => 'redacted',
			'share_with' => 'redacted',
			'share_with_displayname' => '(Shared link)',
			'send_password_by_talk' => false,
			'uid_owner' => 'initiatorId',
			'displayname_owner' => 'initiatorDisplay',
			'item_type' => 'folder',
			'item_source' => 2,
			'file_source' => 2,
			'file_target' => 'target',
			'file_parent' => 3,
			'token' => null,
			'expiration' => '2000-01-02 23:59:59',
			'permissions' => 4,
			'attributes' => null,
			'stime' => 5,
			'parent' => null,
			'storage_id' => 'STORAGE',
			'path' => 'folder',
			'storage' => 101,
			'mail_send' => 0,
			'url' => null,
			'uid_file_owner' => 'ownerId',
			'note' => 'personal note',
			'label' => 'first link share',
			'displayname_file_owner' => 'ownerDisplay',
			'mimetype' => 'myFolderMimeType',
			'has_preview' => false,
			'hide_download' => 0,
			'can_edit' => false,
			'can_delete' => false,
			'item_size' => 123465,
			'item_mtime' => 1234567890,
			'item_permissions' => 4,
			'is-mount-root' => false,
			'mount-type' => '',
			'original_displayname' => null,
			'otp_provider' => 'mock',
			'otp_recipient' => 'recipient',
		];
		$data['File shared by link with Expire'] = [$share, $expected, false];

		return $data;
	}

	#[\PHPUnit\Framework\Attributes\Group(name: 'OTP')]
	#[DataProvider(methodName: 'dataGetShare')]
	public function testGetShare(array $shareParams, array $result, bool $attributes): void {

		$cache = $this->createMock(ICache::class);
		$cache->method('getNumericStorageId')->willReturn(101);

		$storage = $this->createMock(IStorage::class);
		$storage->method('getId')->willReturn('STORAGE');
		$storage->method('getCache')->willReturn($cache);

		$parentFolder = $this->createMock(Folder::class);
		$parentFolder->method('getId')->willReturn(3);

		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getMountType')->willReturn('');

		$nodeParams = $shareParams[5];
		$node = $this->createMock($nodeParams['class']);
		$node->method('getId')->willReturn($nodeParams['id']);
		$node->method('getPath')->willReturn($nodeParams['path']);
		$node->method('getStorage')->willReturn($storage);
		$node->method('getParent')->willReturn($parentFolder);
		$node->method('getSize')->willReturn(123465);
		$node->method('getMTime')->willReturn(1234567890);
		$node->method('getMimeType')->willReturn($nodeParams['mimeType']);
		$node->method('getMountPoint')->willReturn($mountPoint);

		$shareParams[5] = $node;

		if ($attributes) {
			[$shareAttributes, $shareAttributesReturnJson] = $this->mockShareAttributes();
			$result['attributes'] = $shareAttributesReturnJson;
			$shareParams[16] = $shareAttributes;
		}

		$share = $this->createShare(...$shareParams);
		/** @var ShareAPIController&MockObject $ocs */
		$ocs = $this->getMockBuilder(ShareAPIController::class)
			->setConstructorArgs([
				$this->appName,
				$this->request,
				$this->shareManager,
				$this->otpManager,
				$this->groupManager,
				$this->userManager,
				$this->rootFolder,
				$this->urlGenerator,
				$this->l,
				$this->config,
				$this->appConfig,
				$this->appManager,
				$this->serverContainer,
				$this->userStatusManager,
				$this->previewManager,
				$this->dateTimeZone,
				$this->logger,
				$this->factory,
				$this->mailer,
				$this->tagManager,
				$this->getEmailValidatorWithStrictEmailCheck(),
				$this->trustedServers,
				Server::get(ISecureRandom::class),
				$this->currentUser,
			])
			->onlyMethods(['canAccessShare'])
			->getMock();

		$ocs->expects($this->any())
			->method('canAccessShare')
			->willReturn(true);

		$this->shareManager
			->expects($this->any())
			->method('getShareById')
			->with($share->getFullId(), 'currentUser')
			->willReturn($share);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder
			->method('getRelativePath')
			->willReturnArgument(0);

		$userFolder->method('getById')
			->with($share->getNodeId())
			->willReturn([$share->getNode()]);
		$userFolder->method('getFirstNodeById')
			->with($share->getNodeId())
			->willReturn($share->getNode());

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$this->urlGenerator
			->method('linkToRouteAbsolute')
			->willReturn('url');

		$initiator = $this->getMockBuilder(IUser::class)->getMock();
		$initiator->method('getUID')->willReturn('initiatorId');
		$initiator->method('getDisplayName')->willReturn('initiatorDisplay');

		$owner = $this->getMockBuilder(IUser::class)->getMock();
		$owner->method('getUID')->willReturn('ownerId');
		$owner->method('getDisplayName')->willReturn('ownerDisplay');

		$user = $this->getMockBuilder(IUser::class)->getMock();
		$user->method('getUID')->willReturn('userId');
		$user->method('getDisplayName')->willReturn('userDisplay');
		$user->method('getSystemEMailAddress')->willReturn('userId@example.com');

		$group = $this->getMockBuilder(IGroup::class)->getMock();
		$group->method('getGID')->willReturn('groupId');

		$this->userManager->method('get')->willReturnMap([
			['userId', $user],
			['initiatorId', $initiator],
			['ownerId', $owner],
		]);
		$this->groupManager->method('get')->willReturnMap([
			['group', $group],
		]);
		$this->dateTimeZone->method('getTimezone')->willReturn(new \DateTimeZone('UTC'));

		$data = $ocs->getShare((string)$share->getId())->getData()[0];
		$this->assertEquals($result, $data);
	}

	public function testGetShareIncludesTheSourceNameWhenTheReceivedShareWasRenamed(): void {
		$cacheEntry = $this->createMock(ICacheEntry::class);
		$cacheEntry->method('getName')->willReturn('Project-A');

		$mountedShare = $this->createMock(IShare::class);
		$mountedShare->method('getNodeCacheEntry')->willReturn($cacheEntry);
		$mountedShare->method('getTarget')->willReturn('/Project-A-with-Alice');

		$cache = $this->createMock(ICache::class);
		$cache->method('getNumericStorageId')->willReturn(101);

		$storage = $this->getMockBuilder(SharedStorage::class)
			->setConstructorArgs([[
				'ownerView' => $this->createMock(View::class),
				'logger' => $this->logger,
				'shareManager' => $this->shareManager,
				'cacheDependencies' => $this->createMock(CacheDependencies::class),
				'rootFolder' => $this->rootFolder,
				'appConfig' => $this->appConfig,
				'superShare' => $mountedShare,
				'groupedShares' => [],
				'user' => $this->currentUser,
			]])
			->onlyMethods(['getId', 'getCache'])
			->getMock();
		$storage->method('getId')->willReturn('STORAGE');
		$storage->method('getCache')->willReturn($cache);

		$parentFolder = $this->createMock(Folder::class);
		$parentFolder->method('getId')->willReturn(3);

		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getMountType')->willReturn('');

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(1);
		$node->method('getPath')->willReturn('Project-A-with-Alice');
		$node->method('getInternalPath')->willReturn('');
		$node->method('getStorage')->willReturn($storage);
		$node->method('getParent')->willReturn($parentFolder);
		$node->method('getSize')->willReturn(123465);
		$node->method('getMTime')->willReturn(1234567890);
		$node->method('getMimeType')->willReturn('text/plain');
		$node->method('getMountPoint')->willReturn($mountPoint);

		$share = $this->createShare(
			'100',
			IShare::TYPE_USER,
			'currentUser',
			'initiatorId',
			'ownerId',
			$node,
			Constants::PERMISSION_READ,
			5,
			null,
			6,
			'/Project-A-with-Alice',
			0,
		);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getRelativePath')->willReturnArgument(0);
		$userFolder->method('getFirstNodeById')->willReturn($node);
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$this->shareManager
			->method('getShareById')
			->with('ocinternal:100', 'currentUser')
			->willReturn($share);

		$data = $this->ocs->getShare('100')->getData()[0];
		$this->assertSame('Project-A', $data['original_displayname']);
	}

	public function testGetShareInvalidNode(): void {
		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Wrong share ID, share does not exist');

		$share = Server::get(IManager::class)->newShare();
		$share->setSharedBy('initiator')
			->setSharedWith('recipient')
			->setShareOwner('owner');

		$this->shareManager
			->expects($this->once())
			->method('getShareById')
			->with('ocinternal:42', 'currentUser')
			->willReturn($share);

		$userFolder = $this->createMock(IUserFolder::class);
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$this->ocs->getShare('42');
	}

	public static function dataGetShares(): array {
		$file1 = [
			'class' => File::class,
			'methods' => [
				'getName' => 'file1',
			]
		];
		$file2 = [
			'class' => File::class,
			'methods' => [
				'getName' => 'file2',
			]
		];

		$folder = [
			'class' => Folder::class,
			'methods' => [
				'getDirectoryListing' => [$file1, $file2]
			]
		];

		$file1UserShareOwner = [
			...self::getShareWithExpects(nodeInfo: false)['methods'],
			'setNode' => $file1,
			'setShareOwner' => 'currentUser',
			'setId' => 4,
		];

		$file1UserShareOwnerExpected = [
			'id' => 4,
			'share_type' => IShare::TYPE_USER,
		];

		$file1UserShareInitiator = [
			...self::getShareWithExpects(nodeInfo: false)['methods'],
			'setNode' => $file1,
			'setSharedBy' => 'currentUser',
			'setId' => 8,
		];

		$file1UserShareInitiatorExpected = [
			'id' => 8,
			'share_type' => IShare::TYPE_USER,
		];

		$file1UserShareRecipient = [
			...self::getShareWithExpects(nodeInfo: false)['methods'],
			'setNode' => $file1,
			'setSharedWith' => 'currentUser',
			'setId' => 15,
		];

		$file1UserShareOther = [
			...self::getShareWithExpects(nodeInfo: false)['methods'],
			'setNode' => $file1,
			'setId' => 16,
		];

		$file1UserShareOtherExpected = [
			'id' => 16,
			'share_type' => IShare::TYPE_USER,
		];

		$file1GroupShareOwner = [
			...self::getShareWithExpects(IShare::TYPE_GROUP, nodeInfo: false)['methods'],
			'setNode' => $file1,
			'setShareOwner' => 'currentUser',
			'setId' => 23,
		];

		$file1GroupShareOwnerExpected = [
			'id' => 23,
			'share_type' => IShare::TYPE_GROUP,
		];

		$file1GroupShareRecipient = [
			...self::getShareWithExpects(IShare::TYPE_GROUP, nodeInfo: false)['methods'],
			'setNode' => $file1,
			'setSharedWith' => 'currentUserGroup',
			'setId' => 42,
		];

		$file1GroupShareRecipientExpected = [
			'id' => 42,
			'share_type' => IShare::TYPE_GROUP,
		];

		$file1LinkShareOwner = [
			...self::getShareWithExpects(IShare::TYPE_LINK, nodeInfo: false)['methods'],
			'setNode' => $file1,
			'setShareOwner' => 'currentUser',
			'setId' => 415,
		];

		$file1LinkShareOwnerExpected = [
			'id' => 415,
			'share_type' => IShare::TYPE_LINK,
		];

		$file1EmailShareOwner = [
			...self::getShareWithExpects(IShare::TYPE_EMAIL, nodeInfo: false)['methods'],
			'setNode' => $file1,
			'setShareOwner' => 'currentUser',
			'setId' => 416,
		];

		$file1EmailShareOwnerExpected = [
			'id' => 416,
			'share_type' => IShare::TYPE_EMAIL,
		];

		$file1CircleShareOwner = [
			...self::getShareWithExpects(IShare::TYPE_CIRCLE, nodeInfo: false)['methods'],
			'setNode' => $file1,
			'setShareOwner' => 'currentUser',
			'setId' => 423,
		];

		$file1CircleShareOwnerExpected = [
			'id' => 423,
			'share_type' => IShare::TYPE_CIRCLE,
		];

		$file1RoomShareOwner = [
			...self::getShareWithExpects(IShare::TYPE_ROOM, nodeInfo: false)['methods'],
			'setNode' => $file1,
			'setShareOwner' => 'currentUser',
			'setId' => 442,
		];

		$file1RoomShareOwnerExpected = [
			'id' => 442,
			'share_type' => IShare::TYPE_ROOM,
		];

		$file1RemoteShareOwner = [
			...self::getShareWithExpects(IShare::TYPE_REMOTE, nodeInfo: false)['methods'],
			'setNode' => $file1,
			'setShareOwner' => 'currentUser',
			'setExpirationDate' => new \DateTime('2000-01-01T01:02:03'),
			'setId' => 815,
		];

		$file1RemoteShareOwnerExpected = [
			'id' => 815,
			'share_type' => IShare::TYPE_REMOTE,
		];

		$file1RemoteGroupShareOwner = [
			...self::getShareWithExpects(IShare::TYPE_REMOTE_GROUP, nodeInfo: false)['methods'],
			'setNode' => $file1,
			'setShareOwner' => 'currentUser',
			'setExpirationDate' => new \DateTime('2000-01-01T01:02:03'),
			'setId' => 816,
		];

		$file1RemoteGroupShareOwnerExpected = [
			'id' => 816,
			'share_type' => IShare::TYPE_REMOTE_GROUP,
		];

		$file2UserShareOwner = [
			...self::getShareWithExpects(nodeInfo: false)['methods'],
			'setNode' => $file2,
			'setShareOwner' => 'currentUser',
			'setId' => 823,
		];

		$file2UserShareOwnerExpected = [
			'id' => 823,
			'share_type' => IShare::TYPE_USER,
		];

		$data = [
			[
				[
					'node' => $file1,
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareOwner, $file1UserShareOwner, $file1UserShareOwner],
					],
				],
				[
				],
				[
					$file1UserShareOwnerExpected
				]
			],
			[
				[
					'node' => $file1,
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareOwner, $file1UserShareRecipient],
					],
				],
				[
				],
				[
					$file1UserShareOwnerExpected,
				]
			],
			[
				[
					'node' => $file1,
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareOwner, $file1UserShareRecipient, $file1UserShareInitiator, $file1UserShareOther],
					],
				],
				[
				],
				[
					$file1UserShareOwnerExpected,
					$file1UserShareInitiatorExpected,
					$file1UserShareOtherExpected,
				]
			],
			[
				[
					'node' => $file1,
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareRecipient, $file1UserShareInitiator, $file1UserShareOther],
					],
				],
				[
				],
				[
					$file1UserShareInitiatorExpected,
				]
			],
			[
				[
					'node' => $file1,
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareOwner],
						IShare::TYPE_GROUP => [$file1GroupShareRecipient],
					],
				],
				[
				],
				[
					$file1UserShareOwnerExpected,
					$file1GroupShareRecipientExpected,
				]
			],
			[
				[
					'node' => $file1,
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareOwner],
						IShare::TYPE_GROUP => [$file1GroupShareOwner],
						IShare::TYPE_LINK => [$file1LinkShareOwner],
						IShare::TYPE_EMAIL => [$file1EmailShareOwner],
						IShare::TYPE_CIRCLE => [$file1CircleShareOwner],
						IShare::TYPE_ROOM => [$file1RoomShareOwner],
						IShare::TYPE_REMOTE => [$file1RemoteShareOwner],
						IShare::TYPE_REMOTE_GROUP => [$file1RemoteGroupShareOwner],
					],
				],
				[
				],
				[
					$file1UserShareOwnerExpected,
					$file1GroupShareOwnerExpected,
					$file1LinkShareOwnerExpected,
					$file1EmailShareOwnerExpected,
					$file1CircleShareOwnerExpected,
					$file1RoomShareOwnerExpected,
				]
			],
			[
				[
					'node' => $file1,
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareOwner],
						IShare::TYPE_GROUP => [$file1GroupShareOwner],
						IShare::TYPE_LINK => [$file1LinkShareOwner],
						IShare::TYPE_EMAIL => [$file1EmailShareOwner],
						IShare::TYPE_CIRCLE => [$file1CircleShareOwner],
						IShare::TYPE_ROOM => [$file1RoomShareOwner],
						IShare::TYPE_REMOTE => [$file1RemoteShareOwner],
						IShare::TYPE_REMOTE_GROUP => [$file1RemoteGroupShareOwner],
					],
				],
				[
					IShare::TYPE_REMOTE => true,
					IShare::TYPE_REMOTE_GROUP => true,
				],
				[
					$file1UserShareOwnerExpected,
					$file1GroupShareOwnerExpected,
					$file1LinkShareOwnerExpected,
					$file1EmailShareOwnerExpected,
					$file1CircleShareOwnerExpected,
					$file1RoomShareOwnerExpected,
					$file1RemoteShareOwnerExpected,
					$file1RemoteGroupShareOwnerExpected,
				]
			],
			[
				[
					'node' => $folder,
					'subfiles' => 'true',
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareOwner],
					],
					'file2' => [
						IShare::TYPE_USER => [$file2UserShareOwner],
					],
				],
				[
				],
				[
					$file1UserShareOwnerExpected,
					$file2UserShareOwnerExpected,
				]
			],
			[
				[
					'node' => $folder,
					'subfiles' => 'true',
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareOwner, $file1UserShareOwner, $file1UserShareOwner],
					],
				],
				[
				],
				[
					$file1UserShareOwnerExpected,
				]
			],
			[
				[
					'node' => $folder,
					'subfiles' => 'true',
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareOwner, $file1UserShareRecipient],
					],
				],
				[
				],
				[
					$file1UserShareOwnerExpected
				]
			],
			[
				[
					'node' => $folder,
					'subfiles' => 'true',
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareRecipient, $file1UserShareInitiator, $file1UserShareOther],
					],
					'file2' => [
						IShare::TYPE_USER => [$file2UserShareOwner],
					],
				],
				[
				],
				[
					$file1UserShareInitiatorExpected,
					$file1UserShareOtherExpected,
					$file2UserShareOwnerExpected,
				]
			],
			// This might not happen in a real environment, as the combination
			// of shares does not seem to be possible on a folder without
			// resharing rights; if the folder has resharing rights then the
			// share with others would be included too in the results.
			[
				[
					'node' => $folder,
					'subfiles' => 'true',
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareRecipient, $file1UserShareInitiator, $file1UserShareOther],
					],
				],
				[
				],
				[
					$file1UserShareInitiatorExpected,
				]
			],
			[
				[
					'node' => $folder,
					'subfiles' => 'true',
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareOwner],
						IShare::TYPE_GROUP => [$file1GroupShareRecipient],
					],
				],
				[
				],
				[
					$file1UserShareOwnerExpected,
					$file1GroupShareRecipientExpected,
				]
			],
			[
				[
					'node' => $folder,
					'subfiles' => 'true',
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareOwner],
						IShare::TYPE_GROUP => [$file1GroupShareOwner],
						IShare::TYPE_LINK => [$file1LinkShareOwner],
						IShare::TYPE_EMAIL => [$file1EmailShareOwner],
						IShare::TYPE_CIRCLE => [$file1CircleShareOwner],
						IShare::TYPE_ROOM => [$file1RoomShareOwner],
						IShare::TYPE_REMOTE => [$file1RemoteShareOwner],
						IShare::TYPE_REMOTE_GROUP => [$file1RemoteGroupShareOwner],
					],
				],
				[
				],
				[
					$file1UserShareOwnerExpected,
					$file1GroupShareOwnerExpected,
					$file1LinkShareOwnerExpected,
					$file1EmailShareOwnerExpected,
					$file1CircleShareOwnerExpected,
					$file1RoomShareOwnerExpected,
				]
			],
			[
				[
					'node' => $folder,
					'subfiles' => 'true',
				],
				[
					'file1' => [
						IShare::TYPE_USER => [$file1UserShareOwner],
						IShare::TYPE_GROUP => [$file1GroupShareOwner],
						IShare::TYPE_LINK => [$file1LinkShareOwner],
						IShare::TYPE_EMAIL => [$file1EmailShareOwner],
						IShare::TYPE_CIRCLE => [$file1CircleShareOwner],
						IShare::TYPE_ROOM => [$file1RoomShareOwner],
						IShare::TYPE_REMOTE => [$file1RemoteShareOwner],
						IShare::TYPE_REMOTE_GROUP => [$file1RemoteGroupShareOwner],
					],
				],
				[
					IShare::TYPE_REMOTE => true,
					IShare::TYPE_REMOTE_GROUP => true,
				],
				[
					$file1UserShareOwnerExpected,
					$file1GroupShareOwnerExpected,
					$file1LinkShareOwnerExpected,
					$file1EmailShareOwnerExpected,
					$file1CircleShareOwnerExpected,
					$file1RoomShareOwnerExpected,
					$file1RemoteShareOwnerExpected,
					$file1RemoteGroupShareOwnerExpected,
				]
			],
		];

		return $data;
	}

	private function mockSimpleNode(string $class, array $methods): MockObject {
		$node = $this->createMock($class);
		foreach ($methods as $method => $return) {
			if ($method === 'getDirectoryListing') {
				$return = array_map(
					fn ($nodeParams) => $this->mockSimpleNode(...$nodeParams),
					$return
				);
			}
			$node->method($method)->willReturn($return);
		}
		return $node;
	}

	#[DataProvider(methodName: 'dataGetShares')]
	public function testGetShares(array $getSharesParameters, array $shares, array $extraShareTypes, array $expected): void {
		$shares = array_map(
			fn ($sharesByType) => array_map(
				fn ($shareList) => array_map(
					function (array $shareParams): IShare {
						$shareParams['setNode'] = $this->mockSimpleNode(...$shareParams['setNode']);
						return $this->getConfiguredShare($shareParams);
					},
					$shareList
				),
				$sharesByType
			),
			$shares
		);

		/** @var ShareAPIController&MockObject $ocs */
		$ocs = $this->getMockBuilder(ShareAPIController::class)
			->setConstructorArgs([
				$this->appName,
				$this->request,
				$this->shareManager,
				$this->otpManager,
				$this->groupManager,
				$this->userManager,
				$this->rootFolder,
				$this->urlGenerator,
				$this->l,
				$this->config,
				$this->appConfig,
				$this->appManager,
				$this->serverContainer,
				$this->userStatusManager,
				$this->previewManager,
				$this->dateTimeZone,
				$this->logger,
				$this->factory,
				$this->mailer,
				$this->tagManager,
				$this->getEmailValidatorWithStrictEmailCheck(),
				$this->trustedServers,
				Server::get(ISecureRandom::class),
				$this->currentUser,
			])
			->onlyMethods(['formatShare'])
			->getMock();

		$ocs->method('formatShare')
			->willReturnCallback(
				function ($share) {
					return [
						'id' => $share->getId(),
						'share_type' => $share->getShareType()
					];
				}
			);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')
			->with('path')
			->willReturn($this->mockSimpleNode(...$getSharesParameters['node']));

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$this->shareManager
			->method('getSharesBy')
			->willReturnCallback(
				function ($user, $shareType, $node) use ($shares) {
					if (!isset($shares[$node->getName()]) || !isset($shares[$node->getName()][$shareType])) {
						return [];
					}
					return $shares[$node->getName()][$shareType];
				}
			);

		$this->shareManager
			->method('outgoingServer2ServerSharesAllowed')
			->willReturn($extraShareTypes[ISHARE::TYPE_REMOTE] ?? false);

		$this->shareManager
			->method('outgoingServer2ServerGroupSharesAllowed')
			->willReturn($extraShareTypes[ISHARE::TYPE_REMOTE_GROUP] ?? false);

		$this->groupManager
			->method('isInGroup')
			->willReturnCallback(
				function ($user, $group) {
					return $group === 'currentUserGroup';
				}
			);

		$result = $ocs->getShares(
			$getSharesParameters['sharedWithMe'] ?? 'false',
			$getSharesParameters['reshares'] ?? 'false',
			$getSharesParameters['subfiles'] ?? 'false',
			'path'
		);

		$this->assertEquals($expected, $result->getData());
	}

	public function testCanAccessShareAsOwner(): void {
		$share = $this->createMock(IShare::class);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$share->method('getShareOwner')->willReturn($this->currentUser);
		$this->assertTrue($this->invokePrivate($this->ocs, 'canAccessShare', [$share]));
	}

	public function testCanAccessShareAsSharer(): void {
		$share = $this->createMock(IShare::class);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$share->method('getSharedBy')->willReturn($this->currentUser);
		$this->assertTrue($this->invokePrivate($this->ocs, 'canAccessShare', [$share]));
	}

	public function testCanAccessShareAsSharee(): void {
		$share = $this->createMock(IShare::class);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$share->method('getShareType')->willReturn(IShare::TYPE_USER);
		$share->method('getSharedWith')->willReturn($this->currentUser);
		$this->assertTrue($this->invokePrivate($this->ocs, 'canAccessShare', [$share]));
	}

	public function testCannotAccessLinkShare(): void {
		$share = $this->createMock(IShare::class);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$share->method('getShareType')->willReturn(IShare::TYPE_LINK);
		$share->method('getNodeId')->willReturn(42);

		$userFolder = $this->createMock(IUserFolder::class);
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$this->assertFalse($this->invokePrivate($this->ocs, 'canAccessShare', [$share]));
	}

	#[DataProvider(methodName: 'dataCanAccessShareWithPermissions')]
	public function testCanAccessShareWithPermissions(int $permissions, bool $expected): void {
		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_USER);
		$share->method('getSharedWith')->willReturn($this->createMock(IUser::class));
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$share->method('getNodeId')->willReturn(42);

		$file = $this->createMock(File::class);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')
			->with($share->getNodeId())
			->willReturn($file);
		$userFolder->method('getById')
			->with($share->getNodeId())
			->willReturn([$file]);
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$file->method('getPermissions')
			->willReturn($permissions);

		if ($expected) {
			$this->assertTrue($this->invokePrivate($this->ocs, 'canAccessShare', [$share]));
		} else {
			$this->assertFalse($this->invokePrivate($this->ocs, 'canAccessShare', [$share]));
		}
	}

	public static function dataCanAccessShareWithPermissions(): array {
		return [
			[Constants::PERMISSION_SHARE, true],
			[Constants::PERMISSION_READ, false],
			[Constants::PERMISSION_READ | Constants::PERMISSION_SHARE, true],
		];
	}

	#[DataProvider(methodName: 'dataCanAccessShareAsGroupMember')]
	public function testCanAccessShareAsGroupMember(string $group, bool $expected): void {
		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_GROUP);
		$share->method('getSharedWith')->willReturn($group);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);
		$share->method('getNodeId')->willReturn(42);

		$file = $this->createMock(File::class);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')
			->with($share->getNodeId())
			->willReturn($file);
		$userFolder->method('getById')
			->with($share->getNodeId())
			->willReturn([$file]);
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$user = $this->createMock(IUser::class);
		$this->userManager->method('get')
			->with($this->currentUser)
			->willReturn($user);

		$group = $this->createMock(IGroup::class);
		$group->method('inGroup')->with($user)->willReturn(true);
		$group2 = $this->createMock(IGroup::class);
		$group2->method('inGroup')->with($user)->willReturn(false);

		$this->groupManager->method('get')->willReturnMap([
			['group', $group],
			['group2', $group2],
			['group-null', null],
		]);

		if ($expected) {
			$this->assertTrue($this->invokePrivate($this->ocs, 'canAccessShare', [$share]));
		} else {
			$this->assertFalse($this->invokePrivate($this->ocs, 'canAccessShare', [$share]));
		}
	}

	public static function dataCanAccessShareAsGroupMember(): array {
		return [
			['group', true],
			['group2', false],
			['group-null', false],
		];
	}

	public static function dataCanAccessRoomShare(): array {
		return [
			[false, false, false],
			[false, false, true],
			[true, true, true],
			[false, true, false],
		];
	}

	#[DataProvider(methodName: 'dataCanAccessRoomShare')]
	public function testCanAccessRoomShare(
		bool $expected,
		bool $helperAvailable,
		bool $canAccessShareByHelper,
	): void {
		$share = $this->createMock(IShare::class);
		$share->method('getShareType')->willReturn(IShare::TYPE_ROOM);
		$share->method('getSharedWith')->willReturn('recipientRoom');
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_ALL);

		$userFolder = $this->createMock(IUserFolder::class);
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with($share->getNodeId())
			->willReturn([$share->getNode()]);

		if (!$helperAvailable) {
			$this->appManager->method('isEnabledForUser')
				->with('spreed')
				->willReturn(false);
		} else {
			$this->appManager->method('isEnabledForUser')
				->with('spreed')
				->willReturn(true);

			$this->mockTalkController()
				->method('canAccessShare')
				->with($share, $this->currentUser)
				->willReturn($canAccessShareByHelper);
		}

		$this->assertEquals($expected, $this->invokePrivate($this->ocs, 'canAccessShare', [$share]));
	}

	public function testCreateShareNoPath(): void {
		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Please specify a file or folder path');

		$this->ocs->createShare();
	}

	public function testCreateShareInvalidPath(): void {
		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Wrong path, file/folder does not exist');

		$userFolder = $this->createMock(IUserFolder::class);
		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with('invalid-path')
			->willThrowException(new NotFoundException());

		$this->ocs->createShare('invalid-path');
	}

	public function testCreateShareInvalidShareType(): void {
		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Unknown share type');

		$share = $this->newShare();
		$this->shareManager->method('newShare')->willReturn($share);

		[$userFolder, $file] = $this->getNonSharedUserFile();
		$this->rootFolder->expects($this->atLeastOnce())
			->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$userFolder->expects($this->atLeastOnce())
			->method('get')
			->with('valid-path')
			->willReturn($file);
		$userFolder->method('getById')
			->willReturn([]);

		$file->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->ocs->createShare('valid-path', 31);
	}

	public function testCreateShareUserNoShareWith(): void {
		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Please specify a valid account to share with');

		$share = $this->newShare();
		$this->shareManager->method('newShare')->willReturn($share);

		[$userFolder, $path] = $this->getNonSharedUserFile();
		$this->rootFolder->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with('valid-path')
			->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);

		$path->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_USER);
	}

	public function testCreateShareUserNoValidShareWith(): void {
		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Please specify a valid account to share with');

		$share = $this->newShare();
		$this->shareManager->method('newShare')->willReturn($share);

		[$userFolder, $path] = $this->getNonSharedUserFile();
		$this->rootFolder->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with('valid-path')
			->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);
		$path->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);
		$this->userManager->method('userExists')
			->with('invalidUser')
			->willReturn(false);

		$this->ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_USER, 'invalidUser');
	}

	public function testCreateShareUser(): void {
		$share = $this->newShare();
		$this->shareManager->method('newShare')->willReturn($share);

		/** @var ShareAPIController $ocs */
		$ocs = $this->getMockBuilder(ShareAPIController::class)
			->setConstructorArgs([
				$this->appName,
				$this->request,
				$this->shareManager,
				$this->otpManager,
				$this->groupManager,
				$this->userManager,
				$this->rootFolder,
				$this->urlGenerator,
				$this->l,
				$this->config,
				$this->appConfig,
				$this->appManager,
				$this->serverContainer,
				$this->userStatusManager,
				$this->previewManager,
				$this->dateTimeZone,
				$this->logger,
				$this->factory,
				$this->mailer,
				$this->tagManager,
				$this->getEmailValidatorWithStrictEmailCheck(),
				$this->trustedServers,
				Server::get(ISecureRandom::class),
				$this->currentUser,
			])->onlyMethods(['formatShare'])
			->getMock();

		[$userFolder, $path] = $this->getNonSharedUserFile();
		$this->rootFolder->expects($this->exactly(2))
			->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with('valid-path')
			->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);

		$this->userManager->method('userExists')->with('validUser')->willReturn(true);

		$path->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('createShare')
			->with($this->callback(function (IShare $share) use ($path) {
				return $share->getNode() === $path
					&& $share->getPermissions() === (
						Constants::PERMISSION_ALL
						& ~Constants::PERMISSION_DELETE
						& ~Constants::PERMISSION_CREATE
					)
					&& $share->getShareType() === IShare::TYPE_USER
					&& $share->getSharedWith() === 'validUser'
					&& $share->getSharedBy() === 'currentUser';
			}))
			->willReturnArgument(0);

		$expected = new DataResponse([]);
		$result = $ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_USER, 'validUser');

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testCreateShareGroupNoValidShareWith(): void {
		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Please specify a valid group');

		$share = $this->newShare();
		$this->shareManager->method('newShare')->willReturn($share);
		$this->shareManager->method('createShare')->willReturnArgument(0);

		[$userFolder, $path] = $this->getNonSharedUserFile();
		$this->rootFolder->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with('valid-path')
			->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);

		$path->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_GROUP, 'invalidGroup');
	}

	public function testCreateShareLinkPassword(): void {
		$ocs = $this->mockFormatShare();

		$path = $this->getMockBuilder(Folder::class)->getMock();
		$path->method('getId')->willReturn(42);
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnMap([
				['OCA\Files_Sharing\External\Storage', false],
				['OCA\Files_Sharing\SharedStorage', false],
			]);
		$path->method('getStorage')->willReturn($storage);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')->with('valid-path')->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);
		$this->rootFolder->method('getUserFolder')->with($this->currentUser)->willReturn($userFolder);

		$this->shareManager->method('newShare')->willReturn(Server::get(IManager::class)->newShare());

		$this->shareManager->expects($this->once())->method('createShare')->with(
			$this->callback(function (IShare $share) use ($path) {
				return $share->getNode() === $path
				&& $share->getShareType() === IShare::TYPE_LINK
				&& $share->getPermissions() === Constants::PERMISSION_READ // publicUpload was set to false
				&& $share->getSharedBy() === 'currentUser'
				&& $share->getPassword() === 'password'
				&& $share->isPasswordProtected()
				&& $share->getExpirationDate() === null;
			})
		)->willReturnArgument(0);

		$expected = new DataResponse([]);
		$result = $ocs->createShare('valid-path', Constants::PERMISSION_READ, IShare::TYPE_LINK, null, 'false', 'password', null, '');

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	#[\PHPUnit\Framework\Attributes\Group(name: 'OTP')]
	public function testCreateShareLinkOTP(): void {
		$ocs = $this->mockFormatShare();

		$path = $this->getMockBuilder(Folder::class)->getMock();
		$path->method('getId')->willReturn(42);
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnMap([
				['OCA\Files_Sharing\External\Storage', false],
				['OCA\Files_Sharing\SharedStorage', false],
			]);
		$path->method('getStorage')->willReturn($storage);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')->with('valid-path')->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);
		$this->rootFolder->method('getUserFolder')->with($this->currentUser)->willReturn($userFolder);

		$this->shareManager->method('newShare')->willReturn(Server::get(IManager::class)->newShare());
		$this->shareManager->method('shareApiAllowLinks')->willReturn(true);
		$this->shareManager->method('shareApiLinkAllowPublicUpload')->willReturn(true);

		$this->shareManager->expects($this->once())->method('createShare')->with(
			$this->callback(function (IShare $share) use ($path) {
				return $share->getNode() === $path
					&& $share->getShareType() === IShare::TYPE_LINK
					&& $share->getPermissions() === Constants::PERMISSION_READ // publicUpload was set to false
					&& $share->getSharedBy() === 'currentUser'
					&& $share->getPassword() !== null // is set to random value due to OTP
					&& $share->getOneTimePassword()?->getProviderId() === 'mock'
					&& $share->getOneTimePassword()?->getRecipient() === 'recipient'
					&& $share->isPasswordProtected()
					&& $share->getExpirationDate() === null;
			})
		)->willReturnCallback(function (IShare $share) {
			return $share->setId(1)->setShareTime(new \DateTime());
		});
		$this->otpManager->expects($this->once())
			->method('createOTP')
			->with('mock', 'recipient')
			->willReturn((new OneTimePassword('mock', 'recipient'))->setId(5));

		$expected = new DataResponse([]);
		$result = $ocs->createShare('valid-path', Constants::PERMISSION_READ, IShare::TYPE_LINK, null, 'false', '', null, '', '', '', null, null, 'mock', 'recipient');

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testCreateShareLinkSendPasswordByTalk(): void {
		$ocs = $this->mockFormatShare();

		$path = $this->getMockBuilder(Folder::class)->getMock();
		$path->method('getId')->willReturn(42);
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnMap([
				['OCA\Files_Sharing\External\Storage', false],
				['OCA\Files_Sharing\SharedStorage', false],
			]);
		$path->method('getStorage')->willReturn($storage);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')->with('valid-path')->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);
		$this->rootFolder->method('getUserFolder')->with($this->currentUser)->willReturn($userFolder);

		$this->shareManager->method('newShare')->willReturn(Server::get(IManager::class)->newShare());

		$this->appManager->method('isEnabledForUser')->with('spreed')->willReturn(true);

		$this->shareManager->expects($this->once())->method('createShare')->with(
			$this->callback(function (IShare $share) use ($path) {
				return $share->getNode() === $path
				&& $share->getShareType() === IShare::TYPE_LINK
				&& $share->getPermissions() === (Constants::PERMISSION_ALL & ~(Constants::PERMISSION_SHARE))
				&& $share->getSharedBy() === 'currentUser'
				&& $share->getPassword() === 'password'
				&& $share->getSendPasswordByTalk() === true
				&& $share->getExpirationDate() === null;
			})
		)->willReturnArgument(0);

		$expected = new DataResponse([]);
		$result = $ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_LINK, null, 'true', 'password', 'true', '');

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testCreateShareLinkSendPasswordByTalkWithTalkDisabled(): void {
		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('Sharing valid-path sending the password by Nextcloud Talk failed because Nextcloud Talk is not enabled');

		$ocs = $this->mockFormatShare();

		$path = $this->getMockBuilder(Folder::class)->getMock();
		$path->method('getId')->willReturn(42);
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnMap([
				['OCA\Files_Sharing\External\Storage', false],
				['OCA\Files_Sharing\SharedStorage', false],
			]);
		$path->method('getStorage')->willReturn($storage);
		$path->method('getPath')->willReturn('valid-path');
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')->with('valid-path')->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);
		$this->rootFolder->method('getUserFolder')->with($this->currentUser)->willReturn($userFolder);

		$this->shareManager->method('newShare')->willReturn(Server::get(IManager::class)->newShare());

		$this->appManager->method('isEnabledForUser')->with('spreed')->willReturn(false);

		$this->shareManager->expects($this->never())->method('createShare');

		$ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_LINK, null, 'false', 'password', 'true', '');
	}

	public function testCreateShareValidExpireDate(): void {
		$ocs = $this->mockFormatShare();

		$this->request
			->method('getParam')
			->willReturnMap([
				['path', null, 'valid-path'],
				['shareType', '-1', IShare::TYPE_LINK],
				['publicUpload', null, 'false'],
				['expireDate', '', '2000-01-01'],
				['password', '', ''],
			]);

		$path = $this->getMockBuilder(Folder::class)->getMock();
		$path->method('getId')->willReturn(42);
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnMap([
				['OCA\Files_Sharing\External\Storage', false],
				['OCA\Files_Sharing\SharedStorage', false],
			]);
		$path->method('getStorage')->willReturn($storage);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')->with('valid-path')->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);
		$this->rootFolder->method('getUserFolder')->with($this->currentUser)->willReturn($userFolder);

		$this->shareManager->method('newShare')->willReturn(Server::get(IManager::class)->newShare());

		$this->shareManager->expects($this->once())->method('createShare')->with(
			$this->callback(function (IShare $share) use ($path) {
				$date = new \DateTime('2000-01-01');
				$date->setTime(23, 59, 59);

				return $share->getNode() === $path
				&& $share->getShareType() === IShare::TYPE_LINK
				&& $share->getPermissions() === Constants::PERMISSION_READ | Constants::PERMISSION_SHARE
				&& $share->getSharedBy() === 'currentUser'
				&& $share->getPassword() === null
				&& $share->getExpirationDate() == $date;
			})
		)->willReturnArgument(0);

		$expected = new DataResponse([]);
		$result = $ocs->createShare('valid-path', null, IShare::TYPE_LINK, null, 'false', '', null, '2000-01-01');

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testCreateShareInvalidExpireDate(): void {
		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Invalid date. Format must be YYYY-MM-DD');

		$ocs = $this->mockFormatShare();

		$path = $this->getMockBuilder(Folder::class)->getMock();
		$path->method('getId')->willReturn(42);
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnMap([
				['OCA\Files_Sharing\External\Storage', false],
				['OCA\Files_Sharing\SharedStorage', false],
			]);
		$path->method('getStorage')->willReturn($storage);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('get')->with('valid-path')->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);
		$this->rootFolder->method('getUserFolder')->with($this->currentUser)->willReturn($userFolder);

		$this->shareManager->method('newShare')->willReturn(Server::get(IManager::class)->newShare());

		$ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_LINK, null, 'false', '', null, 'a1b2d3');
	}

	#[Group('DB')]
	public function testCreateShareRemote(): void {
		$share = $this->newShare();
		$this->shareManager->method('newShare')->willReturn($share);

		/** @var ShareAPIController $ocs */
		$ocs = $this->getMockBuilder(ShareAPIController::class)
			->setConstructorArgs([
				$this->appName,
				$this->request,
				$this->shareManager,
				$this->otpManager,
				$this->groupManager,
				$this->userManager,
				$this->rootFolder,
				$this->urlGenerator,
				$this->l,
				$this->config,
				$this->appConfig,
				$this->appManager,
				$this->serverContainer,
				$this->userStatusManager,
				$this->previewManager,
				$this->dateTimeZone,
				$this->logger,
				$this->factory,
				$this->mailer,
				$this->tagManager,
				$this->getEmailValidatorWithStrictEmailCheck(),
				$this->trustedServers,
				Server::get(ISecureRandom::class),
				$this->currentUser,
			])->onlyMethods(['formatShare'])
			->getMock();

		[$userFolder, $path] = $this->getNonSharedUserFile();
		$this->rootFolder->expects($this->exactly(2))
			->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with('valid-path')
			->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);

		$this->userManager->method('userExists')->with('validUser')->willReturn(true);

		$path->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('createShare')
			->with($this->callback(function (IShare $share) use ($path) {
				return $share->getNode() === $path
					&& $share->getPermissions() === (
						Constants::PERMISSION_ALL
						& ~Constants::PERMISSION_DELETE
						& ~Constants::PERMISSION_CREATE
					)
					&& $share->getShareType() === IShare::TYPE_REMOTE
					&& $share->getSharedWith() === 'user@example.org'
					&& $share->getSharedBy() === 'currentUser';
			}))
			->willReturnArgument(0);

		$expected = new DataResponse([]);
		$result = $ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_REMOTE, 'user@example.org');

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testCreateShareRemoteGroup(): void {
		$share = $this->newShare();
		$this->shareManager->method('newShare')->willReturn($share);

		/** @var ShareAPIController $ocs */
		$ocs = $this->getMockBuilder(ShareAPIController::class)
			->setConstructorArgs([
				$this->appName,
				$this->request,
				$this->shareManager,
				$this->otpManager,
				$this->groupManager,
				$this->userManager,
				$this->rootFolder,
				$this->urlGenerator,
				$this->l,
				$this->config,
				$this->appConfig,
				$this->appManager,
				$this->serverContainer,
				$this->userStatusManager,
				$this->previewManager,
				$this->dateTimeZone,
				$this->logger,
				$this->factory,
				$this->mailer,
				$this->tagManager,
				$this->getEmailValidatorWithStrictEmailCheck(),
				$this->trustedServers,
				Server::get(ISecureRandom::class),
				$this->currentUser,
			])->onlyMethods(['formatShare'])
			->getMock();

		[$userFolder, $path] = $this->getNonSharedUserFile();
		$this->rootFolder->expects($this->exactly(2))
			->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with('valid-path')
			->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);

		$this->userManager->method('userExists')->with('validUser')->willReturn(true);

		$path->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('createShare')
			->with($this->callback(function (IShare $share) use ($path) {
				return $share->getNode() === $path
					&& $share->getPermissions() === (
						Constants::PERMISSION_ALL
						& ~Constants::PERMISSION_DELETE
						& ~Constants::PERMISSION_CREATE
					)
					&& $share->getShareType() === IShare::TYPE_REMOTE_GROUP
					&& $share->getSharedWith() === 'group@example.org'
					&& $share->getSharedBy() === 'currentUser';
			}))
			->willReturnArgument(0);

		$expected = new DataResponse([]);
		$result = $ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_REMOTE_GROUP, 'group@example.org');

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testCreateShareRoom(): void {
		$ocs = $this->mockFormatShare();

		$share = $this->newShare();
		$this->shareManager->method('newShare')->willReturn($share);

		[$userFolder, $path] = $this->getNonSharedUserFile();
		$this->rootFolder->expects($this->exactly(2))
			->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with('valid-path')
			->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);

		$path->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->appManager->method('isEnabledForUser')
			->with('spreed')
			->willReturn(true);

		$this->mockTalkController()
			->method('createShare')
			->with(
				$share,
				'recipientRoom',
				Constants::PERMISSION_ALL
				& ~Constants::PERMISSION_DELETE
				& ~Constants::PERMISSION_CREATE,
				''
			)->willReturnCallback(
				function ($share): void {
					$share->setSharedWith('recipientRoom');
					$share->setPermissions(Constants::PERMISSION_ALL);
				}
			);

		$this->shareManager->method('createShare')
			->with($this->callback(function (IShare $share) use ($path) {
				return $share->getNode() === $path
					&& $share->getPermissions() === Constants::PERMISSION_ALL
					&& $share->getShareType() === IShare::TYPE_ROOM
					&& $share->getSharedWith() === 'recipientRoom'
					&& $share->getSharedBy() === 'currentUser';
			}))
			->willReturnArgument(0);

		$expected = new DataResponse([]);
		$result = $ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_ROOM, 'recipientRoom');

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testCreateShareRoomHelperNotAvailable(): void {
		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('Sharing valid-path failed because the back end does not support room shares');

		$ocs = $this->mockFormatShare();

		$share = $this->newShare();
		$this->shareManager->method('newShare')->willReturn($share);

		[$userFolder, $path] = $this->getNonSharedUserFolder();
		$this->rootFolder->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$path->method('getPath')->willReturn('valid-path');
		$userFolder->expects($this->once())
			->method('get')
			->with('valid-path')
			->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);

		$path->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->appManager->method('isEnabledForUser')
			->with('spreed')
			->willReturn(false);

		$this->shareManager->expects($this->never())->method('createShare');

		$ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_ROOM, 'recipientRoom');
	}

	public function testCreateShareRoomHelperThrowException(): void {
		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Exception thrown by the helper');

		$ocs = $this->mockFormatShare();

		$share = $this->newShare();
		$share->setSharedBy('currentUser');
		$this->shareManager->method('newShare')->willReturn($share);

		[$userFolder, $path] = $this->getNonSharedUserFile();
		$this->rootFolder->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$userFolder->expects($this->once())
			->method('get')
			->with('valid-path')
			->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);

		$path->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->appManager->method('isEnabledForUser')
			->with('spreed')
			->willReturn(true);

		$this->mockTalkController()
			->method('createShare')
			->with(
				$share,
				'recipientRoom',
				Constants::PERMISSION_ALL & ~(Constants::PERMISSION_CREATE | Constants::PERMISSION_DELETE),
				''
			)->willReturnCallback(
				function ($share): void {
					throw new OCSNotFoundException('Exception thrown by the helper');
				}
			);

		$this->shareManager->expects($this->never())->method('createShare');

		$ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_ROOM, 'recipientRoom');
	}

	/**
	 * Test for https://github.com/owncloud/core/issues/22587
	 * TODO: Remove once proper solution is in place
	 */
	public function testCreateReshareOfFederatedMountNoDeletePermissions(): void {
		$share = Server::get(IManager::class)->newShare();
		$this->shareManager->method('newShare')->willReturn($share);

		/** @var ShareAPIController&MockObject $ocs */
		$ocs = $this->getMockBuilder(ShareAPIController::class)
			->setConstructorArgs([
				$this->appName,
				$this->request,
				$this->shareManager,
				$this->otpManager,
				$this->groupManager,
				$this->userManager,
				$this->rootFolder,
				$this->urlGenerator,
				$this->l,
				$this->config,
				$this->appConfig,
				$this->appManager,
				$this->serverContainer,
				$this->userStatusManager,
				$this->previewManager,
				$this->dateTimeZone,
				$this->logger,
				$this->factory,
				$this->mailer,
				$this->tagManager,
				$this->getEmailValidatorWithStrictEmailCheck(),
				$this->trustedServers,
				Server::get(ISecureRandom::class),
				$this->currentUser,
			])->onlyMethods(['formatShare'])
			->getMock();

		$userFolder = $this->createMock(IUserFolder::class);
		$this->rootFolder->expects($this->exactly(2))
			->method('getUserFolder')
			->with('currentUser')
			->willReturn($userFolder);

		$path = $this->getMockBuilder(Folder::class)->getMock();
		$path->method('getId')->willReturn(42);

		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnMap([
				['OCA\Files_Sharing\External\Storage', true],
				['OCA\Files_Sharing\SharedStorage', false],
			]);
		$userFolder->method('getStorage')->willReturn($storage);
		$path->method('getStorage')->willReturn($storage);

		$path->method('getPermissions')->willReturn(Constants::PERMISSION_READ);
		$userFolder->expects($this->once())
			->method('get')
			->with('valid-path')
			->willReturn($path);
		$userFolder->method('getById')
			->willReturn([]);

		$this->userManager->method('userExists')->with('validUser')->willReturn(true);

		$this->shareManager
			->expects($this->once())
			->method('createShare')
			->with($this->callback(function (IShare $share) {
				return $share->getPermissions() === Constants::PERMISSION_READ;
			}))
			->willReturnArgument(0);

		$ocs->createShare('valid-path', Constants::PERMISSION_ALL, IShare::TYPE_USER, 'validUser');
	}

	public function testUpdateShareCantAccess(): void {
		$this->expectException(OCSNotFoundException::class);
		$this->expectExceptionMessage('Wrong share ID, share does not exist');

		[$userFolder, $node] = $this->getNonSharedUserFolder();
		$share = $this->newShare();
		$share->setNode($node);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with($share->getNodeId())
			->willReturn([$share->getNode()]);

		$this->ocs->updateShare(42);
	}

	public function testUpdateNoParametersLink(): void {
		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Wrong or no update parameter given');

		$node = $this->getMockBuilder(Folder::class)->getMock();
		$share = $this->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setNode($node);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->ocs->updateShare(42);
	}

	public function testUpdateNoParametersOther(): void {
		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Wrong or no update parameter given');

		$node = $this->getMockBuilder(Folder::class)->getMock();
		$share = $this->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_GROUP)
			->setNode($node);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->ocs->updateShare(42);
	}

	public function testUpdateLinkShareClear(): void {
		$ocs = $this->mockFormatShare();

		[$userFolder, $node] = $this->getNonSharedUserFolder();
		$node->method('getId')
			->willReturn(42);
		$share = $this->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setPassword('password')
			->setExpirationDate(new \DateTime())
			->setNote('note')
			->setLabel('label')
			->setHideDownload(true)
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($node);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) {
				return $share->getPermissions() === Constants::PERMISSION_READ
				&& $share->getPassword() === null
				&& $share->getExpirationDate() === null
				// Once set a note or a label are never back to null, only to an
				// empty string.
				&& $share->getNote() === ''
				&& $share->getLabel() === ''
				&& $share->getHideDownload() === false;
			})
		)->willReturnArgument(0);

		$this->shareManager->method('getSharedWith')
			->willReturn([]);

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with(42)
			->willReturn([$node]);
		$userFolder->method('getFirstNodeById')
			->with(42)
			->willReturn($node);

		$mountPoint = $this->createMock(IMountPoint::class);
		$node->method('getMountPoint')
			->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')
			->willReturn(42);

		$expected = new DataResponse([]);
		$result = $ocs->updateShare(42, null, '', null, 'false', '', '', '', 'false');

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	private function prepareOneTimePasswordUpdate(IShare $share): ShareAPIController {
		$ocs = $this->mockFormatShare();

		[$userFolder, $node] = $this->getNonSharedUserFolder();
		$node->method('getId')->willReturn(42);
		$share->setPermissions(Constants::PERMISSION_READ)
			->setSharedBy($this->currentUser)
			->setNode($node);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);
		$this->shareManager->method('getSharedWith')->willReturn([]);
		$this->rootFolder->method('getUserFolder')->with($this->currentUser)->willReturn($userFolder);
		$userFolder->method('getById')->with(42)->willReturn([$node]);
		$userFolder->method('getFirstNodeById')->with(42)->willReturn($node);
		$mountPoint = $this->createMock(IMountPoint::class);
		$node->method('getMountPoint')->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')->willReturn(42);

		return $ocs;
	}

	public function testUpdateLinkShareSetOneTimePassword(): void {
		$share = $this->newShare()->setShareType(IShare::TYPE_LINK);
		$ocs = $this->prepareOneTimePasswordUpdate($share);

		$this->otpManager->expects($this->once())
			->method('createOTP')
			->with('mock', 'someone@example.com')
			->willReturn((new OneTimePassword('mock', 'someone@example.com'))->setId(5));
		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) {
				return $share->getOneTimePassword()?->getId() === 5
					&& is_string($share->getPassword())
					&& strlen($share->getPassword()) === 64;
			})
		)->willReturnArgument(0);

		$result = $ocs->updateShare(42, otpProvider: 'mock', otpRecipient: 'someone@example.com');
		$this->assertInstanceOf(DataResponse::class, $result);
	}

	public function testUpdateLinkShareRejectsInvalidOneTimePasswordRecipient(): void {
		$share = $this->newShare()->setShareType(IShare::TYPE_LINK);
		$ocs = $this->prepareOneTimePasswordUpdate($share);

		$this->otpManager->method('createOTP')->willThrowException(new \InvalidArgumentException('invalid recipient'));
		$this->shareManager->expects($this->never())->method('updateShare');

		$this->expectException(OCSBadRequestException::class);
		$ocs->updateShare(42, otpProvider: 'mock', otpRecipient: 'admin@localhost');
	}

	public function testUpdateMailShareRejectsOneTimePassword(): void {
		$share = $this->newShare()->setShareType(IShare::TYPE_EMAIL);
		$ocs = $this->prepareOneTimePasswordUpdate($share);

		$this->otpManager->expects($this->never())->method('createOTP');
		$this->shareManager->expects($this->never())->method('updateShare');

		$this->expectException(OCSBadRequestException::class);
		$ocs->updateShare(42, otpProvider: 'mock', otpRecipient: 'someone@example.com');
	}

	public static function dataUpdateLinkShareClearOneTimePassword(): array {
		return [
			'empty provider' => ['', ''],
			'empty recipient' => [null, ''],
		];
	}

	#[DataProvider('dataUpdateLinkShareClearOneTimePassword')]
	public function testUpdateLinkShareClearOneTimePassword(?string $otpProvider, string $otpRecipient): void {
		$share = $this->newShare()
			->setShareType(IShare::TYPE_LINK)
			->setPassword('internal')
			->setOneTimePassword((new OneTimePassword('mock', 'someone@example.com'))->setId(5));
		$ocs = $this->prepareOneTimePasswordUpdate($share);

		$this->otpManager->expects($this->never())->method('createOTP');
		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) {
				return $share->getOneTimePassword() === null
					&& $share->getPassword() === null;
			})
		)->willReturnArgument(0);

		$ocs->updateShare(42, otpProvider: $otpProvider, otpRecipient: $otpRecipient);
	}

	public function testUpdateLinkShareReplaceOneTimePasswordWithPassword(): void {
		$share = $this->newShare()
			->setShareType(IShare::TYPE_LINK)
			->setPassword('internal')
			->setOneTimePassword((new OneTimePassword('mock', 'someone@example.com'))->setId(5));
		$ocs = $this->prepareOneTimePasswordUpdate($share);

		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) {
				return $share->getOneTimePassword() === null
					&& $share->getPassword() === 'new password';
			})
		)->willReturnArgument(0);

		$ocs->updateShare(42, password: 'new password', otpProvider: '', otpRecipient: '');
	}

	public function testUpdateLinkShareSet(): void {
		$ocs = $this->mockFormatShare();

		[$userFolder, $folder] = $this->getNonSharedUserFolder();
		$folder->method('getId')
			->willReturn(42);

		$share = Server::get(IManager::class)->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setNode($folder);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) {
				$date = new \DateTime('2000-01-01');
				$date->setTime(23, 59, 59);

				return $share->getPermissions() === (Constants::PERMISSION_READ | Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE | Constants::PERMISSION_DELETE)
				&& $share->getPassword() === 'password'
				&& $share->getExpirationDate() == $date
				&& $share->getNote() === 'note'
				&& $share->getLabel() === 'label'
				&& $share->getHideDownload() === true;
			})
		)->willReturnArgument(0);

		$this->shareManager->method('getSharedWith')
			->willReturn([]);

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with(42)
			->willReturn([$folder]);

		$mountPoint = $this->createMock(IMountPoint::class);
		$folder->method('getMountPoint')
			->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')
			->willReturn(42);

		$expected = new DataResponse([]);
		$result = $ocs->updateShare(42, null, 'password', null, 'true', '2000-01-01', 'note', 'label', 'true');

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public static function publicLinkValidPermissionsProvider() {
		return [
			[Constants::PERMISSION_CREATE],
			[Constants::PERMISSION_READ],
			[Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE],
			[Constants::PERMISSION_READ | Constants::PERMISSION_DELETE],
			[Constants::PERMISSION_READ | Constants::PERMISSION_CREATE],
		];
	}

	#[DataProvider(methodName: 'publicLinkValidPermissionsProvider')]
	public function testUpdateLinkShareSetCRUDPermissions($permissions): void {
		$ocs = $this->mockFormatShare();

		[$userFolder, $folder] = $this->getNonSharedUserFolder();
		$folder->method('getId')
			->willReturn(42);

		$share = Server::get(IManager::class)->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setPassword('password')
			->setNode($folder);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);
		$this->shareManager->method('getSharedWith')->willReturn([]);

		$this->shareManager
			->expects($this->any())
			->method('updateShare')
			->willReturnArgument(0);

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with(42)
			->willReturn([$folder]);

		$mountPoint = $this->createMock(IMountPoint::class);
		$folder->method('getMountPoint')
			->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')
			->willReturn(42);

		$expected = new DataResponse([]);
		$result = $ocs->updateShare(42, $permissions, 'password', null, null, null);

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public static function publicLinkInvalidPermissionsProvider1() {
		return [
			[Constants::PERMISSION_DELETE],
			[Constants::PERMISSION_UPDATE],
			[Constants::PERMISSION_SHARE],
		];
	}

	#[DataProvider(methodName: 'publicLinkInvalidPermissionsProvider1')]
	public function testUpdateLinkShareSetInvalidCRUDPermissions1($permissions): void {
		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Share must at least have READ or CREATE permissions');

		$this->testUpdateLinkShareSetCRUDPermissions($permissions, null);
	}

	public static function publicLinkInvalidPermissionsProvider2() {
		return [
			[Constants::PERMISSION_CREATE | Constants::PERMISSION_DELETE],
			[Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE],
		];
	}

	#[DataProvider(methodName: 'publicLinkInvalidPermissionsProvider2')]
	public function testUpdateLinkShareSetInvalidCRUDPermissions2($permissions): void {
		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Share must have READ permission if UPDATE or DELETE permission is set');

		$this->testUpdateLinkShareSetCRUDPermissions($permissions);
	}

	public function testUpdateLinkShareInvalidDate(): void {
		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Invalid date. Format must be YYYY-MM-DD');

		$ocs = $this->mockFormatShare();
		[$userFolder, $folder] = $this->getNonSharedUserFolder();
		$userFolder->method('getById')
			->with(42)
			->willReturn([$folder]);
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$folder->method('getId')
			->willReturn(42);

		$share = Server::get(IManager::class)->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setNode($folder);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$ocs->updateShare(42, null, 'password', null, 'true', '2000-01-a');
	}

	public function testUpdateLinkSharePublicUploadOnFile(): void {
		$this->expectException(OCSBadRequestException::class);
		$this->expectExceptionMessage('Public upload is only possible for publicly shared folders');

		$ocs = $this->mockFormatShare();

		$file = $this->getMockBuilder(File::class)->getMock();
		$file->method('getId')
			->willReturn(42);
		[$userFolder, $folder] = $this->getNonSharedUserFolder();
		$userFolder->method('getById')
			->with(42)
			->willReturn([$folder]);
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$share = Server::get(IManager::class)->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setNode($file);

		$this->shareManager
			->method('getShareById')
			->with('ocinternal:42')
			->willReturn($share);
		$this->shareManager
			->method('updateShare')
			->with($share)
			->willThrowException(new \InvalidArgumentException('File shares cannot have create or delete permissions'));

		$ocs->updateShare(42, null, 'password', null, 'true', '');
	}

	public function testUpdateLinkSharePasswordDoesNotChangeOther(): void {
		$ocs = $this->mockFormatShare();

		$date = new \DateTime('2000-01-01');
		$date->setTime(0, 0, 0);

		[$userFolder, $node] = $this->getNonSharedUserFolder();
		$node->method('getId')->willReturn(42);
		$userFolder->method('getById')
			->with(42)
			->willReturn([$node]);
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);
		$share = $this->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setPassword('password')
			->setSendPasswordByTalk(true)
			->setExpirationDate($date)
			->setNote('note')
			->setLabel('label')
			->setHideDownload(true)
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($node);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) use ($date) {
				return $share->getPermissions() === Constants::PERMISSION_ALL
				&& $share->getPassword() === 'newpassword'
				&& $share->getSendPasswordByTalk() === true
				&& $share->getExpirationDate() === $date
				&& $share->getNote() === 'note'
				&& $share->getLabel() === 'label'
				&& $share->getHideDownload() === true;
			})
		)->willReturnArgument(0);

		$expected = new DataResponse([]);
		$result = $ocs->updateShare(42, null, 'newpassword', null, null, null, null, null, null);

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testUpdateLinkShareSendPasswordByTalkDoesNotChangeOther(): void {
		$ocs = $this->mockFormatShare();

		$date = new \DateTime('2000-01-01');
		$date->setTime(0, 0, 0);

		[$userFolder, $node] = $this->getNonSharedUserFolder();
		$userFolder->method('getById')
			->with(42)
			->willReturn([$node]);
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);
		$node->method('getId')->willReturn(42);
		$share = $this->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setPassword('password')
			->setSendPasswordByTalk(false)
			->setExpirationDate($date)
			->setNote('note')
			->setLabel('label')
			->setHideDownload(true)
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($node);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->appManager->method('isEnabledForUser')->with('spreed')->willReturn(true);

		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) use ($date) {
				return $share->getPermissions() === Constants::PERMISSION_ALL
				&& $share->getPassword() === 'password'
				&& $share->getSendPasswordByTalk() === true
				&& $share->getExpirationDate() === $date
				&& $share->getNote() === 'note'
				&& $share->getLabel() === 'label'
				&& $share->getHideDownload() === true;
			})
		)->willReturnArgument(0);

		$expected = new DataResponse([]);
		$result = $ocs->updateShare(42, null, null, 'true', null, null, null, null, null);

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testUpdateLinkShareSendPasswordByTalkWithTalkDisabledDoesNotChangeOther(): void {
		$this->expectException(OCSForbiddenException::class);
		$this->expectExceptionMessage('"Sending the password by Nextcloud Talk" for sharing a file or folder failed because Nextcloud Talk is not enabled.');

		$ocs = $this->mockFormatShare();

		$date = new \DateTime('2000-01-01');
		$date->setTime(0, 0, 0);

		[$userFolder, $node] = $this->getNonSharedUserFolder();
		$userFolder->method('getById')
			->with(42)
			->willReturn([$node]);
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);
		$node->method('getId')->willReturn(42);
		$share = $this->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setPassword('password')
			->setSendPasswordByTalk(false)
			->setExpirationDate($date)
			->setNote('note')
			->setLabel('label')
			->setHideDownload(true)
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($node);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->appManager->method('isEnabledForUser')->with('spreed')->willReturn(false);

		$this->shareManager->expects($this->never())->method('updateShare');

		$ocs->updateShare(42, null, null, 'true', null, null, null, null, null);
	}

	public function testUpdateLinkShareDoNotSendPasswordByTalkDoesNotChangeOther(): void {
		$ocs = $this->mockFormatShare();

		$date = new \DateTime('2000-01-01');
		$date->setTime(0, 0, 0);

		[$userFolder, $node] = $this->getNonSharedUserFolder();
		$userFolder->method('getById')
			->with(42)
			->willReturn([$node]);
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);
		$node->method('getId')->willReturn(42);
		$share = $this->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setPassword('password')
			->setSendPasswordByTalk(true)
			->setExpirationDate($date)
			->setNote('note')
			->setLabel('label')
			->setHideDownload(true)
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($node);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->appManager->method('isEnabledForUser')->with('spreed')->willReturn(true);

		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) use ($date) {
				return $share->getPermissions() === Constants::PERMISSION_ALL
				&& $share->getPassword() === 'password'
				&& $share->getSendPasswordByTalk() === false
				&& $share->getExpirationDate() === $date
				&& $share->getNote() === 'note'
				&& $share->getLabel() === 'label'
				&& $share->getHideDownload() === true;
			})
		)->willReturnArgument(0);

		$expected = new DataResponse([]);
		$result = $ocs->updateShare(42, null, null, 'false', null, null, null, null, null);

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testUpdateLinkShareDoNotSendPasswordByTalkWithTalkDisabledDoesNotChangeOther(): void {
		$ocs = $this->mockFormatShare();

		$date = new \DateTime('2000-01-01');
		$date->setTime(0, 0, 0);

		[$userFolder, $node] = $this->getNonSharedUserFolder();
		$node->method('getId')
			->willReturn(42);

		$share = $this->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setPassword('password')
			->setSendPasswordByTalk(true)
			->setExpirationDate($date)
			->setNote('note')
			->setLabel('label')
			->setHideDownload(true)
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($node);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->appManager->method('isEnabledForUser')->with('spreed')->willReturn(false);

		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) use ($date) {
				return $share->getPermissions() === Constants::PERMISSION_ALL
				&& $share->getPassword() === 'password'
				&& $share->getSendPasswordByTalk() === false
				&& $share->getExpirationDate() === $date
				&& $share->getNote() === 'note'
				&& $share->getLabel() === 'label'
				&& $share->getHideDownload() === true;
			})
		)->willReturnArgument(0);

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with(42)
			->willReturn([$node]);

		$mountPoint = $this->createMock(IMountPoint::class);
		$node->method('getMountPoint')
			->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')
			->willReturn(42);

		$mountPoint = $this->createMock(IMountPoint::class);
		$node->method('getMountPoint')
			->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')
			->willReturn(42);

		$expected = new DataResponse([]);
		$result = $ocs->updateShare(42, null, null, 'false', null, null, null, null, null);

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testUpdateLinkShareExpireDateDoesNotChangeOther(): void {
		$ocs = $this->mockFormatShare();

		[$userFolder, $node] = $this->getNonSharedUserFolder();
		$node->method('getId')
			->willReturn(42);

		$share = $this->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setPassword('password')
			->setSendPasswordByTalk(true)
			->setExpirationDate(new \DateTime())
			->setNote('note')
			->setLabel('label')
			->setHideDownload(true)
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($node);

		$node->expects($this->once())
			->method('lock')
			->with(ILockingProvider::LOCK_SHARED);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) {
				$date = new \DateTime('2010-12-23');
				$date->setTime(23, 59, 59);

				return $share->getPermissions() === Constants::PERMISSION_ALL
				&& $share->getPassword() === 'password'
				&& $share->getSendPasswordByTalk() === true
				&& $share->getExpirationDate() == $date
				&& $share->getNote() === 'note'
				&& $share->getLabel() === 'label'
				&& $share->getHideDownload() === true;
			})
		)->willReturnArgument(0);

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with(42)
			->willReturn([$node]);

		$mountPoint = $this->createMock(IMountPoint::class);
		$node->method('getMountPoint')
			->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')
			->willReturn(42);

		$expected = new DataResponse([]);
		$result = $ocs->updateShare(42, null, null, null, null, '2010-12-23', null, null, null);

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testUpdateLinkSharePublicUploadDoesNotChangeOther(): void {
		$ocs = $this->mockFormatShare();

		$date = new \DateTime('2000-01-01');

		[$userFolder, $folder] = $this->getNonSharedUserFolder();
		$folder->method('getId')
			->willReturn(42);

		$share = Server::get(IManager::class)->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setPassword('password')
			->setSendPasswordByTalk(true)
			->setExpirationDate($date)
			->setNote('note')
			->setLabel('label')
			->setHideDownload(true)
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($folder);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) use ($date) {
				return $share->getPermissions() === (Constants::PERMISSION_READ | Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE | Constants::PERMISSION_DELETE)
				&& $share->getPassword() === 'password'
				&& $share->getSendPasswordByTalk() === true
				&& $share->getExpirationDate() === $date
				&& $share->getNote() === 'note'
				&& $share->getLabel() === 'label'
				&& $share->getHideDownload() === true;
			})
		)->willReturnArgument(0);

		$this->shareManager->method('getSharedWith')
			->willReturn([]);

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with(42)
			->willReturn([$folder]);

		$mountPoint = $this->createMock(IMountPoint::class);
		$folder->method('getMountPoint')
			->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')
			->willReturn(42);

		$expected = new DataResponse([]);
		$result = $ocs->updateShare(42, null, null, null, 'true', null, null, null, null);

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testUpdateLinkSharePermissions(): void {
		$ocs = $this->mockFormatShare();

		$date = new \DateTime('2000-01-01');

		[$userFolder, $folder] = $this->getNonSharedUserFolder();
		$folder->method('getId')
			->willReturn(42);

		$share = Server::get(IManager::class)->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setPassword('password')
			->setSendPasswordByTalk(true)
			->setExpirationDate($date)
			->setNote('note')
			->setLabel('label')
			->setHideDownload(true)
			->setPermissions(Constants::PERMISSION_ALL)
			->setNode($folder);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) use ($date): bool {
				return $share->getPermissions() === (Constants::PERMISSION_READ | Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE | Constants::PERMISSION_DELETE)
				&& $share->getPassword() === 'password'
				&& $share->getSendPasswordByTalk() === true
				&& $share->getExpirationDate() === $date
				&& $share->getNote() === 'note'
				&& $share->getLabel() === 'label'
				&& $share->getHideDownload() === true;
			})
		)->willReturnArgument(0);

		$this->shareManager->method('getSharedWith')->willReturn([]);

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with(42)
			->willReturn([$folder]);

		$mountPoint = $this->createMock(IMountPoint::class);
		$folder->method('getMountPoint')
			->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')
			->willReturn(42);

		$expected = new DataResponse([]);
		$result = $ocs->updateShare(42, 7, null, null, 'true', null, null, null, null);

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testUpdateLinkSharePermissionsShare(): void {
		$ocs = $this->mockFormatShare();

		$date = new \DateTime('2000-01-01');

		[$userFolder, $folder] = $this->getNonSharedUserFolder();
		$folder->method('getId')
			->willReturn(42);

		$share = Server::get(IManager::class)->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_LINK)
			->setPassword('password')
			->setSendPasswordByTalk(true)
			->setExpirationDate($date)
			->setNote('note')
			->setLabel('label')
			->setHideDownload(true)
			->setPermissions(Constants::PERMISSION_READ)
			->setNode($folder);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->shareManager->expects($this->once())
			->method('updateShare')
			->with(
				$this->callback(function (IShare $share) use ($date) {
					return $share->getPermissions() === Constants::PERMISSION_ALL
						&& $share->getPassword() === 'password'
						&& $share->getSendPasswordByTalk() === true
						&& $share->getExpirationDate() === $date
						&& $share->getNote() === 'note'
						&& $share->getLabel() === 'label'
						&& $share->getHideDownload() === true;
				})
			)->willReturnArgument(0);

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with(42)
			->willReturn([$folder]);

		$mountPoint = $this->createMock(IMountPoint::class);
		$folder->method('getMountPoint')
			->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')
			->willReturn(42);

		$this->shareManager->method('getSharedWith')->willReturn([]);

		$expected = new DataResponse([]);
		$result = $ocs->updateShare(42, Constants::PERMISSION_ALL, null, null, null, null, null, null, null);

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testUpdateOtherPermissions(): void {
		$ocs = $this->mockFormatShare();

		[$userFolder, $file] = $this->getNonSharedUserFolder();
		$file->method('getId')
			->willReturn(42);

		$share = Server::get(IManager::class)->newShare();
		$share->setPermissions(Constants::PERMISSION_ALL)
			->setSharedBy($this->currentUser)
			->setShareType(IShare::TYPE_USER)
			->setNode($file);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->shareManager->expects($this->once())->method('updateShare')->with(
			$this->callback(function (IShare $share) {
				return $share->getPermissions() === Constants::PERMISSION_ALL;
			})
		)->willReturnArgument(0);

		$this->shareManager->method('getSharedWith')->willReturn([]);

		[$userFolder, $folder] = $this->getNonSharedUserFolder();
		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with(42)
			->willReturn([$file]);

		$mountPoint = $this->createMock(IMountPoint::class);
		$file->method('getMountPoint')
			->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')
			->willReturn(42);

		$expected = new DataResponse([]);
		$result = $ocs->updateShare(42, 31, null, null, null, null);

		$this->assertInstanceOf(get_class($expected), $result);
		$this->assertEquals($expected->getData(), $result->getData());
	}

	public function testUpdateShareCannotIncreasePermissions(): void {
		$ocs = $this->mockFormatShare();

		[$userFolder, $folder] = $this->getNonSharedUserFolder();
		$folder->method('getId')
			->willReturn(42);

		$share = Server::get(IManager::class)->newShare();
		$share
			->setId(42)
			->setSharedBy($this->currentUser)
			->setShareOwner('anotheruser')
			->setShareType(IShare::TYPE_GROUP)
			->setSharedWith('group1')
			->setPermissions(Constants::PERMISSION_READ)
			->setNode($folder);

		// note: updateShare will modify the received instance but getSharedWith will reread from the database,
		// so their values will be different
		$incomingShare = Server::get(IManager::class)->newShare();
		$incomingShare
			->setId(42)
			->setSharedBy($this->currentUser)
			->setShareOwner('anotheruser')
			->setShareType(IShare::TYPE_GROUP)
			->setSharedWith('group1')
			->setPermissions(Constants::PERMISSION_READ)
			->setNode($folder);

		$this->request
			->method('getParam')
			->willReturnMap([
				['permissions', null, '31'],
			]);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->shareManager->expects($this->any())
			->method('getSharedWith')
			->willReturnMap([
				['currentUser', IShare::TYPE_USER, $share->getNode(), -1, 0, []],
				['currentUser', IShare::TYPE_GROUP, $share->getNode(), -1, 0, [$incomingShare]],
				['currentUser', IShare::TYPE_ROOM, $share->getNode(), -1, 0, []]
			]);

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with(42)
			->willReturn([$folder]);
		$userFolder->method('getFirstNodeById')
			->with(42)
			->willReturn($folder);

		$mountPoint = $this->createMock(IMountPoint::class);
		$folder->method('getMountPoint')
			->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')
			->willReturn(42);

		$this->shareManager->expects($this->once())
			->method('updateShare')
			->with($share)
			->willThrowException(new GenericShareException('Cannot increase permissions of path/file', 'Cannot increase permissions of path/file', 404));

		try {
			$ocs->updateShare(42, 31);
			$this->fail();
		} catch (OCSException $e) {
			$this->assertEquals('Cannot increase permissions of path/file', $e->getMessage());
		}
	}

	public function testUpdateShareCanIncreasePermissionsIfOwner(): void {
		$ocs = $this->mockFormatShare();

		[$userFolder, $folder] = $this->getNonSharedUserFolder();
		$folder->method('getId')
			->willReturn(42);

		$share = Server::get(IManager::class)->newShare();
		$share
			->setId(42)
			->setSharedBy($this->currentUser)
			->setShareOwner($this->currentUser)
			->setShareType(IShare::TYPE_GROUP)
			->setSharedWith('group1')
			->setPermissions(Constants::PERMISSION_READ)
			->setNode($folder);

		// note: updateShare will modify the received instance but getSharedWith will reread from the database,
		// so their values will be different
		$incomingShare = Server::get(IManager::class)->newShare();
		$incomingShare
			->setId(42)
			->setSharedBy($this->currentUser)
			->setShareOwner($this->currentUser)
			->setShareType(IShare::TYPE_GROUP)
			->setSharedWith('group1')
			->setPermissions(Constants::PERMISSION_READ)
			->setNode($folder);

		$this->shareManager->method('getShareById')->with('ocinternal:42')->willReturn($share);

		$this->shareManager->expects($this->any())
			->method('getSharedWith')
			->willReturnMap([
				['currentUser', IShare::TYPE_USER, $share->getNode(), -1, 0, []],
				['currentUser', IShare::TYPE_GROUP, $share->getNode(), -1, 0, [$incomingShare]]
			]);

		$this->shareManager->expects($this->once())
			->method('updateShare')
			->with($share)
			->willReturn($share);

		$this->rootFolder->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$userFolder->method('getById')
			->with(42)
			->willReturn([$folder]);

		$mountPoint = $this->createMock(IMountPoint::class);
		$folder->method('getMountPoint')
			->willReturn($mountPoint);
		$mountPoint->method('getStorageRootId')
			->willReturn(42);

		$result = $ocs->updateShare(42, 31);
		$this->assertInstanceOf(DataResponse::class, $result);
	}

	public function testUpdateShareOwnerless(): void {
		$ocs = $this->mockFormatShare();

		$mount = $this->createMock(IShareOwnerlessMount::class);

		$file = $this->createMock(File::class);
		$file
			->expects($this->exactly(2))
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_SHARE);
		$file
			->expects($this->once())
			->method('getMountPoint')
			->willReturn($mount);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getById')
			->with(2)
			->willReturn([$file]);
		$userFolder->method('getFirstNodeById')
			->with(2)
			->willReturn($file);

		$this->rootFolder
			->method('getUserFolder')
			->with($this->currentUser)
			->willReturn($userFolder);

		$share = $this->createMock(IShare::class);
		$share
			->expects($this->once())
			->method('getNode')
			->willReturn($file);
		$share
			->expects($this->exactly(2))
			->method('getNodeId')
			->willReturn(2);
		$share
			->expects($this->exactly(2))
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_SHARE);

		$this->shareManager
			->expects($this->once())
			->method('getShareById')
			->with('ocinternal:1', $this->currentUser)
			->willReturn($share);

		$this->shareManager
			->expects($this->once())
			->method('updateShare')
			->with($share)
			->willReturn($share);

		$result = $ocs->updateShare(1, Constants::PERMISSION_ALL);
		$this->assertInstanceOf(DataResponse::class, $result);
	}

	/**
	 * @param IShare::TYPE_* $shareType
	 * @param array|null|false $nodeInfo a node configuration array {@see self::createMockNode()}, null for the default $file, false for no node
	 * @param bool $withAttributes whether to add share attributes or not
	 * @return array dictionary with methods key a dictionary of IShare methods and their return values, and expects key an array representing the expected formatted share
	 */
	private static function getShareWithExpects(int $shareType = IShare::TYPE_USER, array|null|false $nodeInfo = null, bool $withAttributes = false): array {
		$file = [
			'class' => File::class,
			'mimeType' => 'myMimeType',
			'path' => 'file',
			'id' => 3,
			'permissions' => Constants::PERMISSION_READ | Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE
		];

		$nodeInfo ??= $file;
		$setNodeMethod = $nodeInfo === false ? [] : ['setNode' => $nodeInfo ];

		$setAttributesMethod = $withAttributes === true ? [
			'setAttributes' => [
				'scope' => 'permissions',
				'key' => 'download',
				'value' => true
			]
		] : [];

		$setSharedWithMethod = $shareType !== IShare::TYPE_LINK ? ['setSharedWith' => 'recipient'] : [];

		$shareMethods = [
			'setId' => 42,
			'setSharedBy' => 'initiator',
			'setShareType' => $shareType,
			'setShareOwner' => 'owner',
			'setShareTime' => new \DateTime('2000-01-01T00:01:02'),
			'setPermissions' => Constants::PERMISSION_READ,
			'setTarget' => 'myTarget',
			'setNote' => 'personal note',
			...$setSharedWithMethod,
			...$setNodeMethod,
			...$setAttributesMethod,
		];

		$nodeExpectations = [];
		if ($nodeInfo !== false) {
			$nodeExpectations['item_source'] = $nodeInfo['id'];
			$nodeExpectations['file_source'] = $nodeExpectations['item_source'];
			$nodeExpectations['path'] = $nodeInfo['path'];
			$nodeExpectations['item_type'] = $nodeInfo['class'] === File::class ? 'file' : 'folder';
			$nodeExpectations['mimetype'] = $nodeInfo['mimeType'];
		}

		$attributesExpectations = $withAttributes ? [
			'attributes' => '{"scope":"permissions","key":"download","value":true}',
		] : ['attributes' => null];

		$linkExpectations = $shareType === IShare::TYPE_LINK ? [
			'share_with_displayname' => '(Shared link)',
			'send_password_by_talk' => false,
		] : [];
		$mailExpectations = $shareType === IShare::TYPE_EMAIL ? [
			'send_password_by_talk' => false,
		] : [];

		$expectations = [
			'id' => '42',
			'share_type' => $shareType,
			'uid_owner' => 'initiator',
			'displayname_owner' => 'initiator',
			'permissions' => 1,
			'stime' => 946684862,
			'parent' => null,
			'expiration' => null,
			'token' => null,
			'uid_file_owner' => 'owner',
			'displayname_file_owner' => 'owner',
			'path' => 'file',
			'storage_id' => 'storageId',
			'storage' => 100,
			'file_parent' => 1,
			'file_target' => 'myTarget',
			'share_with' => 'recipient',
			'share_with_displayname' => 'recipient',
			'note' => 'personal note',
			'label' => '',
			'mail_send' => 0,
			'mimetype' => 'myMimeType',
			'has_preview' => false,
			'hide_download' => 0,
			'can_edit' => false,
			'can_delete' => false,
			'item_size' => 123456,
			'item_mtime' => 1234567890,
			'is-mount-root' => false,
			'mount-type' => '',
			'original_displayname' => null,
			'item_permissions' => 1,
			'otp_provider' => null,
			'otp_recipient' => null,
			...$attributesExpectations,
			...$nodeExpectations,
			...$linkExpectations,
			...$mailExpectations,
		];

		return ['methods' => $shareMethods, 'expects' => $expectations];
	}

	private static function formatShareCase(
		array $methodsWithExpects,
		array $extraMethods = [],
		array $extraExpects = [],
		array $users = [],
		bool $exception = false,
	): array {
		return [[ ...$methodsWithExpects['expects'], ...$extraExpects], [ ...$methodsWithExpects['methods'], ...$extraMethods],  $users, $exception];
	}

	public static function dataFormatShare(): array {
		$owner = ['getDisplayName' => 'ownerDN'];
		$initiator = ['getDisplayName' => 'initiatorDN'];
		$recipient = [
			'getDisplayName' => 'recipientDN',
			'getSystemEMailAddress' => 'recipient'
		];

		$nodePermissions = Constants::PERMISSION_READ | Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE;
		$folder = [
			'class' => Folder::class,
			'mimeType' => 'myFolderMimeType',
			'path' => 'folder',
			'id' => 2,
			'permissions' => $nodePermissions,
		];
		$fileWithPreview = [
			'class' => File::class,
			'mimeType' => 'mimeWithPreview',
			'path' => 'fileWithPreview',
			'id' => 4,
			'permissions' => $nodePermissions,
		];

		$result = [];

		$shareWithExpects = self::getShareWithExpects(withAttributes: true);
		$expects = ['share_with_displayname_unique' => 'recipient'];

		$result['User share with user backend down'] = self::formatShareCase($shareWithExpects, extraExpects: $expects);

		// User backend up
		$shareWithExpects = self::getShareWithExpects(withAttributes: true);
		$expects = [
			'displayname_owner' => 'initiatorDN',
			'displayname_file_owner' => 'ownerDN',
			'share_with_displayname_unique' => 'recipient',
			'share_with_displayname' => 'recipientDN',
		];

		$result['User share with user backend up and attributes'] = self::formatShareCase($shareWithExpects,
			extraExpects: $expects,
			users: [
				['owner', $owner],
				['initiator', $initiator],
				['recipient', $recipient],
			]);

		// Same but no attributes
		$shareWithExpects = self::getShareWithExpects();
		$expects = ['share_with_displayname_unique' => 'recipient'];

		// User backend down
		$result['User share with user backend down, no share attributes'] = self::formatShareCase($shareWithExpects, extraExpects: $expects);

		$shareWithExpects = self::getShareWithExpects();
		$methods = [ 'setShareOwner' => 'currentUser'];
		$expects = [
			'uid_file_owner' => 'currentUser',
			'displayname_file_owner' => 'currentUser',
			'share_with_displayname_unique' => 'recipient',
			'can_edit' => true,
			'can_delete' => true,
			'item_permissions' => 11,
		];

		$result['User share with user backend down, currentUser owns share'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		// with existing group
		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_GROUP);
		$methods = [
			'setSharedWith' => 'recipientGroup',
		];
		$expects = [
			'share_with' => 'recipientGroup',
			'share_with_displayname' => 'recipientGroupDisplayName',
		];

		$result['Group share with existing group'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		// with unknown group / no group backend
		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_GROUP);
		$methods = [ 'setSharedWith' => 'recipientGroup2'];
		$expects = [
			'share_with' => 'recipientGroup2',
			'share_with_displayname' => 'recipientGroup2',
		];

		$result['Group share with unknown group or group with no backend'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_LINK);
		$methods = [
			'setPassword' => 'mypassword',
			'setExpirationDate' => new \DateTime('2001-01-02T00:00:00'),
			'setToken' => 'myToken',
			'setLabel' => 'new link share',
		];
		$expects = [
			'password' => 'redacted',
			'expiration' => '2001-01-02 00:00:00',
			'token' => null,
			'url' => null,
			'label' => 'new link share',
			'share_with' => 'redacted',
			'otp_provider' => null,
			'otp_recipient' => null
		];

		$result['Link share'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		$methods['setSendPasswordByTalk'] = true;
		$expects['send_password_by_talk'] = true;

		$result['Link share with send password by talk'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_LINK);
		$methods = [
			'setSharedBy' => 'currentUser',
			'setToken' => 'myToken',
		];
		$expects = [
			'uid_owner' => 'currentUser',
			'displayname_owner' => 'currentUser',
			'token' => 'myToken',
			'share_with' => null,
			'can_edit' => true,
			'can_delete' => true,
			'item_permissions' => 11,
			'url' => 'myLink',
			'password' => null,
			'otp_provider' => null,
			'otp_recipient' => null
		];

		$result['Link share with current user as initiator'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_LINK);
		$methods = [
			'setSharedBy' => 'currentUser',
			'setToken' => 'myToken',
			'setOneTimePassword' => new OneTimePassword('mock', 'recipient')
		];
		$expects = [
			'uid_owner' => 'currentUser',
			'displayname_owner' => 'currentUser',
			'token' => 'myToken',
			'share_with' => null,
			'can_edit' => true,
			'can_delete' => true,
			'item_permissions' => 11,
			'url' => 'myLink',
			'password' => null,
			'otp_provider' => 'mock',
			'otp_recipient' => 'recipient'
		];

		$result['Link share with one time password'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_LINK);
		$methods = [
			'setShareOwner' => 'currentUser',
			'setToken' => 'myToken',
		];
		$expects = [
			'token' => 'myToken',
			'share_with' => null,
			'can_edit' => true,
			'can_delete' => true,
			'url' => 'myLink',
			'password' => null,
			'uid_file_owner' => 'currentUser',
			'displayname_file_owner' => 'currentUser',
			'item_permissions' => 7,
			'otp_provider' => null,
			'otp_recipient' => null
		];

		$users = [[ 'currentUser', ['getDisplayName' => 'currentUser']]];
		$result['Link share with current user as file owner'] = self::formatShareCase($shareWithExpects, $methods, $expects, $users);

		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_LINK);
		$methods = [
			'setSharedBy' => 'currentUser',
			'setToken' => 'myToken',
			'setPermissions' => Constants::PERMISSION_ALL,
		];
		$expects = [
			'share_with' => null,
			'can_edit' => true,
			'can_delete' => true,
			'password' => null,
			'uid_owner' => 'currentUser',
			'displayname_owner' => 'currentUser',
			'permissions' => 31,
			'item_permissions' => 31,
			'token' => null,
			'url' => null,
			'otp_provider' => null,
			'otp_recipient' => null
		];

		$users = [['currentUser', ['getDisplayName' => 'currentUser']]];
		$result['Link share with current user as initiator and share permissions higher than node permissions'] = self::formatShareCase($shareWithExpects, $methods, $expects, $users);

		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_REMOTE, $folder);
		$methods = [
			'setSharedWith' => 'user@server.com',
			'setExpirationDate' => new \DateTime('2001-02-03T04:05:06'),
		];
		$expects = [
			'expiration' => '2001-02-03 04:05:06',
			'share_with' => 'user@server.com',
			'share_with_displayname' => 'foobar',
			'is_trusted_server' => false,
			'otp_provider' => null,
			'otp_recipient' => null
		];

		$result['Remote share'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_REMOTE_GROUP, $folder);
		$methods = [
			'setSharedWith' => 'user@server.com',
			'setExpirationDate' => new \DateTime('2001-02-03T04:05:06'),
		];
		$expects = [
			'expiration' => '2001-02-03 04:05:06',
			'share_with' => 'user@server.com',
			'share_with_displayname' => 'foobar',
			'is_trusted_server' => false,
			'otp_provider' => null,
			'otp_recipient' => null
		];

		$result['Remote group share'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		// Circle with id, display name and avatar set by the Circles app
		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_CIRCLE, $folder);
		$methods = [
			'setSharedWith' => 'Circle (Public circle, circleOwner) [4815162342]',
			'setSharedWithDisplayName' => 'The display name',
			'setSharedWithAvatar' => 'path/to/the/avatar',
			'setNote' => '',
		];
		$expects = [
			'note' => '',
			'share_with' => '4815162342',
			'share_with_displayname' => 'The display name',
			'share_with_avatar' => 'path/to/the/avatar',
			'otp_provider' => null,
			'otp_recipient' => null
		];

		$result['Circle with id, display name and avatar set by the Circles app'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		// Circle with id set by the Circles app
		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_CIRCLE, $folder);
		$methods = [
			'setSharedWith' => 'Circle (Public circle, circleOwner) [4815162342]',
			'setNote' => '',
		];
		$expects = [
			'share_with' => '4815162342',
			'share_with_displayname' => 'Circle (Public circle, circleOwner)',
			'share_with_avatar' => '',
			'note' => '',
			'otp_provider' => null,
			'otp_recipient' => null
		];

		$result['Circle with id set by the Circles app'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		// Circle with id not set by the Circles app
		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_CIRCLE, $folder);
		$methods = [
			'setSharedWith' => 'Circle (Public circle, circleOwner)',
			'setNote' => '',
		];
		$expects = [
			'note' => '',
			'share_with' => 'Circle',
			'share_with_displayname' => 'Circle (Public circle, circleOwner)',
			'share_with_avatar' => '',
			'otp_provider' => null,
			'otp_recipient' => null
		];

		$result['Circle with id not set by the Circles app'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		// No node
		$shareWithExpects = self::getShareWithExpects(nodeInfo: false);
		$result['No node'] = self::formatShareCase($shareWithExpects, exception: true);

		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_EMAIL, $folder);
		$methods = [
			'setSharedWith' => 'user@server.com',
			'setPassword' => 'password',
			'setNote' => '',
		];
		$expects = [
			'note' => '',
			'share_with' => 'user@server.com',
			'share_with_displayname' => 'mail display name',
			'password' => 'redacted',
			'password_expiration_time' => null,
			'otp_provider' => null,
			'otp_recipient' => null
		];

		$result['Mail share'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		$methods['setSendPasswordByTalk'] = true;
		$expects['send_password_by_talk'] = true;

		$result['Mail share with send password by talk'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_EMAIL);
		$methods = [
			'setSharedWith' => 'user@server.com',
			'setSharedBy' => 'currentUser',
			'setToken' => 'myToken',
		];
		$expects = [
			'share_with' => 'user@server.com',
			'share_with_displayname' => 'mail display name',
			'uid_owner' => 'currentUser',
			'displayname_owner' => 'currentUser',
			'token' => 'myToken',
			'can_edit' => true,
			'can_delete' => true,
			'item_permissions' => 11,
			'password' => null,
			'password_expiration_time' => null,
			'otp_provider' => null,
			'otp_recipient' => null
		];

		$result['Mail share with current user as initiator and token'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_EMAIL);
		$methods = [
			'setSharedWith' => 'user@server.com',
			'setShareOwner' => 'currentUser',
			'setToken' => 'myToken',
		];
		$expects = [
			'share_with' => 'user@server.com',
			'share_with_displayname' => 'mail display name',
			'uid_file_owner' => 'currentUser',
			'displayname_file_owner' => 'currentUser',
			'token' => 'myToken',
			'can_edit' => true,
			'can_delete' => true,
			'item_permissions' => 7,
			'password' => null,
			'password_expiration_time' => null,
		];

		$users = [[ 'currentUser', [ 'getDisplayName' => 'currentUser' ]],];
		$result['Mail share with current user as file owner'] = self::formatShareCase($shareWithExpects, $methods, $expects, $users);

		$shareWithExpects = self::getShareWithExpects(IShare::TYPE_EMAIL);
		$methods = [
			'setSharedWith' => 'user@server.com',
			'setSharedBy' => 'currentUser',
			'setToken' => 'myToken',
			'setPermissions' => Constants::PERMISSION_ALL,
		];
		$expects = [
			'share_with' => 'user@server.com',
			'share_with_displayname' => 'mail display name',
			'uid_owner' => 'currentUser',
			'displayname_owner' => 'currentUser',
			'token' => null,
			'can_edit' => true,
			'can_delete' => true,
			'permissions' => 31,
			'item_permissions' => 31,
			'password' => null,
			'password_expiration_time' => null,
		];

		$users = [['currentUser', ['getDisplayName' => 'currentUser']]];
		$result['Mail share with current user as initiator and share permissions higher than node permissions'] = self::formatShareCase($shareWithExpects, $methods, $expects, $users);

		// Preview is available
		$shareWithExpects = self::getShareWithExpects(nodeInfo: $fileWithPreview);
		$methods = [
			'setShareOwner' => 'currentUser',
		];
		$expects = [
			'uid_file_owner' => 'currentUser',
			'displayname_file_owner' => 'currentUser',
			'share_with_displayname_unique' => 'recipient',
			'has_preview' => true,
			'can_edit' => true,
			'can_delete' => true,
			'item_permissions' => 11,
		];

		$result['With preview available'] = self::formatShareCase($shareWithExpects, $methods, $expects);

		return $result;
	}

	#[DataProvider(methodName: 'dataFormatShare')]
	#[\PHPUnit\Framework\Attributes\Group(name: 'OTP')]
	public function testFormatShare(
		array $expects,
		array $shareParams,
		array $users,
		bool $exception,
	): void {
		$users = array_map(
			function ($user) {
				$mock = $this->createMock(IUser::class);
				$mock->method('getUID')->willReturn($user[0]);
				foreach ($user[1] as $method => $return) {
					$mock->method($method)->willReturn($return);
				}
				return [$user[0],$mock];
			},
			$users
		);

		$share = $this->getConfiguredShare($shareParams);

		$this->userManager->method('get')->willReturnMap($users);

		$recipientGroup = $this->createMock(IGroup::class);
		$recipientGroup->method('getDisplayName')->willReturn('recipientGroupDisplayName');
		$this->groupManager->method('get')->willReturnMap([
			['recipientGroup', $recipientGroup],
		]);

		$this->urlGenerator->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', ['token' => 'myToken'])
			->willReturn('myLink');

		$userFolder = $this->createMock(IUserFolder::class);
		if (!$exception) {
			$userFolder->method('getFirstNodeById')
				->with($share->getNodeId())
				->willReturn($share->getNode());

			$userFolder->method('getRelativePath')
				->with($share->getNode()->getPath())
				->willReturnArgument(0);
		}
		$this->rootFolder->method('getUserFolder')->with($this->currentUser)->willReturn($userFolder);
		$this->dateTimeZone->method('getTimezone')->willReturn(new \DateTimeZone('UTC'));

		$cm = $this->createMock(\OCP\Contacts\IManager::class);
		$this->overwriteService(\OCP\Contacts\IManager::class, $cm);

		$cm->method('search')
			->willReturnMap([
				['user@server.com', ['CLOUD'], [
					'limit' => 1,
					'enumeration' => false,
					'strict_search' => true,
				],
					[
						[
							'CLOUD' => [
								'user@server.com',
							],
							'FN' => 'foobar',
						],
					],
				],
				['user@server.com', ['EMAIL'], [
					'limit' => 1,
					'enumeration' => false,
					'strict_search' => true,
				],
					[
						[
							'EMAIL' => [
								'user@server.com',
							],
							'FN' => 'mail display name',
						],
					],
				],
			]);

		try {
			$result = $this->invokePrivate($this->ocs, 'formatShare', [$share]);
			$this->assertFalse($exception);
			$this->assertEquals($expects, $result);
		} catch (NotFoundException $e) {
			$this->assertTrue($exception);
		}
	}

	private function getConfiguredShare(array $shareMethods): IShare {
		$share = $this->newShare();
		foreach ($shareMethods as $method => $value) {
			if ($method === 'setAttributes') {
				$shareAttributes = $this->createMock(IShareAttributes::class);
				$shareAttributes->method('toArray')->willReturn($value);
				$shareAttributes->method('getAttribute')->with('permissions', 'download')->willReturn(true);
				$value = $shareAttributes;
			} elseif ($method === 'setNode') {
				if (!$value instanceof Node) {
					['class' => $nodeClass, 'mimeType' => $mime, 'path' => $path, 'id' => $id, 'permissions' => $permissions] = $value;
					$node = $this->createMockNode($nodeClass, $id, $path, $mime, $permissions);
					$value = $node;
				}
			}

			$share->{$method}($value);
		}

		return $share;
	}

	/**
	 * @param class-string<Node> $class
	 */
	private function createMockNode(string $class, int $id, string $path, string $mimeType, int $permissions): Node&MockObject {
		$node = $this->createMock($class);
		$node->method('getMimeType')->willReturn($mimeType);

		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getMountType')->willReturn('');
		$node->method('getMountPoint')->willReturn($mountPoint);

		$node->method('getPath')->willReturn($path);
		$node->method('getId')->willReturn($id);

		$parent = $this->createMock(Folder::class);
		$parent->method('getId')->willReturn(1);
		$node->method('getParent')->willReturn($parent);

		$node->method('getSize')->willReturn(123456);
		$node->method('getMTime')->willReturn(1234567890);

		$cache = $this->createMock(ICache::class);
		$cache->method('getNumericStorageId')->willReturn(100);
		$storage = $this->createMock(IStorage::class);
		$storage->method('getId')->willReturn('storageId');
		$storage->method('getCache')->willReturn($cache);

		$node->method('getStorage')->willReturn($storage);
		$node->method('getPermissions')->willReturn($permissions);

		return $node;
	}

	public static function dataFormatRoomShare(): array {
		$result = [];

		$result[] = [
			[
				'id' => '42',
				'share_type' => IShare::TYPE_ROOM,
				'uid_owner' => 'initiator',
				'displayname_owner' => 'initiator',
				'permissions' => 1,
				'stime' => 946684862,
				'parent' => null,
				'expiration' => null,
				'token' => null,
				'uid_file_owner' => 'owner',
				'displayname_file_owner' => 'owner',
				'note' => 'personal note',
				'path' => 'file',
				'item_type' => 'file',
				'storage_id' => 'storageId',
				'storage' => 100,
				'item_source' => 3,
				'file_source' => 3,
				'file_parent' => 1,
				'file_target' => 'myTarget',
				'share_with' => 'recipientRoom',
				'share_with_displayname' => '',
				'mail_send' => 0,
				'mimetype' => 'myMimeType',
				'has_preview' => false,
				'hide_download' => 0,
				'label' => '',
				'can_edit' => false,
				'can_delete' => false,
				'item_size' => 123456,
				'item_mtime' => 1234567890,
				'is-mount-root' => false,
				'mount-type' => '',
				'original_displayname' => null,
				'attributes' => null,
				'item_permissions' => 1,
				'otp_provider' => null,
				'otp_recipient' => null
			], false, []
		];

		$result[] = [
			[
				'id' => '42',
				'share_type' => IShare::TYPE_ROOM,
				'uid_owner' => 'initiator',
				'displayname_owner' => 'initiator',
				'permissions' => 1,
				'stime' => 946684862,
				'parent' => null,
				'expiration' => null,
				'token' => null,
				'uid_file_owner' => 'owner',
				'displayname_file_owner' => 'owner',
				'note' => 'personal note',
				'path' => 'file',
				'item_type' => 'file',
				'storage_id' => 'storageId',
				'storage' => 100,
				'item_source' => 3,
				'file_source' => 3,
				'file_parent' => 1,
				'file_target' => 'myTarget',
				'share_with' => 'recipientRoom',
				'share_with_displayname' => 'recipientRoomName',
				'mail_send' => 0,
				'mimetype' => 'myMimeType',
				'has_preview' => false,
				'hide_download' => 0,
				'label' => '',
				'can_edit' => false,
				'can_delete' => false,
				'item_size' => 123456,
				'item_mtime' => 1234567890,
				'is-mount-root' => false,
				'mount-type' => '',
				'original_displayname' => null,
				'attributes' => null,
				'item_permissions' => 9,
				'otp_provider' => null,
				'otp_recipient' => null
			], true, [
				'share_with_displayname' => 'recipientRoomName'
			]
		];

		return $result;
	}

	/**
	 *
	 * @param array $expects
	 * @param IShare $share
	 * @param bool $helperAvailable
	 * @param array $formatShareByHelper
	 */
	#[DataProvider(methodName: 'dataFormatRoomShare')]
	public function testFormatRoomShare(array $expects, bool $helperAvailable, array $formatShareByHelper): void {
		$share = $this->getConfiguredShare([
			...self::getShareWithExpects(IShare::TYPE_ROOM)['methods'],
			'setSharedWith' => 'recipientRoom',
		]);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')
			->with($share->getNodeId())
			->willReturn($share->getNode());
		$userFolder->method('getRelativePath')
			->with($share->getNode()->getPath())
			->willReturnArgument(0);
		$this->rootFolder->method('getUserFolder')->with($this->currentUser)->willReturn($userFolder);

		if (!$helperAvailable) {
			$this->appManager->method('isEnabledForUser')
				->with('spreed')
				->willReturn(false);
		} else {
			$this->appManager->method('isEnabledForUser')
				->with('spreed')
				->willReturn(true);

			$helper = $this->mockTalkController();
			$helper ->method('formatShare')
				->with($share)
				->willReturn($formatShareByHelper);
			$helper->method('canAccessShare')
				->with($share)
				->willReturn(true);
		}

		$result = $this->invokePrivate($this->ocs, 'formatShare', [$share]);
		$this->assertEquals($expects, $result);
	}

	/**
	 * @return list{Folder, Folder}
	 */
	private function getNonSharedUserFolder(): array {
		$node = $this->getMockBuilder(Folder::class)->getMock();
		$userFolder = $this->createMock(IUserFolder::class);
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnMap([
				['OCA\Files_Sharing\External\Storage', false],
				['OCA\Files_Sharing\SharedStorage', false],
			]);
		$userFolder->method('getStorage')->willReturn($storage);
		$node->method('getStorage')->willReturn($storage);
		$node->method('getId')->willReturn(42);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($this->currentUser);
		$node->method('getOwner')->willReturn($user);
		return [$userFolder, $node];
	}

	/**
	 * @return list{IUserFolder, File}
	 */
	private function getNonSharedUserFile(): array {
		$node = $this->getMockBuilder(File::class)->getMock();
		$userFolder = $this->createMock(IUserFolder::class);
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')
			->willReturnMap([
				['OCA\Files_Sharing\External\Storage', false],
				['OCA\Files_Sharing\SharedStorage', false],
			]);
		$userFolder->method('getStorage')->willReturn($storage);
		$node->method('getStorage')->willReturn($storage);
		$node->method('getId')->willReturn(42);
		return [$userFolder, $node];
	}

	public function testPopulateTags(): void {
		$tagger = $this->createMock(ITags::class);
		$this->tagManager->method('load')
			->with('files')
			->willReturn($tagger);
		$data = [
			['file_source' => 10],
			['file_source' => 22, 'foo' => 'bar'],
			['file_source' => 42, 'x' => 'y'],
		];
		$tags = [
			10 => ['tag3'],
			42 => ['tag1', 'tag2'],
		];
		$tagger->method('getTagsForObjects')
			->with([10, 22, 42])
			->willReturn($tags);

		$result = self::invokePrivate($this->ocs, 'populateTags', [$data]);
		$this->assertSame([
			['file_source' => 10, 'tags' => ['tag3']],
			['file_source' => 22, 'foo' => 'bar', 'tags' => []],
			['file_source' => 42, 'x' => 'y', 'tags' => ['tag1', 'tag2']],
		], $result);
	}

	public static function trustedServerProvider(): array {
		return [
			'Trusted server' => [true, true],
			'Untrusted server' => [false, false],
		];
	}

	#[Group('DB')]
	#[DataProvider(methodName: 'trustedServerProvider')]
	public function testFormatShareWithFederatedShare(bool $isKnownServer, bool $isTrusted): void {
		$nodeId = 12;
		$nodePath = '/test.txt';

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn($nodeId);
		$node->method('getPath')->willReturn($nodePath);
		$node->method('getInternalPath')->willReturn(ltrim($nodePath, '/'));
		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getMountType')->willReturn('local');
		$node->method('getMountPoint')->willReturn($mountPoint);
		$node->method('getMimetype')->willReturn('text/plain');
		$storage = $this->createMock(IStorage::class);
		$storageCache = $this->createMock(ICache::class);
		$storageCache->method('getNumericStorageId')->willReturn(1);
		$storage->method('getCache')->willReturn($storageCache);
		$storage->method('getId')->willReturn('home::shareOwner');
		$node->method('getStorage')->willReturn($storage);
		$parent = $this->createMock(Folder::class);
		$parent->method('getId')->willReturn(2);
		$node->method('getParent')->willReturn($parent);
		$node->method('getSize')->willReturn(1234);
		$node->method('getMTime')->willReturn(1234567890);

		$share = $this->createShare(
			1,
			IShare::TYPE_REMOTE,
			'recipient@remoteserver.com', // shared with
			'sender@testserver.com',      // shared by
			'shareOwner',                 // share owner
			$node,
			Constants::PERMISSION_READ,
			time(),
			null,
			2,
			$nodePath,
			$nodeId
		);

		$this->previewManager->method('isAvailable')->with($node)->willReturn(false);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')
			->with($share->getNodeId())
			->willReturn($node);
		$userFolder->method('getRelativePath')
			->with($node->getPath())
			->willReturnArgument(0);
		$this->rootFolder->method('getUserFolder')->with($this->currentUser)->willReturn($userFolder);

		$serverName = 'remoteserver.com';
		$this->trustedServers->method('isTrustedServer')
			->with($serverName)
			->willReturn($isKnownServer);

		$result = $this->invokePrivate($this->ocs, 'formatShare', [$share]);

		$this->assertSame($isTrusted, $result['is_trusted_server']);
	}

	#[Group('DB')]
	public function testFormatShareWithFederatedShareWithAtInUsername(): void {
		$nodeId = 12;
		$nodePath = '/test.txt';

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn($nodeId);
		$node->method('getPath')->willReturn($nodePath);
		$node->method('getInternalPath')->willReturn(ltrim($nodePath, '/'));
		$mountPoint = $this->createMock(IMountPoint::class);
		$mountPoint->method('getMountType')->willReturn('local');
		$node->method('getMountPoint')->willReturn($mountPoint);
		$node->method('getMimetype')->willReturn('text/plain');
		$storage = $this->createMock(IStorage::class);
		$storageCache = $this->createMock(ICache::class);
		$storageCache->method('getNumericStorageId')->willReturn(1);
		$storage->method('getCache')->willReturn($storageCache);
		$storage->method('getId')->willReturn('home::shareOwner');
		$node->method('getStorage')->willReturn($storage);
		$parent = $this->createMock(Folder::class);
		$parent->method('getId')->willReturn(2);
		$node->method('getParent')->willReturn($parent);
		$node->method('getSize')->willReturn(1234);
		$node->method('getMTime')->willReturn(1234567890);

		$share = $this->createShare(
			1,
			IShare::TYPE_REMOTE,
			'recipient@domain.com@remoteserver.com',
			'sender@testserver.com',
			'shareOwner',
			$node,
			Constants::PERMISSION_READ,
			time(),
			null,
			2,
			$nodePath,
			$nodeId
		);

		$this->previewManager->method('isAvailable')->with($node)->willReturn(false);

		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->method('getFirstNodeById')
			->with($share->getNodeId())
			->willReturn($node);
		$userFolder->method('getRelativePath')
			->with($node->getPath())
			->willReturnArgument(0);
		$this->rootFolder->method('getUserFolder')->with($this->currentUser)->willReturn($userFolder);

		$serverName = 'remoteserver.com';
		$this->trustedServers->method('isTrustedServer')
			->with($serverName)
			->willReturn(true);

		$result = $this->invokePrivate($this->ocs, 'formatShare', [$share]);

		$this->assertTrue($result['is_trusted_server']);
	}

	public function testOwnerCanAlwaysDownload(): void {
		$ocs = $this->mockFormatShare();

		$share = $this->createMock(IShare::class);
		$node = $this->createMock(File::class);
		$userFolder = $this->createMock(IUserFolder::class);
		$owner = $this->createMock(IUser::class);

		$share->method('getSharedBy')->willReturn('sharedByUser');
		$share->method('getNodeId')->willReturn(42);
		$node->method('getOwner')->willReturn($owner);
		$owner->method('getUID')->willReturn('sharedByUser');

		$userFolder->method('getById')->with(42)->willReturn([$node]);
		$this->rootFolder->method('getUserFolder')->with('sharedByUser')->willReturn($userFolder);

		// Expect hideDownload to be set to false since owner can always download
		$share->expects($this->once())->method('setHideDownload')->with(false);

		$this->invokePrivate($ocs, 'checkInheritedAttributes', [$share]);
	}

	private function createSharedMount(IShare ...$shares): SharedMount&MockObject {
		$mount = $this->createMock(SharedMount::class);
		$mount->method('getGroupedShares')->willReturn($shares);
		return $mount;
	}

	public function testParentHideDownloadEnforcedOnChild(): void {
		$ocs = $this->mockFormatShare();

		$share = $this->createMock(IShare::class);
		$node = $this->createMock(File::class);
		$userFolder = $this->createMock(IUserFolder::class);
		$owner = $this->createMock(IUser::class);
		$storage = $this->createMock(SharedStorage::class);
		$originalShare = $this->createMock(IShare::class);

		$share->method('getSharedBy')->willReturn('sharedByUser');
		$share->method('getNodeId')->willReturn(42);
		$share->method('getHideDownload')->willReturn(false); // User wants to allow downloads
		$node->method('getOwner')->willReturn($owner);
		$owner->method('getUID')->willReturn('differentOwner');
		$node->method('getStorage')->willReturn($storage);
		$storage->method('instanceOfStorage')->with(SharedStorage::class)->willReturn(true);
		$storage->method('getInstanceOfStorage')->with(SharedStorage::class)->willReturn($storage);
		$storage->method('getShare')->willReturn($originalShare);
		$node->method('getMountPoint')->willReturn($this->createSharedMount($originalShare));
		$originalShare->method('getHideDownload')->willReturn(true); // Parent hides download
		$originalShare->method('getAttributes')->willReturn(null);

		$userFolder->method('getById')->with(42)->willReturn([$node]);
		$this->rootFolder->method('getUserFolder')->with('sharedByUser')->willReturn($userFolder);

		// Should be forced to hide download due to parent restriction
		$share->expects($this->once())->method('setHideDownload')->with(true);

		$this->invokePrivate($ocs, 'checkInheritedAttributes', [$share]);
	}

	public function testUserCanHideWhenParentAllows(): void {
		$ocs = $this->mockFormatShare();

		$share = $this->createMock(IShare::class);
		$node = $this->createMock(File::class);
		$userFolder = $this->createMock(IUserFolder::class);
		$owner = $this->createMock(IUser::class);
		$storage = $this->createMock(SharedStorage::class);
		$originalShare = $this->createMock(IShare::class);

		$share->method('getSharedBy')->willReturn('sharedByUser');
		$share->method('getNodeId')->willReturn(42);
		$share->method('getHideDownload')->willReturn(true); // User chooses to hide downloads
		$node->method('getOwner')->willReturn($owner);
		$owner->method('getUID')->willReturn('differentOwner');
		$node->method('getStorage')->willReturn($storage);
		$storage->method('instanceOfStorage')->with(SharedStorage::class)->willReturn(true);
		$storage->method('getInstanceOfStorage')->with(SharedStorage::class)->willReturn($storage);
		$storage->method('getShare')->willReturn($originalShare);
		$node->method('getMountPoint')->willReturn($this->createSharedMount($originalShare));
		$originalShare->method('getHideDownload')->willReturn(false); // Parent allows download
		$originalShare->method('getAttributes')->willReturn(null);

		$userFolder->method('getById')->with(42)->willReturn([$node]);
		$this->rootFolder->method('getUserFolder')->with('sharedByUser')->willReturn($userFolder);

		// Should respect user's choice to hide downloads
		$share->expects($this->once())->method('setHideDownload')->with(true);

		$this->invokePrivate($ocs, 'checkInheritedAttributes', [$share]);
	}

	public function testParentDownloadAttributeInherited(): void {
		$ocs = $this->mockFormatShare();

		$share = $this->createMock(IShare::class);
		$node = $this->createMock(File::class);
		$userFolder = $this->createMock(IUserFolder::class);
		$owner = $this->createMock(IUser::class);
		$storage = $this->createMock(SharedStorage::class);
		$originalShare = $this->createMock(IShare::class);
		$attributes = $this->createMock(IShareAttributes::class);
		$shareAttributes = $this->createMock(IShareAttributes::class);

		$share->method('getSharedBy')->willReturn('sharedByUser');
		$share->method('getNodeId')->willReturn(42);
		$share->method('getHideDownload')->willReturn(false); // User wants to allow downloads
		$share->method('getAttributes')->willReturn($shareAttributes);
		$share->method('newAttributes')->willReturn($shareAttributes);
		$node->method('getOwner')->willReturn($owner);
		$owner->method('getUID')->willReturn('differentOwner');
		$node->method('getStorage')->willReturn($storage);
		$storage->method('instanceOfStorage')->with(SharedStorage::class)->willReturn(true);
		$storage->method('getInstanceOfStorage')->with(SharedStorage::class)->willReturn($storage);
		$storage->method('getShare')->willReturn($originalShare);
		$node->method('getMountPoint')->willReturn($this->createSharedMount($originalShare));
		$originalShare->method('getHideDownload')->willReturn(false);
		$originalShare->method('getAttributes')->willReturn($attributes);
		$attributes->method('getAttribute')->with('permissions', 'download')->willReturn(false); // Parent forbids download

		$userFolder->method('getById')->with(42)->willReturn([$node]);
		$this->rootFolder->method('getUserFolder')->with('sharedByUser')->willReturn($userFolder);

		// Should be forced to hide download and set download attribute to false
		$share->expects($this->once())->method('setHideDownload')->with(true);
		$shareAttributes->expects($this->once())->method('setAttribute')->with('permissions', 'download', false);
		$share->expects($this->once())->method('setAttributes')->with($shareAttributes);

		$this->invokePrivate($ocs, 'checkInheritedAttributes', [$share]);
	}

	public function testFederatedStorageRespectsUserChoice(): void {
		$ocs = $this->mockFormatShare();

		$share = $this->createMock(IShare::class);
		$node = $this->createMock(File::class);
		$userFolder = $this->createMock(IUserFolder::class);
		$owner = $this->createMock(IUser::class);
		$storage = $this->createMock(Storage::class);

		$share->method('getSharedBy')->willReturn('sharedByUser');
		$share->method('getNodeId')->willReturn(42);
		$share->method('getHideDownload')->willReturn(true); // User chooses to hide downloads
		$node->method('getOwner')->willReturn($owner);
		$owner->method('getUID')->willReturn('differentOwner');
		$node->method('getStorage')->willReturn($storage);
		$storage->method('instanceOfStorage')->willReturnMap([
			[SharedStorage::class, false],
			[Storage::class, true]
		]);

		$userFolder->method('getById')->with(42)->willReturn([$node]);
		$this->rootFolder->method('getUserFolder')->with('sharedByUser')->willReturn($userFolder);

		// For federated storage, should respect user's choice
		$share->expects($this->once())->method('setHideDownload')->with(true);

		$this->invokePrivate($ocs, 'checkInheritedAttributes', [$share]);
	}

	public function testUserAllowsDownloadWhenParentPermits(): void {
		$ocs = $this->mockFormatShare();

		$share = $this->createMock(IShare::class);
		$node = $this->createMock(File::class);
		$userFolder = $this->createMock(IUserFolder::class);
		$owner = $this->createMock(IUser::class);
		$storage = $this->createMock(SharedStorage::class);
		$originalShare = $this->createMock(IShare::class);

		$share->method('getSharedBy')->willReturn('sharedByUser');
		$share->method('getNodeId')->willReturn(42);
		$share->method('getHideDownload')->willReturn(false); // User wants to allow downloads
		$node->method('getOwner')->willReturn($owner);
		$owner->method('getUID')->willReturn('differentOwner');
		$node->method('getStorage')->willReturn($storage);
		$storage->method('instanceOfStorage')->with(SharedStorage::class)->willReturn(true);
		$storage->method('getInstanceOfStorage')->with(SharedStorage::class)->willReturn($storage);
		$storage->method('getShare')->willReturn($originalShare);
		$node->method('getMountPoint')->willReturn($this->createSharedMount($originalShare));
		$originalShare->method('getHideDownload')->willReturn(false); // Parent allows download
		$originalShare->method('getAttributes')->willReturn(null);

		$userFolder->method('getById')->with(42)->willReturn([$node]);
		$this->rootFolder->method('getUserFolder')->with('sharedByUser')->willReturn($userFolder);

		// Should allow downloads as both user and parent permit it
		$share->expects($this->once())->method('setHideDownload')->with(false);

		$this->invokePrivate($ocs, 'checkInheritedAttributes', [$share]);
	}

	public function testWrapperStorageUnwrapped(): void {
		$ocs = $this->mockFormatShare();

		$share = $this->createMock(IShare::class);
		$node = $this->createMock(File::class);
		$userFolder = $this->createMock(IUserFolder::class);
		$owner = $this->createMock(IUser::class);
		$wrapperStorage = $this->createMock(Wrapper::class);
		$innerStorage = $this->createMock(SharedStorage::class);
		$originalShare = $this->createMock(IShare::class);

		$share->method('getSharedBy')->willReturn('sharedByUser');
		$share->method('getNodeId')->willReturn(42);
		$share->method('getHideDownload')->willReturn(false);
		$node->method('getOwner')->willReturn($owner);
		$owner->method('getUID')->willReturn('differentOwner');
		$node->method('getStorage')->willReturn($wrapperStorage);
		$wrapperStorage->method('instanceOfStorage')->with(SharedStorage::class)->willReturn(true);
		$wrapperStorage->method('getInstanceOfStorage')->with(SharedStorage::class)->willReturn($innerStorage);
		$innerStorage->method('getShare')->willReturn($originalShare);
		$originalShare->method('getHideDownload')->willReturn(false);
		$originalShare->method('getAttributes')->willReturn(null);

		$userFolder->method('getById')->with(42)->willReturn([$node]);
		$this->rootFolder->method('getUserFolder')->with('sharedByUser')->willReturn($userFolder);

		$share->expects($this->once())->method('setHideDownload')->with(false);

		$this->invokePrivate($ocs, 'checkInheritedAttributes', [$share]);
	}

	public static function dataValidateToken(): array {
		return [
			'empty token' => ['', false],
			'single character' => ['a', true],
			'letters numbers and hyphen' => ['abc-123', true],
			'invalid character' => ['abc_123', false],
			'32 characters (oc_share.token column limit)' => [str_repeat('a', 32), true],
			'32 non-ascii characters' => [str_repeat('é', 32), false],
			'33 characters (exceeds oc_share.token column limit)' => [str_repeat('a', 33), false],
		];
	}

	#[DataProvider('dataValidateToken')]
	public function testValidateToken(string $token, bool $expected): void {
		$this->assertSame($expected, $this->invokePrivate($this->ocs, 'validateToken', [$token]));
	}

	/**
	 * Helper to allow testing Talk integration even if Talk
	 * is not available during tests.
	 */
	private function mockTalkController(): MockObject {
		if (class_exists(\OCA\Talk\Share\Helper\ShareAPIController::class)) {
			$helper = $this->createMock(\OCA\Talk\Share\Helper\ShareAPIController::class);
		} else {
			$helper = $this->createMock(InternalTalkShareAPIController::class);
		}

		$this->serverContainer->method('get')
			->with(\OCA\Talk\Share\Helper\ShareAPIController::class)
			->willReturn($helper);
		return $helper;
	}
}
