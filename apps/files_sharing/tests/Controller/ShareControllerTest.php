<?php

/**
 * SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Files_Sharing\Tests\Controllers;

use OC\Files\Node\Folder;
use OC\Share20\Manager;
use OCA\FederatedFileSharing\FederatedShareProvider;
use OCA\Files_Sharing\Controller\ShareController;
use OCA\Files_Sharing\DefaultPublicShareTemplateProvider;
use OCA\Files_Sharing\Event\BeforeTemplateRenderedEvent;
use OCP\Accounts\IAccount;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\IAccountProperty;
use OCP\Activity\IManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Template\ExternalShareMenuAction;
use OCP\AppFramework\Http\Template\LinkMenuAction;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\AppFramework\Http\Template\SimpleMenuAction;
use OCP\AppFramework\Services\IInitialState;
use OCP\Constants;
use OCP\Defaults;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Files\NotFoundException;
use OCP\Files\Template\ITemplateManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IPreview;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;
use OCP\Server;
use OCP\Share\Events\ShareLinkAccessFailedEvent;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IAttributes;
use OCP\Share\IPublicShareTemplateFactory;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\Traits\UserTrait;

/**
 * @package OCA\Files_Sharing\Controllers
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class ShareControllerTest extends \Test\TestCase {
	use UserTrait;

	private string $user;
	private string $oldUser;
	private string $appName = 'files_sharing';
	private ShareController $shareController;

	private IL10N&MockObject $l10n;
	private IConfig&MockObject $config;
	private ISession&MockObject $session;
	private Defaults&MockObject $defaults;
	private IAppConfig&MockObject $appConfig;
	private Manager&MockObject $shareManager;
	private IPreview&MockObject $previewManager;
	private IUserManager&MockObject $userManager;
	private ITemplateManager&MockObject $templateManager;
	private IInitialState&MockObject $initialState;
	private IURLGenerator&MockObject $urlGenerator;
	private ISecureRandom&MockObject $secureRandom;
	private IAccountManager&MockObject $accountManager;
	private IEventDispatcher&MockObject $eventDispatcher;
	private FederatedShareProvider&MockObject $federatedShareProvider;
	private IPublicShareTemplateFactory&MockObject $publicShareTemplateFactory;
	private IUserSession&MockObject $userSession;
	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		parent::setUp();
		$this->appName = 'files_sharing';

		$this->shareManager = $this->createMock(Manager::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->session = $this->createMock(ISession::class);
		$this->previewManager = $this->createMock(IPreview::class);
		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->templateManager = $this->createMock(ITemplateManager::class);
		$this->initialState = $this->createMock(IInitialState::class);
		$this->federatedShareProvider = $this->createMock(FederatedShareProvider::class);
		$this->federatedShareProvider->expects($this->any())
			->method('isOutgoingServer2serverShareEnabled')->willReturn(true);
		$this->federatedShareProvider->expects($this->any())
			->method('isIncomingServer2serverShareEnabled')->willReturn(true);
		$this->accountManager = $this->createMock(IAccountManager::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->l10n = $this->createMock(IL10N::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->defaults = $this->createMock(Defaults::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->publicShareTemplateFactory = $this->createMock(IPublicShareTemplateFactory::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->publicShareTemplateFactory
			->expects($this->any())
			->method('getProvider')
			->willReturn(
				new DefaultPublicShareTemplateProvider(
					$this->userManager,
					$this->accountManager,
					$this->previewManager,
					$this->federatedShareProvider,
					$this->urlGenerator,
					$this->eventDispatcher,
					$this->l10n,
					$this->defaults,
					$this->config,
					$this->createMock(IRequest::class),
					$this->templateManager,
					$this->initialState,
					$this->appConfig,
					$this->logger,
				)
			);

		$this->shareController = new ShareController(
			$this->appName,
			$this->createMock(IRequest::class),
			$this->config,
			$this->urlGenerator,
			$this->userManager,
			$this->createMock(IManager::class),
			$this->shareManager,
			$this->session,
			$this->previewManager,
			$this->createMock(IRootFolder::class),
			$this->federatedShareProvider,
			$this->accountManager,
			$this->eventDispatcher,
			$this->l10n,
			$this->secureRandom,
			$this->defaults,
			$this->publicShareTemplateFactory,
			$this->userSession,
		);

		// Store current user
		$this->oldUser = \OC_User::getUser();

		// Create a dummy user
		$this->user = Server::get(ISecureRandom::class)->generate(12, ISecureRandom::CHAR_LOWER);

		$this->createUser($this->user, $this->user);
		Server::get(ISetupManager::class)->tearDown();
		$this->loginAsUser($this->user);
	}

	protected function tearDown(): void {
		Server::get(ISetupManager::class)->tearDown();
		\OC_User::setUserId('');
		$user = Server::get(IUserManager::class)->get($this->user);
		if ($user !== null) {
			$user->delete();
		}
		\OC_User::setIncognitoMode(false);

		Server::get(ISession::class)->set('public_link_authenticated', '');

		// Set old user
		\OC_User::setUserId($this->oldUser);
		$oldUser = Server::get(IUserManager::class)->get($this->oldUser);
		if ($oldUser !== null) {
			Server::get(ISetupManager::class)->setupForUser($oldUser);
		}
		parent::tearDown();
	}

	public function testShowShareInvalidToken(): void {
		$this->shareController->setToken('invalidtoken');

		$this->shareManager
			->expects($this->once())
			->method('getShareByToken')
			->with('invalidtoken')
			->willThrowException(new ShareNotFound());

		$this->expectException(NotFoundException::class);

		// Test without a not existing token
		$this->shareController->showShare();
	}

	public function testAuthFailedDispatchesFailureEvent(): void {
		$this->shareController->setToken('token');
		$share = $this->createMock(IShare::class);
		$this->shareManager->method('getShareByToken')
			->with('token')
			->willReturn($share);
		$this->assertTrue($this->shareController->isValidToken());

		$events = [];
		$this->eventDispatcher->method('dispatchTyped')
			->willReturnCallback(static function (Event $event) use (&$events): void {
				$events[] = $event;
			});

		self::invokePrivate($this->shareController, 'authFailed');

		$failures = array_values(array_filter($events, static fn (Event $event): bool => $event instanceof ShareLinkAccessFailedEvent));
		$this->assertCount(1, $failures);
		$this->assertSame('token', $failures[0]->getToken());
		$this->assertSame($share, $failures[0]->getShare());
		$this->assertSame(ShareLinkAccessFailedEvent::REASON_WRONG_PASSWORD, $failures[0]->getReason());
	}

	public function testShowShareNotAuthenticated(): void {
		$this->shareController->setToken('validtoken');

		$share = Server::get(\OCP\Share\IManager::class)->newShare();
		$share->setPassword('password');

		$this->shareManager
			->expects($this->once())
			->method('getShareByToken')
			->with('validtoken')
			->willReturn($share);

		$this->expectException(NotFoundException::class);

		// Test without a not existing token
		$this->shareController->showShare();
	}

	public function testShowShare(): void {
		$note = 'personal note';
		$filename = 'file1.txt';

		$this->shareController->setToken('token');

		$owner = $this->createMock(IUser::class);
		$owner->method('getDisplayName')->willReturn('ownerDisplay');
		$owner->method('getUID')->willReturn('ownerUID');
		$owner->method('isEnabled')->willReturn(true);

		$initiator = $this->createMock(IUser::class);
		$initiator->method('getDisplayName')->willReturn('initiatorDisplay');
		$initiator->method('getUID')->willReturn('initiatorUID');
		$initiator->method('isEnabled')->willReturn(true);

		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($filename);
		$file->method('getMimetype')->willReturn('text/plain');
		$file->method('getSize')->willReturn(33);
		$file->method('isReadable')->willReturn(true);
		$file->method('isShareable')->willReturn(true);
		$file->method('getId')->willReturn(111);

		$accountName = $this->createMock(IAccountProperty::class);
		$accountName->method('getScope')
			->willReturn(IAccountManager::SCOPE_PUBLISHED);
		$account = $this->createMock(IAccount::class);
		$account->method('getProperty')
			->with(IAccountManager::PROPERTY_DISPLAYNAME)
			->willReturn($accountName);
		$this->accountManager->expects($this->once())
			->method('getAccount')
			->with($owner)
			->willReturn($account);

		/** @var Manager */
		$manager = Server::get(Manager::class);
		$share = $manager->newShare();
		$share->setId('42')
			->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE)
			->setPassword('password')
			->setShareOwner('ownerUID')
			->setSharedBy('initiatorUID')
			->setNode($file)
			->setNote($note)
			->setTarget("/$filename")
			->setToken('token');

		$this->session->method('exists')->with('public_link_authenticated')->willReturn(true);
		$this->session->method('get')->with('public_link_authenticated')->willReturn('42');

		$this->urlGenerator->expects(self::atLeast(2))
			->method('linkToRouteAbsolute')
			->willReturnMap([
				// every file has the show show share url in the opengraph url prop
				['files_sharing.sharecontroller.showShare', ['token' => 'token'], 'shareUrl'],
				// this share is not an image to the default preview is used
				['files_sharing.PublicPreview.getPreview', ['x' => 256, 'y' => 256, 'file' => $share->getTarget(), 'token' => 'token'], 'previewUrl'],
			]);

		$this->urlGenerator->expects($this->once())
			->method('getAbsoluteURL')
			->willReturnMap([
				['/public.php/dav/files/token/?accept=zip', 'downloadUrl'],
			]);

		$this->previewManager->method('isMimeSupported')->with('text/plain')->willReturn(true);

		$this->config->method('getSystemValue')
			->willReturnMap(
				[
					['max_filesize_animated_gifs_public_sharing', 10, 10],
					['enable_previews', true, true],
					['preview_max_x', 1024, 1024],
					['preview_max_y', 1024, 1024],
				]
			);

		$this->shareManager
			->expects($this->once())
			->method('getShareByToken')
			->with('token')
			->willReturn($share);

		$this->userManager->method('get')->willReturnCallback(function (string $uid) use ($owner, $initiator) {
			if ($uid === 'ownerUID') {
				return $owner;
			}
			if ($uid === 'initiatorUID') {
				return $initiator;
			}
			return null;
		});

		$this->eventDispatcher->method('dispatchTyped')->with(
			$this->callback(function ($event) use ($share) {
				if ($event instanceof BeforeTemplateRenderedEvent) {
					return $event->getShare() === $share;
				} else {
					return true;
				}
			})
		);

		$this->l10n->expects($this->any())
			->method('t')
			->willReturnCallback(function ($text, $parameters) {
				return vsprintf($text, $parameters);
			});

		$this->defaults->expects(self::any())
			->method('getProductName')
			->willReturn('Nextcloud');

		// Ensure the correct initial state is setup
		// Shared node is a file so this is a single file share:
		$view = 'public-file-share';
		// Set up initial state
		$initialState = [];
		$this->initialState->expects(self::any())
			->method('provideInitialState')
			->willReturnCallback(function ($key, $value) use (&$initialState): void {
				$initialState[$key] = $value;
			});
		$expectedInitialState = [
			'isPublic' => true,
			'sharingToken' => 'token',
			'sharePermissions' => (Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE),
			'filename' => $filename,
			'view' => $view,
			'fileId' => 111,
			'owner' => 'ownerUID',
			'ownerDisplayName' => 'ownerDisplay',
			'isFileRequest' => false,
			'templates' => [],
		];

		$response = $this->shareController->showShare();

		$this->assertEquals($expectedInitialState, $initialState);

		$csp = new ContentSecurityPolicy();
		$csp->addAllowedFrameDomain('\'self\'');
		$expectedResponse = new PublicTemplateResponse('files', 'index');
		$expectedResponse->setParams(['pageTitle' => $filename]);
		$expectedResponse->setContentSecurityPolicy($csp);
		$expectedResponse->setHeaderTitle($filename);
		$expectedResponse->setHeaderDetails('shared by ownerDisplay');
		$expectedResponse->setHeaderActions([
			new SimpleMenuAction('download', $this->l10n->t('Download'), 'icon-download', 'downloadUrl', 0, '33'),
			new ExternalShareMenuAction($this->l10n->t('Add to your Nextcloud'), 'icon-external', 'owner', 'ownerDisplay', $filename),
			new LinkMenuAction($this->l10n->t('Direct link'), 'icon-public', 'downloadUrl'),
		]);

		$this->assertEquals($expectedResponse, $response);
	}

	public function testShowFileDropShare(): void {
		$filename = 'folder1';

		$this->shareController->setToken('token');

		$owner = $this->createMock(IUser::class);
		$owner->method('getDisplayName')->willReturn('ownerDisplay');
		$owner->method('getUID')->willReturn('ownerUID');
		$owner->method('isEnabled')->willReturn(true);

		$initiator = $this->createMock(IUser::class);
		$initiator->method('getDisplayName')->willReturn('initiatorDisplay');
		$initiator->method('getUID')->willReturn('initiatorUID');
		$initiator->method('isEnabled')->willReturn(true);

		$file = $this->createMock(Folder::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('isShareable')->willReturn(true);
		$file->method('getId')->willReturn(1234);
		$file->method('getMimetype')->willReturn('text/plain');
		$file->method('getName')->willReturn($filename);

		$accountName = $this->createMock(IAccountProperty::class);
		$accountName->method('getScope')
			->willReturn(IAccountManager::SCOPE_PUBLISHED);
		$account = $this->createMock(IAccount::class);
		$account->method('getProperty')
			->with(IAccountManager::PROPERTY_DISPLAYNAME)
			->willReturn($accountName);
		$this->accountManager->expects($this->once())
			->method('getAccount')
			->with($owner)
			->willReturn($account);

		/** @var Manager */
		$manager = Server::get(Manager::class);
		$share = $manager->newShare();
		$share->setId('42')
			->setPermissions(Constants::PERMISSION_CREATE)
			->setPassword('password')
			->setShareOwner('ownerUID')
			->setSharedBy('initiatorUID')
			->setNote('The note')
			->setLabel('A label')
			->setNode($file)
			->setTarget("/$filename")
			->setToken('token');

		$this->appConfig
			->expects($this->once())
			->method('getValueString')
			->with('core', 'shareapi_public_link_disclaimertext', '')
			->willReturn('My disclaimer text');

		$this->session->method('exists')->with('public_link_authenticated')->willReturn(true);
		$this->session->method('get')->with('public_link_authenticated')->willReturn('42');

		$this->urlGenerator->expects(self::atLeastOnce())
			->method('linkToRouteAbsolute')
			->willReturnMap([
				// every file has the show show share url in the opengraph url prop
				['files_sharing.sharecontroller.showShare', ['token' => 'token'], 'shareUrl'],
				// there is no preview or folders so no other link for opengraph
			]);

		$this->config->method('getSystemValue')
			->willReturnMap(
				[
					['max_filesize_animated_gifs_public_sharing', 10, 10],
					['enable_previews', true, true],
					['preview_max_x', 1024, 1024],
					['preview_max_y', 1024, 1024],
				]
			);

		$this->shareManager
			->expects($this->once())
			->method('getShareByToken')
			->with('token')
			->willReturn($share);

		$this->userManager->method('get')->willReturnCallback(function (string $uid) use ($owner, $initiator) {
			if ($uid === 'ownerUID') {
				return $owner;
			}
			if ($uid === 'initiatorUID') {
				return $initiator;
			}
			return null;
		});

		$this->eventDispatcher->method('dispatchTyped')->with(
			$this->callback(function ($event) use ($share) {
				if ($event instanceof BeforeTemplateRenderedEvent) {
					return $event->getShare() === $share;
				} else {
					return true;
				}
			})
		);

		$this->l10n->expects($this->any())
			->method('t')
			->willReturnCallback(function ($text, $parameters) {
				return vsprintf($text, $parameters);
			});

		// Set up initial state
		$initialState = [];
		$this->initialState->expects(self::any())
			->method('provideInitialState')
			->willReturnCallback(function ($key, $value) use (&$initialState): void {
				$initialState[$key] = $value;
			});
		$expectedInitialState = [
			'isPublic' => true,
			'sharingToken' => 'token',
			'sharePermissions' => Constants::PERMISSION_CREATE,
			'filename' => $filename,
			'view' => 'public-file-drop',
			'disclaimer' => 'My disclaimer text',
			'owner' => 'ownerUID',
			'ownerDisplayName' => 'ownerDisplay',
			'isFileRequest' => false,
			'note' => 'The note',
			'label' => 'A label',
			'templates' => [],
		];

		$response = $this->shareController->showShare();

		$this->assertEquals($expectedInitialState, $initialState);

		$csp = new ContentSecurityPolicy();
		$csp->addAllowedFrameDomain('\'self\'');
		$expectedResponse = new PublicTemplateResponse('files', 'index');
		$expectedResponse->setParams(['pageTitle' => 'A label']);
		$expectedResponse->setContentSecurityPolicy($csp);
		$expectedResponse->setHeaderTitle('A label');
		$expectedResponse->setHeaderDetails('shared by ownerDisplay');
		$expectedResponse->setHeaderActions([
			new LinkMenuAction($this->l10n->t('Direct link'), 'icon-public', 'shareUrl'),
		]);

		$this->assertEquals($expectedResponse, $response);
	}

	public function testShowShareWithPrivateName(): void {
		$note = 'personal note';
		$filename = 'file1.txt';

		$this->shareController->setToken('token');

		$owner = $this->createMock(IUser::class);
		$owner->method('getDisplayName')->willReturn('ownerDisplay');
		$owner->method('getUID')->willReturn('ownerUID');
		$owner->method('isEnabled')->willReturn(true);

		$initiator = $this->createMock(IUser::class);
		$initiator->method('getDisplayName')->willReturn('initiatorDisplay');
		$initiator->method('getUID')->willReturn('initiatorUID');
		$initiator->method('isEnabled')->willReturn(true);

		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($filename);
		$file->method('getMimetype')->willReturn('text/plain');
		$file->method('getSize')->willReturn(33);
		$file->method('isReadable')->willReturn(true);
		$file->method('isShareable')->willReturn(true);
		$file->method('getId')->willReturn(111);

		$accountName = $this->createMock(IAccountProperty::class);
		$accountName->method('getScope')
			->willReturn(IAccountManager::SCOPE_LOCAL);
		$account = $this->createMock(IAccount::class);
		$account->method('getProperty')
			->with(IAccountManager::PROPERTY_DISPLAYNAME)
			->willReturn($accountName);
		$this->accountManager->expects($this->once())
			->method('getAccount')
			->with($owner)
			->willReturn($account);

		/** @var IShare */
		$share = Server::get(Manager::class)->newShare();
		$share->setId('42');
		$share->setPassword('password')
			->setShareOwner('ownerUID')
			->setSharedBy('initiatorUID')
			->setNode($file)
			->setNote($note)
			->setToken('token')
			->setPermissions(Constants::PERMISSION_ALL & ~Constants::PERMISSION_SHARE)
			->setTarget("/$filename");

		$this->session->method('exists')->with('public_link_authenticated')->willReturn(true);
		$this->session->method('get')->with('public_link_authenticated')->willReturn('42');

		$this->urlGenerator->expects(self::atLeast(2))
			->method('linkToRouteAbsolute')
			->willReturnMap([
				// every file has the show show share url in the opengraph url prop
				['files_sharing.sharecontroller.showShare', ['token' => 'token'], 'shareUrl'],
				// this share is not an image to the default preview is used
				['files_sharing.PublicPreview.getPreview', ['x' => 256, 'y' => 256, 'file' => $share->getTarget(), 'token' => 'token'], 'previewUrl'],
			]);

		$this->urlGenerator->expects($this->once())
			->method('getAbsoluteURL')
			->willReturnMap([
				['/public.php/dav/files/token/?accept=zip', 'downloadUrl'],
			]);

		$this->previewManager->method('isMimeSupported')->with('text/plain')->willReturn(true);

		$this->config->method('getSystemValue')
			->willReturnMap(
				[
					['max_filesize_animated_gifs_public_sharing', 10, 10],
					['enable_previews', true, true],
					['preview_max_x', 1024, 1024],
					['preview_max_y', 1024, 1024],
				]
			);
		$shareTmpl['maxSizeAnimateGif'] = $this->config->getSystemValue('max_filesize_animated_gifs_public_sharing', 10);
		$shareTmpl['previewEnabled'] = $this->config->getSystemValue('enable_previews', true);

		$this->shareManager
			->expects($this->once())
			->method('getShareByToken')
			->with('token')
			->willReturn($share);

		$this->userManager->method('get')->willReturnCallback(function (string $uid) use ($owner, $initiator) {
			if ($uid === 'ownerUID') {
				return $owner;
			}
			if ($uid === 'initiatorUID') {
				return $initiator;
			}
			return null;
		});

		$this->eventDispatcher->method('dispatchTyped')->with(
			$this->callback(function ($event) use ($share) {
				if ($event instanceof BeforeTemplateRenderedEvent) {
					return $event->getShare() === $share;
				} else {
					return true;
				}
			})
		);

		$this->l10n->expects($this->any())
			->method('t')
			->willReturnCallback(function ($text, $parameters) {
				return vsprintf($text, $parameters);
			});

		$this->defaults->expects(self::any())
			->method('getProductName')
			->willReturn('Nextcloud');

		$response = $this->shareController->showShare();

		$csp = new ContentSecurityPolicy();
		$csp->addAllowedFrameDomain('\'self\'');
		$expectedResponse = new PublicTemplateResponse('files', 'index');
		$expectedResponse->setParams(['pageTitle' => $filename]);
		$expectedResponse->setContentSecurityPolicy($csp);
		$expectedResponse->setHeaderTitle($filename);
		$expectedResponse->setHeaderDetails('');
		$expectedResponse->setHeaderActions([
			new SimpleMenuAction('download', $this->l10n->t('Download'), 'icon-download', 'downloadUrl', 0, '33'),
			new ExternalShareMenuAction($this->l10n->t('Add to your Nextcloud'), 'icon-external', 'owner', 'ownerDisplay', $filename),
			new LinkMenuAction($this->l10n->t('Direct link'), 'icon-public', 'downloadUrl'),
		]);

		$this->assertEquals($expectedResponse, $response);
	}

	public function testShowShareInvalid(): void {
		$this->expectException(NotFoundException::class);

		$filename = 'file1.txt';
		$this->shareController->setToken('token');

		$owner = $this->getMockBuilder(IUser::class)->getMock();
		$owner->method('getDisplayName')->willReturn('ownerDisplay');
		$owner->method('getUID')->willReturn('ownerUID');

		$file = $this->getMockBuilder(File::class)->getMock();
		$file->method('getName')->willReturn($filename);
		$file->method('getMimetype')->willReturn('text/plain');
		$file->method('getSize')->willReturn(33);
		$file->method('isShareable')->willReturn(false);
		$file->method('isReadable')->willReturn(true);

		$share = Server::get(\OCP\Share\IManager::class)->newShare();
		$share->setId('42');
		$share->setPassword('password')
			->setShareOwner('ownerUID')
			->setNode($file)
			->setTarget("/$filename");

		$this->session->method('exists')->with('public_link_authenticated')->willReturn(true);
		$this->session->method('get')->with('public_link_authenticated')->willReturn('42');

		$this->previewManager->method('isMimeSupported')->with('text/plain')->willReturn(true);

		$this->config->method('getSystemValue')
			->willReturnMap(
				[
					['max_filesize_animated_gifs_public_sharing', 10, 10],
					['enable_previews', true, true],
				]
			);
		$shareTmpl['maxSizeAnimateGif'] = $this->config->getSystemValue('max_filesize_animated_gifs_public_sharing', 10);
		$shareTmpl['previewEnabled'] = $this->config->getSystemValue('enable_previews', true);

		$this->shareManager
			->expects($this->once())
			->method('getShareByToken')
			->with('token')
			->willReturn($share);

		$this->userManager->method('get')
			->with('ownerUID')
			->willReturn($owner);

		$this->shareController->showShare();
	}

	public function testDownloadShareWithCreateOnlyShare(): void {
		$share = $this->getMockBuilder(IShare::class)->getMock();
		$share->method('getPassword')->willReturn('password');
		$share->method('isPasswordProtected')->willReturn(true);
		$share
			->expects($this->once())
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_CREATE);

		$this->shareManager
			->expects($this->once())
			->method('getShareByToken')
			->with('validtoken')
			->willReturn($share);

		// Test with a password protected share and no authentication
		$response = $this->shareController->downloadShare('validtoken');
		$expectedResponse = new DataResponse('Share has no read permission', Http::STATUS_FORBIDDEN);
		$this->assertEquals($expectedResponse, $response);
	}

	public function testDownloadShareWithoutDownloadPermission(): void {
		$attributes = $this->createMock(IAttributes::class);
		$attributes->expects(self::once())
			->method('getAttribute')
			->with('permissions', 'download')
			->willReturn(false);

		$share = $this->createMock(IShare::class);
		$share->method('getPassword')->willReturn('password');
		$share->method('isPasswordProtected')->willReturn(true);
		$share->expects(self::once())
			->method('getPermissions')
			->willReturn(Constants::PERMISSION_READ);
		$share->expects(self::once())
			->method('getAttributes')
			->willReturn($attributes);

		$this->shareManager
			->expects(self::once())
			->method('getShareByToken')
			->with('validtoken')
			->willReturn($share);

		// Test with a password protected share and no authentication
		$response = $this->shareController->downloadShare('validtoken');
		$expectedResponse = new DataResponse('Share has no download permission', Http::STATUS_FORBIDDEN);
		$this->assertEquals($expectedResponse, $response);
	}

	public static function dataDownloadShareRedirectEncodesPath(): array {
		return [
			'plain folder' => ['folder', null, 'folder', '/public.php/dav/files/validtoken/folder?accept=zip'],
			'hash in folder' => ['a#b', null, 'a#b', '/public.php/dav/files/validtoken/a%23b?accept=zip'],
			'nested special chars' => ['sub dir/50% ?x', null, 'sub dir/50% ?x', '/public.php/dav/files/validtoken/sub%20dir/50%25%20%3Fx?accept=zip'],
			'legacy file name' => ['', 'notes #1.txt', 'notes #1.txt', '/public.php/dav/files/validtoken/notes%20%231.txt'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataDownloadShareRedirectEncodesPath')]
	public function testDownloadShareRedirectEncodesPath(string $path, ?string $files, string $relativePath, string $expectedUrl): void {
		$target = $files === null ? $this->createMock(Folder::class) : $this->createMock(File::class);
		$target->method('getPath')->willReturn('/owner/files/shared/' . $relativePath);

		$shareNode = $this->createMock(Folder::class);
		$shareNode->method('isReadable')->willReturn(true);
		$shareNode->method('isShareable')->willReturn(true);
		$shareNode->method('getPath')->willReturn('/owner/files/shared');
		$shareNode->method('get')
			->with($files ?? $path)
			->willReturn($target);

		$share = $this->createMock(IShare::class);
		$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ);
		$share->method('getNode')->willReturn($shareNode);

		$this->shareManager
			->method('getShareByToken')
			->with('validtoken')
			->willReturn($share);

		$this->urlGenerator->expects(self::once())
			->method('getAbsoluteURL')
			->with($expectedUrl)
			->willReturn('https://cloud.example.com' . $expectedUrl);

		$response = $this->shareController->downloadShare('validtoken', $files, $path);
		$this->assertInstanceOf(RedirectResponse::class, $response);
		$this->assertSame('https://cloud.example.com' . $expectedUrl, $response->getRedirectURL());
	}

	public function testDisabledOwner(): void {
		$this->shareController->setToken('token');

		$owner = $this->getMockBuilder(IUser::class)->getMock();
		$owner->method('isEnabled')->willReturn(false);

		$initiator = $this->createMock(IUser::class);
		$initiator->method('isEnabled')->willReturn(false);

		/* @var MockObject|Folder $folder */
		$folder = $this->createMock(Folder::class);

		$share = Server::get(\OCP\Share\IManager::class)->newShare();
		$share->setId('42');
		$share->setPermissions(Constants::PERMISSION_CREATE)
			->setShareOwner('ownerUID')
			->setSharedBy('initiatorUID')
			->setNode($folder)
			->setTarget('/share');

		$this->shareManager
			->expects($this->once())
			->method('getShareByToken')
			->with('token')
			->willReturn($share);

		$this->userManager->method('get')->willReturnCallback(function (string $uid) use ($owner, $initiator) {
			if ($uid === 'ownerUID') {
				return $owner;
			}
			if ($uid === 'initiatorUID') {
				return $initiator;
			}
			return null;
		});

		$this->expectException(NotFoundException::class);

		$this->shareController->showShare();
	}

	public function testDisabledInitiator(): void {
		$this->shareController->setToken('token');

		$owner = $this->getMockBuilder(IUser::class)->getMock();
		$owner->method('isEnabled')->willReturn(false);

		$initiator = $this->createMock(IUser::class);
		$initiator->method('isEnabled')->willReturn(true);

		/* @var MockObject|Folder $folder */
		$folder = $this->createMock(Folder::class);

		$share = Server::get(\OCP\Share\IManager::class)->newShare();
		$share->setId('42');
		$share->setPermissions(Constants::PERMISSION_CREATE)
			->setShareOwner('ownerUID')
			->setSharedBy('initiatorUID')
			->setNode($folder)
			->setTarget('/share');

		$this->shareManager
			->expects($this->once())
			->method('getShareByToken')
			->with('token')
			->willReturn($share);

		$this->userManager->method('get')->willReturnCallback(function (string $uid) use ($owner, $initiator) {
			if ($uid === 'ownerUID') {
				return $owner;
			}
			if ($uid === 'initiatorUID') {
				return $initiator;
			}
			return null;
		});

		$this->expectException(NotFoundException::class);

		$this->shareController->showShare();
	}
}
