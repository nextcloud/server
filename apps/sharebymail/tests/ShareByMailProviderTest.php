<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ShareByMail\Tests;

use DateTime;
use OC\Mail\Message;
use OC\Share20\Share;
use OCA\ShareByMail\Settings\SettingsManager;
use OCA\ShareByMail\ShareByMailProvider;
use OCP\Activity\IManager as IActivityManager;
use OCP\Constants;
use OCP\Defaults;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\HintException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\EMailDetails;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Mail\Provider\Exception\SendException;
use OCP\Mail\Provider\IManager as IMailManager;
use OCP\Mail\Provider\IMessage as IProviderMessage;
use OCP\Mail\Provider\IMessageSend;
use OCP\Mail\Provider\IService;
use OCP\Mail\Provider\Message as ProviderMessage;
use OCP\Security\Events\GenerateSecurePasswordEvent;
use OCP\Security\IHasher;
use OCP\Security\ISecureRandom;
use OCP\Security\PasswordContext;
use OCP\Server;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IAttributes;
use OCP\Share\IManager;
use OCP\Share\IShare;
use OCP\Util;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;
use Test\Traits\EmailValidatorTrait;

/**
 * Class ShareByMailProviderTest
 *
 * @package OCA\ShareByMail\Tests
 */
#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class ShareByMailProviderTest extends TestCase {
	use EmailValidatorTrait;

	private IDBConnection $connection;

	private IL10N&MockObject $l;
	private IShare&MockObject $share;
	private IAppConfig&MockObject $appConfig;
	private IConfig&MockObject $config;
	private IMailer&MockObject $mailer;
	private IMailManager&MockObject $mailManager;
	private Defaults&MockObject $defaults;
	private IManager&MockObject $shareManager;
	private LoggerInterface&MockObject $logger;
	private IRootFolder&MockObject $rootFolder;
	private IUserManager&MockObject $userManager;
	private ISecureRandom&MockObject $secureRandom;
	private IURLGenerator&MockObject $urlGenerator;
	private SettingsManager&MockObject $settingsManager;
	private IActivityManager&MockObject $activityManager;
	private IEventDispatcher&MockObject $eventDispatcher;

	protected function setUp(): void {
		parent::setUp();

		$this->connection = Server::get(IDBConnection::class);

		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')
			->willReturnCallback(function ($text, $parameters = []) {
				return vsprintf($text, $parameters);
			});
		$this->l->method('getLanguageCode')->willReturn('de');
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->config = $this->createMock(IConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->rootFolder = $this->createMock('OCP\Files\IRootFolder');
		$this->userManager = $this->createMock(IUserManager::class);
		$this->secureRandom = $this->createMock('\OCP\Security\ISecureRandom');
		$this->mailer = $this->createMock('\OCP\Mail\IMailer');
		$this->mailManager = $this->createMock(IMailManager::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->share = $this->createMock(IShare::class);
		$this->activityManager = $this->createMock('OCP\Activity\IManager');
		$this->settingsManager = $this->createMock(SettingsManager::class);
		$this->defaults = $this->createMock(Defaults::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->shareManager = $this->createMock(IManager::class);

		$this->userManager->expects($this->any())->method('userExists')->willReturn(true);
		$this->config->expects($this->any())->method('getAppValue')->with('core', 'enforce_strict_email_check')->willReturn('yes');
	}

	/**
	 * get instance of Mocked ShareByMailProvider
	 *
	 * @param array $mockedMethods internal methods which should be mocked
	 * @return \PHPUnit\Framework\MockObject\MockObject | ShareByMailProvider
	 */
	private function getInstance(array $mockedMethods = []) {
		if (!empty($mockedMethods)) {
			return $this->getMockBuilder(ShareByMailProvider::class)
				->setConstructorArgs([
					$this->appConfig,
					$this->config,
					$this->connection,
					$this->secureRandom,
					$this->userManager,
					$this->rootFolder,
					$this->l,
					$this->logger,
					$this->mailer,
					$this->mailManager,
					$this->urlGenerator,
					$this->activityManager,
					$this->settingsManager,
					$this->defaults,
					Server::get(IHasher::class),
					$this->eventDispatcher,
					$this->shareManager,
					$this->getEmailValidatorWithStrictEmailCheck(),
				])
				->onlyMethods($mockedMethods)
				->getMock();
		}

		return new ShareByMailProvider(
			$this->appConfig,
			$this->config,
			$this->connection,
			$this->secureRandom,
			$this->userManager,
			$this->rootFolder,
			$this->l,
			$this->logger,
			$this->mailer,
			$this->mailManager,
			$this->urlGenerator,
			$this->activityManager,
			$this->settingsManager,
			$this->defaults,
			Server::get(IHasher::class),
			$this->eventDispatcher,
			$this->shareManager,
			$this->getEmailValidatorWithStrictEmailCheck(),
		);
	}

	protected function tearDown(): void {
		$this->connection
			->getQueryBuilder()
			->delete('share')
			->executeStatement();

		parent::tearDown();
	}

	public function testCreate(): void {
		$expectedShare = $this->createMock(IShare::class);

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedWith')->willReturn('user1');

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('filename');

		$instance = $this->getInstance(['getSharedWith', 'createMailShare', 'getRawShare', 'createShareObject', 'createShareActivity', 'sendEmail', 'sendPassword']);

		$instance->expects($this->once())->method('getSharedWith')->willReturn([]);
		$instance->expects($this->once())->method('createMailShare')->with($share)->willReturn('42');
		$instance->expects($this->once())->method('createShareActivity')->with($share);
		$instance->expects($this->once())->method('getRawShare')->with('42')->willReturn(['rawShare']);
		$instance->expects($this->once())->method('createShareObject')->with(['rawShare'])->willReturn($expectedShare);
		$share->expects($this->any())->method('getNode')->willReturn($node);

		// As share api link password is not enforced, the password will not be generated.
		$this->shareManager->expects($this->once())->method('shareApiLinkEnforcePassword')->willReturn(false);
		$this->settingsManager->expects($this->never())->method('sendPasswordByMail');

		// Mail notification is triggered by the share manager.
		$instance->expects($this->never())->method('sendEmail');
		$instance->expects($this->never())->method('sendPassword');

		$this->assertSame($expectedShare, $instance->create($share));
	}

	public function testCreateSendPasswordByMailWithoutEnforcedPasswordProtection(): void {
		$expectedShare = $this->createMock(IShare::class);

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('filename');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedWith')->willReturn('receiver@examplelölöl.com');
		$share->expects($this->any())->method('getSendPasswordByTalk')->willReturn(false);
		$share->expects($this->any())->method('getSharedBy')->willReturn('owner');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getToken')->willReturn('token');

		$instance = $this->getInstance(['getSharedWith', 'createMailShare', 'getRawShare', 'createShareObject', 'createShareActivity', 'autoGeneratePassword', 'createPasswordSendActivity', 'sendEmail', 'sendPassword', 'sendPasswordToOwner']);
		$instance->expects($this->once())->method('getSharedWith')->willReturn([]);
		$instance->expects($this->once())->method('createMailShare')->with($share)->willReturn('42');
		$instance->expects($this->once())->method('createShareActivity')->with($share);
		$instance->expects($this->once())->method('getRawShare')->with('42')->willReturn(['rawShare']);
		$instance->expects($this->once())->method('createShareObject')->with(['rawShare'])->willReturn($expectedShare);
		$share->expects($this->any())->method('getNode')->willReturn($node);

		// The autogenerated password should not be mailed.
		$this->shareManager->expects($this->any())->method('shareApiLinkEnforcePassword')->willReturn(false);
		$this->settingsManager->expects($this->any())->method('sendPasswordByMail')->willReturn(true);
		$instance->expects($this->never())->method('autoGeneratePassword');

		// No password is set and no password sent via talk is requested
		$instance->expects($this->once())->method('sendEmail')->with($share, ['receiver@examplelölöl.com']);
		$instance->expects($this->never())->method('sendPassword');
		$instance->expects($this->never())->method('sendPasswordToOwner');

		// The manager sends the mail notification.
		// For the sake of testing simplicity, we will handle it ourselves.
		$this->assertSame($expectedShare, $instance->create($share));
		$instance->sendMailNotification($share);
	}

	public function testCreateSendPasswordByMailWithPasswordAndWithoutEnforcedPasswordProtectionWithPermanentPassword(): void {
		$expectedShare = $this->createMock(IShare::class);

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('filename');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedWith')->willReturn('receiver@example.com');
		$share->expects($this->any())->method('getSendPasswordByTalk')->willReturn(false);
		$share->expects($this->any())->method('getSharedBy')->willReturn('owner');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getToken')->willReturn('token');

		$instance = $this->getInstance(['getSharedWith', 'createMailShare', 'getRawShare', 'createShareObject', 'createShareActivity', 'autoGeneratePassword', 'createPasswordSendActivity', 'sendEmail', 'sendPassword', 'sendPasswordToOwner']);

		$instance->expects($this->once())->method('getSharedWith')->willReturn([]);
		$instance->expects($this->once())->method('createMailShare')->with($share)->willReturn('42');
		$instance->expects($this->once())->method('createShareActivity')->with($share);
		$instance->expects($this->once())->method('getRawShare')->with('42')->willReturn(['rawShare', 'password' => 'password']);
		$instance->expects($this->once())->method('createShareObject')->with(['rawShare', 'password' => 'password'])->willReturn($expectedShare);
		$share->expects($this->any())->method('getNode')->willReturn($node);

		$share->expects($this->any())->method('getPassword')->willReturn('password');
		$share->expects($this->never())->method('setPassword');
		$share->expects($this->never())->method('setPasswordHash');

		// The given password (but not the autogenerated password) should not be
		// mailed to the receiver of the share because permanent passwords are not enforced.
		$this->shareManager->expects($this->any())->method('shareApiLinkEnforcePassword')->willReturn(false);
		$this->settingsManager->expects($this->once())->method('sendPasswordByMail')->willReturn(true);
		$instance->expects($this->never())->method('autoGeneratePassword');

		// A password is set but no password sent via talk has been requested
		$instance->expects($this->once())->method('sendEmail')->with($share, ['receiver@example.com']);
		$instance->expects($this->once())->method('sendPassword')->with($share, 'password')->willReturn(true);
		$instance->expects($this->never())->method('sendPasswordToOwner');

		$this->assertSame($expectedShare, $instance->create($share));
		$instance->sendMailNotification($share);
	}

	public function testCreateSendPasswordByMailWithPasswordAndWithoutEnforcedPasswordProtectionWithoutPermanentPassword(): void {
		$expectedShare = $this->createMock(IShare::class);

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('filename');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedWith')->willReturn('receiver@example.com');
		$share->expects($this->any())->method('getSendPasswordByTalk')->willReturn(false);
		$share->expects($this->any())->method('getSharedBy')->willReturn('owner');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getToken')->willReturn('token');

		$instance = $this->getInstance([
			'getSharedWith', 'createMailShare', 'getRawShare', 'createShareObject',
			'createShareActivity', 'autoGeneratePassword', 'createPasswordSendActivity',
			'sendEmail', 'sendPassword', 'sendPasswordToOwner',
		]);

		$instance->expects($this->once())->method('getSharedWith')->willReturn([]);
		$instance->expects($this->once())->method('createMailShare')->with($share)->willReturn('42');
		$instance->expects($this->once())->method('createShareActivity')->with($share);
		$instance->expects($this->once())->method('getRawShare')->with('42')->willReturn(['rawShare', 'password' => 'password']);
		$instance->expects($this->once())->method('createShareObject')->with(['rawShare', 'password' => 'password'])->willReturn($expectedShare);
		$share->expects($this->any())->method('getNode')->willReturn($node);

		$share->expects($this->any())->method('getPassword')->willReturn('password');
		$share->expects($this->never())->method('setPassword');
		$share->expects($this->never())->method('setPasswordHash');

		// No password is generated, so no emails need to be sent
		// aside from the main email notification.
		$this->shareManager->expects($this->any())->method('shareApiLinkEnforcePassword')->willReturn(false);
		$instance->expects($this->never())->method('autoGeneratePassword');

		$this->settingsManager->expects($this->once())->method('sendPasswordByMail')->willReturn(true);

		// No password has been set and no password sent via talk has been requested,
		// but password has been enforced for the whole instance and will be generated.
		$instance->expects($this->once())->method('sendEmail')->with($share, ['receiver@example.com']);
		$instance->expects($this->once())->method('sendPassword')->with($share, 'password')->willReturn(true);
		$instance->expects($this->never())->method('sendPasswordToOwner');

		$this->assertSame($expectedShare, $instance->create($share));
		$instance->sendMailNotification($share);
	}

	public function testCreateSendPasswordToOwnerWhenSendPasswordByMailIsDisabled(): void {
		$expectedShare = $this->createMock(IShare::class);
		$node = $this->getMockBuilder(File::class)->getMock();
		$node->method('getName')->willReturn('filename');

		$share = $this->getMockBuilder(IShare::class)->getMock();
		$share->method('getSharedWith')->willReturn('receiver@example.com');
		$share->method('getSendPasswordByTalk')->willReturn(false);
		$share->method('getSharedBy')->willReturn('owner');
		$share->method('getNode')->willReturn($node);
		$share->method('getId')->willReturn('42');
		$share->method('getNote')->willReturn('');
		$share->method('getToken')->willReturn('token');
		$share->method('getPassword')->willReturn('password');

		$this->mailer->method('validateMailAddress')->willReturn(true);
		$share->expects($this->never())->method('setPassword');
		$share->expects($this->never())->method('setPasswordHash');

		$instance = $this->getInstance([
			'getSharedWith', 'createMailShare', 'getRawShare', 'createShareObject',
			'createShareActivity', 'autoGeneratePassword', 'createPasswordSendActivity',
			'sendEmail', 'sendPassword', 'sendPasswordToOwner',
		]);

		$instance->expects($this->once())->method('getSharedWith')->willReturn([]);
		$instance->expects($this->once())->method('createMailShare')->with($share)->willReturn('42');
		$instance->expects($this->once())->method('createShareActivity')->with($share);
		$instance->expects($this->once())->method('getRawShare')->with(42)->willReturn(['rawShare', 'password' => 'password']);
		$instance->expects($this->once())->method('createShareObject')->with(['rawShare', 'password' => 'password'])->willReturn($expectedShare);

		$this->shareManager->method('shareApiLinkEnforcePassword')->willReturn(false);
		$this->settingsManager->expects($this->once())->method('sendPasswordByMail')->willReturn(false);

		$instance->expects($this->once())->method('sendPasswordToOwner')->with($share, 'password');
		$instance->expects($this->once())->method('sendEmail')->with($share, ['receiver@example.com']);
		$instance->expects($this->never())->method('sendPassword');

		$this->assertSame($expectedShare, $instance->create($share));
		$instance->sendMailNotification($share);
	}

	public function testCreateSendPasswordByMailWithEnforcedPasswordProtectionWithPermanentPassword(): void {
		$expectedShare = $this->createMock(IShare::class);

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('filename');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedWith')->willReturn('receiver@example.com');
		$share->expects($this->any())->method('getSendPasswordByTalk')->willReturn(false);
		$share->expects($this->any())->method('getSharedBy')->willReturn('owner');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getToken')->willReturn('token');

		$this->urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', ['token' => 'token'])
			->willReturn('https://example.com/file.txt');

		$this->secureRandom->expects($this->once())
			->method('generate')
			->with(8, ISecureRandom::CHAR_HUMAN_READABLE)
			->willReturn('autogeneratedPassword');
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with(new GenerateSecurePasswordEvent(PasswordContext::SHARING));

		$instance = $this->getInstance(['getSharedWith', 'createMailShare', 'getRawShare', 'createShareObject', 'createShareActivity', 'createPasswordSendActivity', 'sendPasswordToOwner']);

		$instance->expects($this->once())->method('getSharedWith')->willReturn([]);
		$instance->expects($this->once())->method('createMailShare')->with($share)->willReturn('42');
		$instance->expects($this->once())->method('createShareActivity')->with($share);
		$instance->expects($this->once())->method('getRawShare')->with('42')->willReturn(['rawShare', 'password' => 'autogeneratedPassword']);
		$instance->expects($this->once())->method('createShareObject')->with(['rawShare', 'password' => 'autogeneratedPassword'])->willReturn($expectedShare);

		// Initially not set, but will be set by the autoGeneratePassword method.
		$share->expects($this->exactly(4))->method('getPassword')->willReturnOnConsecutiveCalls(null, 'autogeneratedPassword', 'autogeneratedPassword', 'autogeneratedPassword');
		$share->expects($this->never())->method('setPassword');
		$share->expects($this->once())->method('setPasswordHash')->with($this->callback(fn (string $hash): bool => Server::get(IHasher::class)->verify('autogeneratedPassword', $hash)));

		// The autogenerated password should be mailed to the receiver of the share because permanent passwords are enforced.
		$this->shareManager->expects($this->any())->method('shareApiLinkEnforcePassword')->willReturn(true);
		$this->config->expects($this->any())->method('getSystemValue')->with('sharing.enable_mail_link_password_expiration')->willReturn(false);
		$this->settingsManager->expects($this->any())->method('sendPasswordByMail')->willReturn(true);

		$message = $this->createMock(IMessage::class);
		$message->expects($this->exactly(2))->method('setTo')->with(['receiver@example.com']);
		$this->mailer->expects($this->exactly(2))->method('createMessage')->willReturn($message);
		$calls = [
			[
				'sharebymail.RecipientNotification',
				[
					'filename' => 'filename',
					'link' => 'https://example.com/file.txt',
					'initiator' => 'owner',
					'expiration' => null,
					'shareWith' => 'receiver@example.com',
					'note' => '',
				],
			],
			[
				'sharebymail.RecipientPasswordNotification',
				[
					'filename' => 'filename',
					'password' => 'autogeneratedPassword',
					'initiator' => 'owner',
					'initiatorEmail' => null,
					'shareWith' => 'receiver@example.com',
				],
			],
		];
		$this->mailer->expects($this->exactly(2))
			->method('createEMailTemplate')
			->willReturnCallback(function () use (&$calls) {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
				$template = $this->createMock(IEMailTemplate::class);
				$template->expects($this->once())->method('setLanguage')->with('de');
				return $template;
			});

		// Main email notification is sent as well as the password
		// to the recipient because shareApiLinkEnforcePassword is enabled.
		$this->mailer->expects($this->exactly(2))->method('send');
		$instance->expects($this->never())->method('sendPasswordToOwner');

		$this->assertSame($expectedShare, $instance->create($share));
		$instance->sendMailNotification($share);
	}

	public function testCreateSendPasswordByMailWithPasswordAndWithEnforcedPasswordProtectionWithPermanentPassword(): void {
		$expectedShare = $this->createMock(IShare::class);

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('filename');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedWith')->willReturn('receiver@example.com');
		$share->expects($this->any())->method('getSendPasswordByTalk')->willReturn(false);
		$share->expects($this->any())->method('getSharedBy')->willReturn('owner');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getToken')->willReturn('token');

		$this->urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', ['token' => 'token'])
			->willReturn('https://example.com/file.txt');

		$instance = $this->getInstance(['getSharedWith', 'createMailShare', 'getRawShare', 'createShareObject', 'createShareActivity', 'autoGeneratePassword', 'createPasswordSendActivity', 'sendPasswordToOwner']);

		$instance->expects($this->once())->method('getSharedWith')->willReturn([]);
		$instance->expects($this->once())->method('createMailShare')->with($share)->willReturn('42');
		$instance->expects($this->once())->method('createShareActivity')->with($share);
		$instance->expects($this->once())->method('getRawShare')->with('42')->willReturn(['rawShare', 'password' => 'password']);
		$instance->expects($this->once())->method('createShareObject')->with(['rawShare', 'password' => 'password'])->willReturn($expectedShare);

		$share->expects($this->exactly(4))->method('getPassword')->willReturn('password');
		$share->expects($this->never())->method('setPassword');
		$share->expects($this->never())->method('setPasswordHash');

		// The given password (but not the autogenerated password) should be
		// mailed to the receiver of the share.
		$this->shareManager->expects($this->any())->method('shareApiLinkEnforcePassword')->willReturn(true);
		$this->config->expects($this->any())->method('getSystemValue')->with('sharing.enable_mail_link_password_expiration')->willReturn(false);
		$this->settingsManager->expects($this->any())->method('sendPasswordByMail')->willReturn(true);
		$instance->expects($this->never())->method('autoGeneratePassword');

		$message = $this->createMock(IMessage::class);
		$message->expects($this->exactly(2))->method('setTo')->with(['receiver@example.com']);
		$this->mailer->expects($this->exactly(2))->method('createMessage')->willReturn($message);

		$calls = [
			[
				'sharebymail.RecipientNotification',
				[
					'filename' => 'filename',
					'link' => 'https://example.com/file.txt',
					'initiator' => 'owner',
					'expiration' => null,
					'shareWith' => 'receiver@example.com',
					'note' => '',
				],
			],
			[
				'sharebymail.RecipientPasswordNotification',
				[
					'filename' => 'filename',
					'password' => 'password',
					'initiator' => 'owner',
					'initiatorEmail' => null,
					'shareWith' => 'receiver@example.com',
				],
			],
		];
		$this->mailer->expects($this->exactly(2))
			->method('createEMailTemplate')
			->willReturnCallback(function () use (&$calls) {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
				return $this->createMock(IEMailTemplate::class);
			});

		// Main email notification is sent as well as the password
		// to the recipient because the password is set.
		$this->mailer->expects($this->exactly(2))->method('send');
		$instance->expects($this->never())->method('sendPasswordToOwner');

		$this->assertSame($expectedShare, $instance->create($share));
		$instance->sendMailNotification($share);
	}

	public function testCreateSendPasswordByTalkWithEnforcedPasswordProtectionWithPermanentPassword(): void {
		$expectedShare = $this->createMock(IShare::class);

		// The owner of the share.
		$owner = $this->createMock(IUser::class);
		$this->userManager->expects($this->any())->method('get')->with('owner')->willReturn($owner);
		$owner->expects($this->any())->method('getEMailAddress')->willReturn('owner@example.com');
		$owner->expects($this->any())->method('getDisplayName')->willReturn('owner');

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('filename');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedWith')->willReturn('receiver@example.com');
		$share->expects($this->any())->method('getSendPasswordByTalk')->willReturn(true);
		$share->expects($this->any())->method('getSharedBy')->willReturn('owner');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getToken')->willReturn('token');

		$this->urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', ['token' => 'token'])
			->willReturn('https://example.com/file.txt');

		$instance = $this->getInstance(['getSharedWith', 'createMailShare', 'getRawShare', 'createShareObject', 'createShareActivity', 'autoGeneratePassword', 'createPasswordSendActivity']);

		$instance->expects($this->once())->method('getSharedWith')->willReturn([]);
		$instance->expects($this->once())->method('createMailShare')->with($share)->willReturn('42');
		$instance->expects($this->once())->method('createShareActivity')->with($share);
		$instance->expects($this->once())->method('getRawShare')->with('42')->willReturn(['rawShare', 'password' => 'autogeneratedPassword']);
		$instance->expects($this->once())->method('createShareObject')->with(['rawShare', 'password' => 'autogeneratedPassword'])->willReturn($expectedShare);

		$share->expects($this->exactly(4))->method('getPassword')->willReturnOnConsecutiveCalls(null, 'autogeneratedPassword', 'autogeneratedPassword', 'autogeneratedPassword');
		$share->expects($this->never())->method('setPassword');
		$share->expects($this->once())->method('setPasswordHash')->with($this->callback(fn (string $hash): bool => Server::get(IHasher::class)->verify('autogeneratedPassword', $hash)));

		// The autogenerated password should be mailed to the owner of the share.
		$this->shareManager->expects($this->any())->method('shareApiLinkEnforcePassword')->willReturn(true);
		$this->config->expects($this->any())->method('getSystemValue')->with('sharing.enable_mail_link_password_expiration')->willReturn(false);
		$this->settingsManager->expects($this->any())->method('sendPasswordByMail')->willReturn(true);
		$instance->expects($this->once())->method('autoGeneratePassword')->with($share)->willReturn('autogeneratedPassword');

		$message = $this->createMock(IMessage::class);
		$setToCalls = [
			[['receiver@example.com']],
			[['owner@example.com' => 'owner']],
		];
		$message->expects($this->exactly(2))
			->method('setTo')
			->willReturnCallback(function () use (&$setToCalls, $message) {
				$expected = array_shift($setToCalls);
				$this->assertEquals($expected, func_get_args());
				return $message;
			});
		$this->mailer->expects($this->exactly(2))->method('createMessage')->willReturn($message);

		$calls = [
			[
				'sharebymail.RecipientNotification',
				[
					'filename' => 'filename',
					'link' => 'https://example.com/file.txt',
					'initiator' => 'owner',
					'expiration' => null,
					'shareWith' => 'receiver@example.com',
					'note' => '',
				],
			],
			[
				'sharebymail.OwnerPasswordNotification',
				[
					'filename' => 'filename',
					'password' => 'autogeneratedPassword',
					'initiator' => 'owner',
					'initiatorEmail' => 'owner@example.com',
					'shareWith' => 'receiver@example.com',
				],
			],
		];
		$this->mailer->expects($this->exactly(2))
			->method('createEMailTemplate')
			->willReturnCallback(function () use (&$calls) {
				$expected = array_shift($calls);
				$this->assertEquals($expected, func_get_args());
				$template = $this->createMock(IEMailTemplate::class);
				$template->expects($this->once())->method('setLanguage')->with('de');
				return $template;
			});

		// Main email notification is sent as well as the password to owner
		// because the password is set and SendPasswordByTalk is enabled.
		$this->mailer->expects($this->exactly(2))->method('send');

		$this->assertSame($expectedShare, $instance->create($share));
		$instance->sendMailNotification($share);
	}

	// If attributes is set to multiple emails, use them as BCC
	public function sendNotificationToMultipleEmails() {
		$expectedShare = $this->createMock(IShare::class);

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('filename');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedWith')->willReturn('');
		$share->expects($this->any())->method('getSendPasswordByTalk')->willReturn(false);
		$share->expects($this->any())->method('getSharedBy')->willReturn('owner');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getToken')->willReturn('token');

		$attributes = $this->createMock(IAttributes::class);
		$share->expects($this->any())->method('getAttributes')->willReturn($attributes);
		$attributes->expects($this->any())->method('getAttribute')->with('shareWith', 'emails')->willReturn([
			'receiver1@example.com',
			'receiver2@example.com',
			'receiver3@example.com',
		]);

		$instance = $this->getInstance(['getSharedWith', 'createMailShare', 'getRawShare', 'createShareObject', 'createShareActivity', 'autoGeneratePassword', 'createPasswordSendActivity', 'sendEmail', 'sendPassword', 'sendPasswordToOwner']);

		$instance->expects($this->once())->method('getSharedWith')->willReturn([]);
		$instance->expects($this->once())->method('createMailShare')->with($share)->willReturn('42');
		$instance->expects($this->once())->method('createShareActivity')->with($share);
		$instance->expects($this->once())->method('getRawShare')->with('42')->willReturn(['rawShare', 'password' => 'password']);
		$instance->expects($this->once())->method('createShareObject')->with(['rawShare', 'password' => 'password'])->willReturn($expectedShare);
		$share->expects($this->any())->method('getNode')->willReturn($node);

		$share->expects($this->any())->method('getPassword')->willReturn('password');
		$share->expects($this->never())->method('setPassword');
		$share->expects($this->never())->method('setPasswordHash');

		// The given password (but not the autogenerated password) should not be
		// mailed to the receiver of the share because permanent passwords are not enforced.
		$this->shareManager->expects($this->any())->method('shareApiLinkEnforcePassword')->willReturn(false);
		$this->config->expects($this->once())->method('getSystemValue')->with('sharing.enable_mail_link_password_expiration')->willReturn(false);
		$instance->expects($this->never())->method('autoGeneratePassword');

		// A password is set but no password sent via talk has been requested
		$instance->expects($this->once())->method('sendEmail')
			->with($share, ['receiver1@example.com', 'receiver2@example.com', 'receiver3@example.com']);
		$instance->expects($this->once())->method('sendPassword')->with($share, 'password');
		$instance->expects($this->never())->method('sendPasswordToOwner');

		$message = $this->createMock(IMessage::class);
		$message->expects($this->never())->method('setTo');
		$message->expects($this->exactly(2))->method('setBcc')->with(['receiver1@example.com', 'receiver2@example.com', 'receiver3@example.com']);
		$this->mailer->expects($this->exactly(2))->method('createMessage')->willReturn($message);

		// Main email notification is sent as well as the password
		// to recipients because the password is set.
		$this->mailer->expects($this->exactly(2))->method('send');

		$this->assertSame($expectedShare, $instance->create($share));
		$instance->sendMailNotification($share);
	}

	public function testCreateFailed(): void {
		$this->expectException(\Exception::class);

		$this->share->expects($this->once())->method('getSharedWith')->willReturn('user1');
		$node = $this->createMock('OCP\Files\Node');
		$node->expects($this->any())->method('getName')->willReturn('fileName');
		$this->share->expects($this->any())->method('getNode')->willReturn($node);

		$instance = $this->getInstance(['getSharedWith', 'createMailShare', 'getRawShare', 'createShareObject']);

		$instance->expects($this->once())->method('getSharedWith')->willReturn(['found']);
		$instance->expects($this->never())->method('createMailShare');
		$instance->expects($this->never())->method('getRawShare');
		$instance->expects($this->never())->method('createShareObject');

		$this->assertSame('shareObject',
			$instance->create($this->share)
		);
	}

	private function newMailShare(): Share {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);

		$share = new Share($this->rootFolder, $this->userManager);
		$share->setShareType(IShare::TYPE_EMAIL)
			->setSharedWith('receiver@example.com')
			->setSharedBy('owner')
			->setShareOwner('owner')
			->setPermissions(Constants::PERMISSION_READ)
			->setToken('token')
			->setNode($node);

		return $share;
	}

	public function testCreateStoresGivenPasswordHash(): void {
		$this->shareManager->method('shareApiLinkEnforcePassword')->willReturn(true);

		$instance = $this->getInstance(['createShareActivity', 'autoGeneratePassword']);
		$instance->expects($this->never())->method('autoGeneratePassword');

		$passwordHash = Server::get(IHasher::class)->hash('password');
		$createdShare = $instance->create($this->newMailShare()->setPasswordHash($passwordHash));

		$this->assertSame($passwordHash, $createdShare->getPassword());
		$this->assertTrue($createdShare->isPasswordHashed());
		$this->assertSame($passwordHash, $instance->getShareById($createdShare->getId())->getPassword());
	}

	public function testCreateStoresAutoGeneratedPasswordHashAndMailsClearPassword(): void {
		$this->shareManager->method('shareApiLinkEnforcePassword')->willReturn(true);
		$this->settingsManager->method('sendPasswordByMail')->willReturn(true);
		$this->secureRandom->method('generate')
			->with(8, ISecureRandom::CHAR_HUMAN_READABLE)
			->willReturn('autogeneratedPassword');

		$instance = $this->getInstance(['createShareActivity', 'sendEmail', 'sendPassword']);

		$createdShare = $instance->create($this->newMailShare());

		$this->assertSame('autogeneratedPassword', $createdShare->getPassword());
		$this->assertFalse($createdShare->isPasswordHashed());

		$storedShare = $instance->getShareById($createdShare->getId());
		$this->assertTrue($storedShare->isPasswordHashed());
		$this->assertTrue(Server::get(IHasher::class)->verify('autogeneratedPassword', $storedShare->getPassword()));

		$instance->expects($this->once())->method('sendEmail')->with($createdShare, ['receiver@example.com']);
		$instance->expects($this->once())->method('sendPassword')->with($createdShare, 'autogeneratedPassword', ['receiver@example.com'])->willReturn(true);
		$instance->sendMailNotification($createdShare);
	}

	public function testCreateMailShare(): void {
		$this->share->expects($this->any())->method('getToken')->willReturn('');
		$this->share->expects($this->once())->method('setToken')->with('token');
		$this->share->expects($this->any())->method('getSharedBy')->willReturn('validby@valid.com');
		$this->share->expects($this->any())->method('getSharedWith')->willReturn('validwith@valid.com');
		$this->share->expects($this->any())->method('getNote')->willReturn('Check this!');
		$this->share->expects($this->any())->method('getMailSend')->willReturn(true);

		$node = $this->createMock('OCP\Files\Node');
		$node->expects($this->any())->method('getName')->willReturn('fileName');
		$this->share->expects($this->any())->method('getNode')->willReturn($node);

		$instance = $this->getInstance(['generateToken', 'addShareToDB', 'sendMailNotification']);

		$instance->expects($this->once())->method('generateToken')->willReturn('token');
		$instance->expects($this->once())->method('addShareToDB')->willReturn('42');

		// The manager handle the mail sending
		$instance->expects($this->never())->method('sendMailNotification');

		$this->assertSame('42',
			$this->invokePrivate($instance, 'createMailShare', [$this->share])
		);
	}

	public function testGenerateToken(): void {
		$instance = $this->getInstance();

		$this->secureRandom->expects($this->once())->method('generate')->willReturn('token');

		$this->assertSame('token',
			$this->invokePrivate($instance, 'generateToken')
		);
	}

	public function testAddShareToDB(): void {
		$itemSource = 11;
		$itemType = 'file';
		$shareWith = 'user@server.com';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = 1;
		$token = 'token';
		$password = 'password';
		$sendPasswordByTalk = true;
		$hideDownload = true;
		$label = 'label';
		$expiration = new \DateTime();
		$passwordExpirationTime = new \DateTime();

		$instance = $this->getInstance();
		$id = $this->invokePrivate(
			$instance,
			'addShareToDB',
			[
				$itemSource,
				$itemType,
				$shareWith,
				$sharedBy,
				$uidOwner,
				$permissions,
				$token,
				$password,
				$passwordExpirationTime,
				$sendPasswordByTalk,
				$hideDownload,
				$label,
				$expiration,
				null,
			]
		);

		$qb = $this->connection->getQueryBuilder();
		$qb->select('*')
			->from('share')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));

		$qResult = $qb->executeQuery();
		$result = $qResult->fetchAllAssociative();
		$qResult->closeCursor();

		$this->assertSame(1, count($result));

		$this->assertSame($itemSource, (int)$result[0]['item_source']);
		$this->assertSame($itemType, $result[0]['item_type']);
		$this->assertSame($shareWith, $result[0]['share_with']);
		$this->assertSame($sharedBy, $result[0]['uid_initiator']);
		$this->assertSame($uidOwner, $result[0]['uid_owner']);
		$this->assertSame($permissions, (int)$result[0]['permissions']);
		$this->assertSame($token, $result[0]['token']);
		$this->assertSame($password, $result[0]['password']);
		$this->assertSame($passwordExpirationTime->getTimestamp(), \DateTime::createFromFormat('Y-m-d H:i:s', $result[0]['password_expiration_time'])->getTimestamp());
		$this->assertSame($sendPasswordByTalk, (bool)$result[0]['password_by_talk']);
		$this->assertSame($hideDownload, (bool)$result[0]['hide_download']);
		$this->assertSame($label, $result[0]['label']);
		$this->assertSame($expiration->getTimestamp(), \DateTime::createFromFormat('Y-m-d H:i:s', $result[0]['expiration'])->getTimestamp());
	}

	public function testUpdate(): void {
		$itemSource = 11;
		$itemType = 'file';
		$shareWith = 'user@server.com';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = 1;
		$token = 'token';
		$note = 'personal note';

		$instance = $this->getInstance();

		$id = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token, $note);

		$this->share->expects($this->once())->method('getPermissions')->willReturn($permissions + 1);
		$this->share->expects($this->once())->method('getShareOwner')->willReturn($uidOwner);
		$this->share->expects($this->once())->method('getSharedBy')->willReturn($sharedBy);
		$this->share->expects($this->any())->method('getNote')->willReturn($note);
		$this->share->expects($this->atLeastOnce())->method('getId')->willReturn($id);
		$this->share->expects($this->atLeastOnce())->method('getNodeId')->willReturn($itemSource);
		$this->share->expects($this->once())->method('getSharedWith')->willReturn($shareWith);
		$this->share->expects($this->any())->method('getToken')->willReturn($token);

		$this->assertSame($this->share,
			$instance->update($this->share)
		);

		$qb = $this->connection->getQueryBuilder();
		$qb->select('*')
			->from('share')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));

		$qResult = $qb->executeQuery();
		$result = $qResult->fetchAllAssociative();
		$qResult->closeCursor();

		$this->assertSame(1, count($result));

		$this->assertSame($itemSource, (int)$result[0]['item_source']);
		$this->assertSame($itemType, $result[0]['item_type']);
		$this->assertSame($shareWith, $result[0]['share_with']);
		$this->assertSame($sharedBy, $result[0]['uid_initiator']);
		$this->assertSame($uidOwner, $result[0]['uid_owner']);
		$this->assertSame($permissions + 1, (int)$result[0]['permissions']);
		$this->assertSame($token, $result[0]['token']);
		$this->assertSame($this->share->getToken(), $result[0]['token']);
		$this->assertSame($note, $result[0]['note']);
	}

	public function testUpdateFileRequestToken(): void {
		$itemSource = 11;
		$itemType = 'folder';
		$shareWith = '';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = Constants::PERMISSION_CREATE;
		$token = 'old-file-request-token';
		$newToken = 'new-file-request-token';

		$instance = $this->getInstance();

		$id = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token);

		$attributes = $this->createMock(IAttributes::class);
		$attributes->expects($this->any())->method('toArray')->willReturn([
			[
				'scope' => 'fileRequest',
				'key' => 'enabled',
				'value' => true,
			],
		]);

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getPermissions')->willReturn($permissions);
		$share->expects($this->any())->method('getShareOwner')->willReturn($uidOwner);
		$share->expects($this->any())->method('getSharedBy')->willReturn($sharedBy);
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getId')->willReturn($id);
		$share->expects($this->any())->method('getNodeId')->willReturn($itemSource);
		$share->expects($this->any())->method('getSharedWith')->willReturn($shareWith);
		$share->expects($this->any())->method('getToken')->willReturn($newToken);
		$share->expects($this->any())->method('getAttributes')->willReturn($attributes);

		$this->mailer->expects($this->never())->method('send');

		$this->assertSame($share, $instance->update($share));
		$this->assertSame($newToken, $share->getToken());

		$qb = $this->connection->getQueryBuilder();
		$qb->select('*')
			->from('share')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));

		$qResult = $qb->executeQuery();
		$result = $qResult->fetchAllAssociative();
		$qResult->closeCursor();

		$this->assertSame(1, count($result));
		$this->assertSame($itemSource, (int)$result[0]['item_source']);
		$this->assertSame($itemType, $result[0]['item_type']);
		// Oracle stores empty strings as NULL
		$this->assertSame($shareWith, $result[0]['share_with'] ?? '');
		$this->assertSame($sharedBy, $result[0]['uid_initiator']);
		$this->assertSame($uidOwner, $result[0]['uid_owner']);
		$this->assertSame($permissions, (int)$result[0]['permissions']);
		$this->assertSame($newToken, $result[0]['token']);
		$this->assertSame($share->getToken(), $result[0]['token']);
		$this->assertSame(
			[['fileRequest', 'enabled', true]],
			json_decode($result[0]['attributes'], true)
		);

		$resolved = $instance->getShareByToken($newToken);
		$this->assertSame($id, $resolved->getId());
		$this->assertSame($newToken, $resolved->getToken());
		$this->assertSame($permissions, $resolved->getPermissions());
		$this->assertSame($shareWith, $resolved->getSharedWith());
		$this->assertSame($itemType, $resolved->getNodeType());
		$this->assertTrue($resolved->getAttributes()->getAttribute('fileRequest', 'enabled'));

		$this->expectException(ShareNotFound::class);
		$instance->getShareByToken($token);
	}

	public function testUpdateEmailShareToken(): void {
		$itemSource = 11;
		$itemType = 'file';
		$shareWith = 'user@server.com';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = 1;
		$token = 'old-email-token';
		$newToken = 'new-email-token';
		$note = 'personal note';

		$instance = $this->getInstance();

		$id = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token, $note);

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getPermissions')->willReturn($permissions);
		$share->expects($this->any())->method('getShareOwner')->willReturn($uidOwner);
		$share->expects($this->any())->method('getSharedBy')->willReturn($sharedBy);
		$share->expects($this->any())->method('getNote')->willReturn($note);
		$share->expects($this->any())->method('getId')->willReturn($id);
		$share->expects($this->any())->method('getNodeId')->willReturn($itemSource);
		$share->expects($this->any())->method('getSharedWith')->willReturn($shareWith);
		$share->expects($this->any())->method('getToken')->willReturn($newToken);

		$this->mailer->expects($this->never())->method('send');

		$this->assertSame($share, $instance->update($share));
		$this->assertSame($newToken, $share->getToken());

		$qb = $this->connection->getQueryBuilder();
		$qb->select('*')
			->from('share')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));

		$qResult = $qb->executeQuery();
		$result = $qResult->fetchAllAssociative();
		$qResult->closeCursor();

		$this->assertSame(1, count($result));
		$this->assertSame($itemSource, (int)$result[0]['item_source']);
		$this->assertSame($itemType, $result[0]['item_type']);
		$this->assertSame($shareWith, $result[0]['share_with']);
		$this->assertSame($sharedBy, $result[0]['uid_initiator']);
		$this->assertSame($uidOwner, $result[0]['uid_owner']);
		$this->assertSame($permissions, (int)$result[0]['permissions']);
		$this->assertSame($newToken, $result[0]['token']);
		$this->assertSame($note, $result[0]['note']);
		$this->assertSame($share->getToken(), $result[0]['token']);

		$resolved = $instance->getShareByToken($newToken);
		$this->assertSame($id, $resolved->getId());
		$this->assertSame($newToken, $resolved->getToken());
		$this->assertSame($shareWith, $resolved->getSharedWith());

		$this->expectException(ShareNotFound::class);
		$instance->getShareByToken($token);
	}

	public static function dataUpdateSendPassword(): array {
		$hasher = Server::get(IHasher::class);
		$hash = $hasher->hash('password');
		$hashNew = $hasher->hash('password new');

		return [
			['password', $hash, $hashNew, false, false, true],
			['', $hash, $hashNew, false, false, false],
			[null, $hash, $hashNew, false, false, false],
			['password', $hash, $hash, false, false, false],
			['password', $hash, $hashNew, false, true, false],
			['password', $hash, $hashNew, true, false, true],
			['password', $hash, $hash, true, false, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataUpdateSendPassword')]
	public function testUpdateSendPassword(?string $plainTextPassword, string $originalPassword, string $newPassword, bool $originalSendPasswordByTalk, bool $newSendPasswordByTalk, bool $sendMail): void {
		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('filename');

		$this->settingsManager->method('sendPasswordByMail')->willReturn(true);

		$originalShare = $this->createMock(IShare::class);
		$originalShare->expects($this->any())->method('getSharedWith')->willReturn('receiver@example.com');
		$originalShare->expects($this->any())->method('getNode')->willReturn($node);
		$originalShare->expects($this->any())->method('getId')->willReturn('42');
		$originalShare->expects($this->any())->method('getPassword')->willReturn($originalPassword);
		$originalShare->expects($this->any())->method('getSendPasswordByTalk')->willReturn($originalSendPasswordByTalk);

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedWith')->willReturn('receiver@example.com');
		$share->expects($this->any())->method('getSharedBy')->willReturn('initiator');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('isPasswordHashed')->willReturn(true);
		$share->expects($this->any())->method('getPassword')->willReturn($newPassword);
		$share->expects($this->any())->method('getSendPasswordByTalk')->willReturn($newSendPasswordByTalk);

		if ($sendMail) {
			$this->mailer->expects($this->once())->method('createEMailTemplate')->with('sharebymail.RecipientPasswordNotification', [
				'filename' => 'filename',
				'password' => $plainTextPassword,
				'initiator' => 'initiator',
				'initiatorEmail' => null,
				'shareWith' => 'receiver@example.com',
			]);
			$this->mailer->expects($this->once())->method('send');
		} else {
			$this->mailer->expects($this->never())->method('send');
		}

		$instance = $this->getInstance(['getShareById', 'createPasswordSendActivity']);
		$instance->expects($this->once())->method('getShareById')->willReturn($originalShare);

		$this->assertSame($share,
			$instance->update($share, $plainTextPassword)
		);
	}

	public function testDelete(): void {
		$instance = $this->getInstance(['removeShareFromTable', 'createShareActivity']);
		$this->share->expects($this->once())->method('getId')->willReturn('42');
		$instance->expects($this->once())->method('removeShareFromTable')->with('42');
		$instance->expects($this->once())->method('createShareActivity')->with($this->share, 'unshare');
		$instance->delete($this->share);
	}

	public function testGetShareById(): void {
		$instance = $this->getInstance(['createShareObject']);

		$itemSource = 11;
		$itemType = 'file';
		$shareWith = 'user@server.com';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = 1;
		$token = 'token';

		$this->createDummyShare($itemType, $itemSource, $shareWith, 'user1wrong', 'user2wrong', $permissions, $token);
		$id2 = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token);

		$instance->expects($this->once())->method('createShareObject')
			->willReturnCallback(
				function ($data) use ($uidOwner, $sharedBy, $id2) {
					$this->assertSame($uidOwner, $data['uid_owner']);
					$this->assertSame($sharedBy, $data['uid_initiator']);
					$this->assertSame($id2, (string)$data['id']);
					return $this->share;
				}
			);

		$result = $instance->getShareById($id2);

		$this->assertInstanceOf('OCP\Share\IShare', $result);
	}

	public function testGetShareByIdFailed(): void {
		$this->expectException(ShareNotFound::class);

		$instance = $this->getInstance(['createShareObject']);

		$itemSource = 11;
		$itemType = 'file';
		$shareWith = 'user@server.com';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = 1;
		$token = 'token';

		$id = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token);

		$instance->getShareById($id + 1);
	}

	public function testGetShareByPath(): void {
		$itemSource = 11;
		$itemType = 'file';
		$shareWith = 'user@server.com';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = 1;
		$token = 'token';

		$node = $this->createMock(Node::class);
		$node->expects($this->once())->method('getId')->willReturn($itemSource);

		$instance = $this->getInstance(['createShareObject']);

		$this->createDummyShare($itemType, 111, $shareWith, $sharedBy, $uidOwner, $permissions, $token);
		$id = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token);

		$instance->expects($this->once())->method('createShareObject')
			->willReturnCallback(
				function ($data) use ($uidOwner, $sharedBy, $id) {
					$this->assertSame($uidOwner, $data['uid_owner']);
					$this->assertSame($sharedBy, $data['uid_initiator']);
					$this->assertSame($id, $data['id']);
					return $this->share;
				}
			);

		$result = $instance->getSharesByPath($node);

		$this->assertTrue(is_array($result));
		$this->assertSame(1, count($result));
		$this->assertInstanceOf('OCP\Share\IShare', $result[0]);
	}

	public function testGetShareByToken(): void {
		$itemSource = 11;
		$itemType = 'file';
		$shareWith = 'user@server.com';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = 1;
		$token = 'token';

		$instance = $this->getInstance(['createShareObject']);

		$idMail = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token);
		$idPublic = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token, '', IShare::TYPE_LINK);

		$this->assertTrue($idMail !== $idPublic);

		$instance->expects($this->once())->method('createShareObject')
			->willReturnCallback(
				function ($data) use ($idMail) {
					$this->assertSame($idMail, $data['id']);
					return $this->share;
				}
			);

		$result = $instance->getShareByToken('token');

		$this->assertInstanceOf('OCP\Share\IShare', $result);
	}

	public function testGetShareByTokenFailed(): void {
		$this->expectException(ShareNotFound::class);

		$itemSource = 11;
		$itemType = 'file';
		$shareWith = 'user@server.com';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = 1;
		$token = 'token';

		$instance = $this->getInstance(['createShareObject']);

		$idMail = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token);
		$idPublic = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, 'token2', '', IShare::TYPE_LINK);

		$this->assertTrue($idMail !== $idPublic);

		$this->assertInstanceOf('OCP\Share\IShare',
			$instance->getShareByToken('token2')
		);
	}

	public function testRemoveShareFromTable(): void {
		$itemSource = 11;
		$itemType = 'file';
		$shareWith = 'user@server.com';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = 1;
		$token = 'token';

		$instance = $this->getInstance();

		$id = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token);

		$query = $this->connection->getQueryBuilder();
		$query->select('*')->from('share')
			->where($query->expr()->eq('id', $query->createNamedParameter($id)));

		$result = $query->executeQuery();
		$before = $result->fetchAllAssociative();
		$result->closeCursor();

		$this->assertTrue(is_array($before));
		$this->assertSame(1, count($before));

		$this->invokePrivate($instance, 'removeShareFromTable', [$id]);

		$query = $this->connection->getQueryBuilder();
		$query->select('*')->from('share')
			->where($query->expr()->eq('id', $query->createNamedParameter($id)));

		$result = $query->executeQuery();
		$after = $result->fetchAllAssociative();
		$result->closeCursor();

		$this->assertTrue(is_array($after));
		$this->assertEmpty($after);
	}

	public function testUserDeleted(): void {
		$itemSource = 11;
		$itemType = 'file';
		$shareWith = 'user@server.com';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = 1;
		$token = 'token';

		$this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token);
		$id = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, 'user2Wrong', $permissions, $token);

		$query = $this->connection->getQueryBuilder();
		$query->select('*')->from('share');

		$result = $query->executeQuery();
		$before = $result->fetchAllAssociative();
		$result->closeCursor();

		$this->assertTrue(is_array($before));
		$this->assertSame(2, count($before));

		$instance = $this->getInstance();

		$instance->userDeleted($uidOwner, IShare::TYPE_EMAIL);

		$query = $this->connection->getQueryBuilder();
		$query->select('*')->from('share');

		$result = $query->executeQuery();
		$after = $result->fetchAllAssociative();
		$result->closeCursor();

		$this->assertTrue(is_array($after));
		$this->assertSame(1, count($after));
		$this->assertSame($id, (string)$after[0]['id']);
	}

	public function testGetRawShare(): void {
		$itemSource = 11;
		$itemType = 'file';
		$shareWith = 'user@server.com';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = 1;
		$token = 'token';

		$instance = $this->getInstance();

		$id = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token);

		$result = $this->invokePrivate($instance, 'getRawShare', [$id]);

		$this->assertTrue(is_array($result));
		$this->assertSame($itemSource, (int)$result['item_source']);
		$this->assertSame($itemType, $result['item_type']);
		$this->assertSame($shareWith, $result['share_with']);
		$this->assertSame($sharedBy, $result['uid_initiator']);
		$this->assertSame($uidOwner, $result['uid_owner']);
		$this->assertSame($permissions, (int)$result['permissions']);
		$this->assertSame($token, $result['token']);
	}

	public function testGetRawShareFailed(): void {
		$this->expectException(ShareNotFound::class);

		$itemSource = 11;
		$itemType = 'file';
		$shareWith = 'user@server.com';
		$sharedBy = 'user1';
		$uidOwner = 'user2';
		$permissions = 1;
		$token = 'token';

		$instance = $this->getInstance();

		$id = $this->createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token);

		$this->invokePrivate($instance, 'getRawShare', [(string)((int)$id + 1)]);
	}

	private function createDummyShare($itemType, $itemSource, $shareWith, $sharedBy, $uidOwner, $permissions, $token, $note = '', $shareType = IShare::TYPE_EMAIL): string {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('share')
			->setValue('share_type', $qb->createNamedParameter($shareType))
			->setValue('item_type', $qb->createNamedParameter($itemType))
			->setValue('item_source', $qb->createNamedParameter($itemSource))
			->setValue('file_source', $qb->createNamedParameter($itemSource))
			->setValue('share_with', $qb->createNamedParameter($shareWith))
			->setValue('uid_owner', $qb->createNamedParameter($uidOwner))
			->setValue('uid_initiator', $qb->createNamedParameter($sharedBy))
			->setValue('permissions', $qb->createNamedParameter($permissions))
			->setValue('token', $qb->createNamedParameter($token))
			->setValue('note', $qb->createNamedParameter($note))
			->setValue('stime', $qb->createNamedParameter(time()));

		/*
		 * Added to fix https://github.com/owncloud/core/issues/22215
		 * Can be removed once we get rid of ajax/share.php
		 */
		$qb->setValue('file_target', $qb->createNamedParameter(''));

		$qb->executeStatement();
		return (string)$qb->getLastInsertId();
	}

	public function testGetSharesInFolder(): void {
		$userManager = Server::get(IUserManager::class);
		$rootFolder = Server::get(IRootFolder::class);

		$this->shareManager->expects($this->any())
			->method('newShare')
			->willReturn(new Share($rootFolder, $userManager));

		$provider = $this->getInstance(['sendMailNotification', 'createShareActivity']);

		$u1 = $userManager->createUser('testFed', md5((string)time()));
		$u2 = $userManager->createUser('testFed2', md5((string)time()));

		$folder1 = $rootFolder->getUserFolder($u1->getUID())->newFolder('foo');
		$file1 = $folder1->newFile('bar1');
		$file2 = $folder1->newFile('bar2');

		$share1 = $this->shareManager->newShare();
		$share1->setSharedWith('user@server.com')
			->setSharedBy($u1->getUID())
			->setShareOwner($u1->getUID())
			->setPermissions(Constants::PERMISSION_READ)
			->setNode($file1);
		$provider->create($share1);

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('user@server.com')
			->setSharedBy($u2->getUID())
			->setShareOwner($u1->getUID())
			->setPermissions(Constants::PERMISSION_READ)
			->setNode($file2);
		$provider->create($share2);

		$result = $provider->getSharesInFolder($u1->getUID(), $folder1, false);
		$this->assertCount(1, $result);
		$this->assertCount(1, $result[$file1->getId()]);

		$result = $provider->getSharesInFolder($u1->getUID(), $folder1, true);
		$this->assertCount(2, $result);
		$this->assertCount(1, $result[$file1->getId()]);
		$this->assertCount(1, $result[$file2->getId()]);

		$u1->delete();
		$u2->delete();
	}

	public function testGetAccessList(): void {
		$userManager = Server::get(IUserManager::class);
		$rootFolder = Server::get(IRootFolder::class);

		$this->shareManager->expects($this->any())
			->method('newShare')
			->willReturn(new Share($rootFolder, $userManager));

		$provider = $this->getInstance(['sendMailNotification', 'createShareActivity']);

		$u1 = $userManager->createUser('testFed', md5((string)time()));
		$u2 = $userManager->createUser('testFed2', md5((string)time()));

		$folder = $rootFolder->getUserFolder($u1->getUID())->newFolder('foo');

		$accessList = $provider->getAccessList([$folder], true);
		$this->assertArrayHasKey('public', $accessList);
		$this->assertFalse($accessList['public']);
		$accessList = $provider->getAccessList([$folder], false);
		$this->assertArrayHasKey('public', $accessList);
		$this->assertFalse($accessList['public']);

		$share1 = $this->shareManager->newShare();
		$share1->setSharedWith('user@server.com')
			->setSharedBy($u1->getUID())
			->setShareOwner($u1->getUID())
			->setPermissions(Constants::PERMISSION_READ)
			->setNode($folder);
		$share1 = $provider->create($share1);

		$share2 = $this->shareManager->newShare();
		$share2->setSharedWith('user2@server.com')
			->setSharedBy($u2->getUID())
			->setShareOwner($u1->getUID())
			->setPermissions(Constants::PERMISSION_READ)
			->setNode($folder);
		$share2 = $provider->create($share2);

		$accessList = $provider->getAccessList([$folder], true);
		$this->assertArrayHasKey('public', $accessList);
		$this->assertTrue($accessList['public']);
		$accessList = $provider->getAccessList([$folder], false);
		$this->assertArrayHasKey('public', $accessList);
		$this->assertTrue($accessList['public']);

		$provider->delete($share2);

		$accessList = $provider->getAccessList([$folder], true);
		$this->assertArrayHasKey('public', $accessList);
		$this->assertTrue($accessList['public']);
		$accessList = $provider->getAccessList([$folder], false);
		$this->assertArrayHasKey('public', $accessList);
		$this->assertTrue($accessList['public']);

		$provider->delete($share1);

		$accessList = $provider->getAccessList([$folder], true);
		$this->assertArrayHasKey('public', $accessList);
		$this->assertFalse($accessList['public']);
		$accessList = $provider->getAccessList([$folder], false);
		$this->assertArrayHasKey('public', $accessList);
		$this->assertFalse($accessList['public']);

		$u1->delete();
		$u2->delete();
	}

	public function testSendMailNotificationWithSameUserAndUserEmail(): void {
		$provider = $this->getInstance();
		$user = $this->createMock(IUser::class);
		$this->settingsManager->expects($this->any())->method('replyToInitiator')->willReturn(true);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('OwnerUser')
			->willReturn($user);
		$user
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('Mrs. Owner User');
		$message = $this->createMock(Message::class);
		$this->mailer
			->expects($this->once())
			->method('createMessage')
			->willReturn($message);
		$template = $this->createMock(IEMailTemplate::class);
		$this->mailer
			->expects($this->once())
			->method('createEMailTemplate')
			->willReturn($template);
		$template
			->expects($this->once())
			->method('setLanguage')
			->with('de');
		$template
			->expects($this->once())
			->method('addHeader');
		$template
			->expects($this->once())
			->method('addBodySender')
			->with('Mrs. Owner User', 'owner@example.com');
		$template
			->expects($this->once())
			->method('addHeading')
			->with('Mrs. Owner User shared file.txt with you');
		$template
			->expects($this->once())
			->method('addBodyButton')
			->with(
				'Open shared item',
				'https://example.com/file.txt'
			);
		$message
			->expects($this->once())
			->method('setTo')
			->with(['john@doe.com']);
		$this->defaults
			->expects($this->once())
			->method('getName')
			->willReturn('UnitTestCloud');
		$message
			->expects($this->once())
			->method('setFrom')
			->with([
				Util::getDefaultEmailAddress('UnitTestCloud') => 'Mrs. Owner User via UnitTestCloud'
			]);
		$user
			->expects($this->once())
			->method('getEMailAddress')
			->willReturn('owner@example.com');
		$message
			->expects($this->once())
			->method('setReplyTo')
			->with(['owner@example.com' => 'Mrs. Owner User']);
		$template
			->expects($this->once())
			->method('addFooter')
			->with();
		$template
			->expects($this->once())
			->method('setSubject')
			->with('Mrs. Owner User shared file.txt with you');
		$message
			->expects($this->once())
			->method('useTemplate')
			->with($template);

		$this->mailer
			->expects($this->once())
			->method('send')
			->with($message);

		$this->urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', ['token' => 'token'])
			->willReturn('https://example.com/file.txt');

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('file.txt');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedBy')->willReturn('OwnerUser');
		$share->expects($this->any())->method('getSharedWith')->willReturn('john@doe.com');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getToken')->willReturn('token');

		self::invokePrivate(
			$provider,
			'sendMailNotification',
			[$share]
		);
	}

	public function testSendEmailListsPasswordInDetails(): void {
		$provider = $this->getInstance();
		$this->settingsManager->method('replyToInitiator')->willReturn(false);
		$this->userManager->method('get')->with('OwnerUser')->willReturn(null);
		$this->mailer->method('createMessage')->willReturn($this->createMock(Message::class));
		$this->mailer->method('send')->willReturn([]);
		$this->defaults->method('getName')->willReturn('UnitTestCloud');
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.com/file.txt');

		$template = $this->createMock(IEMailTemplate::class);
		$this->mailer->method('createEMailTemplate')->willReturn($template);
		$template->expects($this->once())
			->method('addBodySender')
			->with('OwnerUser', '');
		$template->expects($this->never())
			->method('addBodyNote');
		$template->expects($this->once())
			->method('addBodyDetails')
			->with($this->callback(function (EMailDetails $details): bool {
				$rows = $details->getRows();
				return $details->getTitle() === 'file.txt'
					&& count($rows) === 1
					&& $rows[0]->getLabel() === 'Password'
					&& $rows[0]->getParts()[0]['text'] === 'Required';
			}));

		$node = $this->createMock(File::class);
		$node->method('getName')->willReturn('file.txt');
		$share = $this->createMock(IShare::class);
		$share->method('getSharedBy')->willReturn('OwnerUser');
		$share->method('getNode')->willReturn($node);
		$share->method('getNote')->willReturn('');
		$share->method('getToken')->willReturn('token');
		$share->method('getPassword')->willReturn('password');

		self::invokePrivate($provider, 'sendEmail', [$share, ['john@doe.com']]);
	}

	public function testSendMailNotificationDoesNotMailPasswordHash(): void {
		$this->settingsManager->method('sendPasswordByMail')->willReturn(true);

		$instance = $this->getInstance(['sendEmail', 'sendPassword', 'sendPasswordToOwner']);
		$share = $this->newMailShare()
			->setId('42')
			->setPasswordHash(Server::get(IHasher::class)->hash('password'));

		$instance->expects($this->once())->method('sendEmail')->with($share, ['receiver@example.com']);
		$instance->expects($this->never())->method('sendPassword');
		$instance->expects($this->never())->method('sendPasswordToOwner');

		$this->assertTrue($instance->sendMailNotification($share));
	}

	public function testSendMailNotificationThrowsWhenNoEmailIsValid(): void {
		$instance = $this->getInstance(['sendEmail', 'sendPassword', 'removeShareFromTable']);
		$share = $this->createMock(IShare::class);
		$share->method('getId')->willReturn('42');
		$share->method('getSharedWith')->willReturn('not-an-email');

		$instance->expects($this->once())->method('removeShareFromTable')->with(42);
		$instance->expects($this->never())->method('sendEmail');
		$instance->expects($this->never())->method('sendPassword');

		try {
			$instance->sendMailNotification($share);
			$this->fail('Expected HintException to be thrown');
		} catch (HintException $e) {
			$this->assertSame(
				'Failed to send share by mail. Could not find a valid email address: not-an-email',
				$e->getMessage(),
			);
			$this->assertSame(
				'Failed to send share by email. Got an invalid email address',
				$e->getHint(),
			);
		}
	}

	public function testSendMailNotificationWithSameUserAndUserEmailAndNote(): void {
		$provider = $this->getInstance();
		$user = $this->createMock(IUser::class);
		$this->settingsManager->expects($this->any())->method('replyToInitiator')->willReturn(true);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('OwnerUser')
			->willReturn($user);
		$user
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('Mrs. Owner User');
		$message = $this->createMock(Message::class);
		$this->mailer
			->expects($this->once())
			->method('createMessage')
			->willReturn($message);
		$template = $this->createMock(IEMailTemplate::class);
		$this->mailer
			->expects($this->once())
			->method('createEMailTemplate')
			->willReturn($template);
		$template
			->expects($this->once())
			->method('addHeader');
		$template
			->expects($this->once())
			->method('addHeading')
			->with('Mrs. Owner User shared file.txt with you');

		$template
			->expects($this->once())
			->method('addBodyNote')
			->with('This is a note to the recipient', 'Note');
		$template
			->expects($this->once())
			->method('addBodyButton')
			->with(
				'Open shared item',
				'https://example.com/file.txt'
			);
		$message
			->expects($this->once())
			->method('setTo')
			->with(['john@doe.com']);
		$this->defaults
			->expects($this->once())
			->method('getName')
			->willReturn('UnitTestCloud');
		$message
			->expects($this->once())
			->method('setFrom')
			->with([
				Util::getDefaultEmailAddress('UnitTestCloud') => 'Mrs. Owner User via UnitTestCloud'
			]);
		$user
			->expects($this->once())
			->method('getEMailAddress')
			->willReturn('owner@example.com');
		$message
			->expects($this->once())
			->method('setReplyTo')
			->with(['owner@example.com' => 'Mrs. Owner User']);
		$template
			->expects($this->once())
			->method('addFooter')
			->with();
		$template
			->expects($this->once())
			->method('setSubject')
			->with('Mrs. Owner User shared file.txt with you');
		$message
			->expects($this->once())
			->method('useTemplate')
			->with($template);

		$this->mailer
			->expects($this->once())
			->method('send')
			->with($message);

		$this->urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', ['token' => 'token'])
			->willReturn('https://example.com/file.txt');

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('file.txt');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedBy')->willReturn('OwnerUser');
		$share->expects($this->any())->method('getSharedWith')->willReturn('john@doe.com');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('This is a note to the recipient');
		$share->expects($this->any())->method('getToken')->willReturn('token');

		self::invokePrivate(
			$provider,
			'sendMailNotification',
			[$share]
		);
	}

	public function testSendMailNotificationWithSameUserAndUserEmailAndExpiration(): void {
		$provider = $this->getInstance();
		$user = $this->createMock(IUser::class);
		$this->settingsManager->expects($this->any())->method('replyToInitiator')->willReturn(true);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('OwnerUser')
			->willReturn($user);
		$user
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('Mrs. Owner User');
		$message = $this->createMock(Message::class);
		$this->mailer
			->expects($this->once())
			->method('createMessage')
			->willReturn($message);
		$template = $this->createMock(IEMailTemplate::class);
		$this->mailer
			->expects($this->once())
			->method('createEMailTemplate')
			->willReturn($template);
		$template
			->expects($this->once())
			->method('addHeader');
		$template
			->expects($this->once())
			->method('addHeading')
			->with('Mrs. Owner User shared file.txt with you');

		$expiration = new DateTime('2001-01-01');
		$this->l->expects($this->once())
			->method('l')
			->with('date', $expiration, ['width' => 'medium'])
			->willReturn('2001-01-01');
		$template
			->expects($this->once())
			->method('addBodyDetails')
			->with($this->callback(function (EMailDetails $details): bool {
				$rows = $details->getRows();
				return $details->getTitle() === 'file.txt'
					&& count($rows) === 1
					&& $rows[0]->getLabel() === 'Valid until'
					&& $rows[0]->getParts()[0]['text'] === '2001-01-01';
			}));

		$template
			->expects($this->once())
			->method('addBodyButton')
			->with(
				'Open shared item',
				'https://example.com/file.txt'
			);
		$message
			->expects($this->once())
			->method('setTo')
			->with(['john@doe.com']);
		$this->defaults
			->expects($this->once())
			->method('getName')
			->willReturn('UnitTestCloud');
		$message
			->expects($this->once())
			->method('setFrom')
			->with([
				Util::getDefaultEmailAddress('UnitTestCloud') => 'Mrs. Owner User via UnitTestCloud'
			]);
		$user
			->expects($this->once())
			->method('getEMailAddress')
			->willReturn('owner@example.com');
		$message
			->expects($this->once())
			->method('setReplyTo')
			->with(['owner@example.com' => 'Mrs. Owner User']);
		$template
			->expects($this->once())
			->method('addFooter')
			->with();
		$template
			->expects($this->once())
			->method('setSubject')
			->with('Mrs. Owner User shared file.txt with you');
		$message
			->expects($this->once())
			->method('useTemplate')
			->with($template);

		$this->mailer
			->expects($this->once())
			->method('send')
			->with($message);

		$this->urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', ['token' => 'token'])
			->willReturn('https://example.com/file.txt');

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('file.txt');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedBy')->willReturn('OwnerUser');
		$share->expects($this->any())->method('getSharedWith')->willReturn('john@doe.com');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getExpirationDate')->willReturn($expiration);
		$share->expects($this->any())->method('getToken')->willReturn('token');

		self::invokePrivate(
			$provider,
			'sendMailNotification',
			[$share]
		);
	}

	public function testSendMailNotificationWithDifferentUserAndNoUserEmail(): void {
		$provider = $this->getInstance();
		$initiatorUser = $this->createMock(IUser::class);
		$this->settingsManager->expects($this->any())->method('replyToInitiator')->willReturn(true);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('InitiatorUser')
			->willReturn($initiatorUser);
		$initiatorUser
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('Mr. Initiator User');
		$message = $this->createMock(Message::class);
		$this->mailer
			->expects($this->once())
			->method('createMessage')
			->willReturn($message);
		$template = $this->createMock(IEMailTemplate::class);
		$this->mailer
			->expects($this->once())
			->method('createEMailTemplate')
			->willReturn($template);
		$template
			->expects($this->once())
			->method('addHeader');
		$template
			->expects($this->once())
			->method('addHeading')
			->with('Mr. Initiator User shared file.txt with you');
		$template
			->expects($this->once())
			->method('addBodyButton')
			->with(
				'Open shared item',
				'https://example.com/file.txt'
			);
		$message
			->expects($this->once())
			->method('setTo')
			->with(['john@doe.com']);
		$this->defaults
			->expects($this->once())
			->method('getName')
			->willReturn('UnitTestCloud');
		$message
			->expects($this->once())
			->method('setFrom')
			->with([
				Util::getDefaultEmailAddress('UnitTestCloud') => 'Mr. Initiator User via UnitTestCloud'
			]);
		$message
			->expects($this->never())
			->method('setReplyTo');
		$template
			->expects($this->once())
			->method('addFooter')
			->with('');
		$template
			->expects($this->once())
			->method('setSubject')
			->with('Mr. Initiator User shared file.txt with you');
		$message
			->expects($this->once())
			->method('useTemplate')
			->with($template);

		$this->mailer
			->expects($this->once())
			->method('send')
			->with($message);

		$this->urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', ['token' => 'token'])
			->willReturn('https://example.com/file.txt');

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('file.txt');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedBy')->willReturn('InitiatorUser');
		$share->expects($this->any())->method('getSharedWith')->willReturn('john@doe.com');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getToken')->willReturn('token');

		self::invokePrivate(
			$provider,
			'sendMailNotification',
			[$share]
		);
	}

	public function testSendMailNotificationWithSameUserAndUserEmailAndReplyToDesactivate(): void {
		$provider = $this->getInstance();
		$user = $this->createMock(IUser::class);
		$this->settingsManager->expects($this->any())->method('replyToInitiator')->willReturn(false);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('OwnerUser')
			->willReturn($user);
		$user
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('Mrs. Owner User');
		$message = $this->createMock(Message::class);
		$this->mailer
			->expects($this->once())
			->method('createMessage')
			->willReturn($message);
		$template = $this->createMock(IEMailTemplate::class);
		$this->mailer
			->expects($this->once())
			->method('createEMailTemplate')
			->willReturn($template);
		$template
			->expects($this->once())
			->method('addHeader');
		$template
			->expects($this->once())
			->method('addBodySender')
			->with('Mrs. Owner User', '');
		$template
			->expects($this->once())
			->method('addHeading')
			->with('Mrs. Owner User shared file.txt with you');
		$template
			->expects($this->once())
			->method('addBodyButton')
			->with(
				'Open shared item',
				'https://example.com/file.txt'
			);
		$message
			->expects($this->once())
			->method('setTo')
			->with(['john@doe.com']);
		$this->defaults
			->expects($this->once())
			->method('getName')
			->willReturn('UnitTestCloud');
		$message
			->expects($this->once())
			->method('setFrom')
			->with([
				Util::getDefaultEmailAddress('UnitTestCloud') => 'UnitTestCloud'
			]);
		// Since replyToInitiator is false, we never get the initiator email address
		$user
			->expects($this->never())
			->method('getEMailAddress');
		$message
			->expects($this->never())
			->method('setReplyTo');
		$template
			->expects($this->once())
			->method('addFooter')
			->with('');
		$template
			->expects($this->once())
			->method('setSubject')
			->with('Mrs. Owner User shared file.txt with you');
		$message
			->expects($this->once())
			->method('useTemplate')
			->with($template);

		$this->mailer
			->expects($this->once())
			->method('send')
			->with($message);

		$this->urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', ['token' => 'token'])
			->willReturn('https://example.com/file.txt');

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('file.txt');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedBy')->willReturn('OwnerUser');
		$share->expects($this->any())->method('getSharedWith')->willReturn('john@doe.com');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getToken')->willReturn('token');

		self::invokePrivate(
			$provider,
			'sendMailNotification',
			[$share]
		);
	}

	public function testSendMailNotificationWithDifferentUserAndNoUserEmailAndReplyToDesactivate(): void {
		$provider = $this->getInstance();
		$initiatorUser = $this->createMock(IUser::class);
		$this->settingsManager->expects($this->any())->method('replyToInitiator')->willReturn(false);
		$this->userManager
			->expects($this->once())
			->method('get')
			->with('InitiatorUser')
			->willReturn($initiatorUser);
		$initiatorUser
			->expects($this->once())
			->method('getDisplayName')
			->willReturn('Mr. Initiator User');
		$message = $this->createMock(Message::class);
		$this->mailer
			->expects($this->once())
			->method('createMessage')
			->willReturn($message);
		$template = $this->createMock(IEMailTemplate::class);
		$this->mailer
			->expects($this->once())
			->method('createEMailTemplate')
			->willReturn($template);
		$template
			->expects($this->once())
			->method('addHeader');
		$template
			->expects($this->once())
			->method('addHeading')
			->with('Mr. Initiator User shared file.txt with you');
		$template
			->expects($this->once())
			->method('addBodyButton')
			->with(
				'Open shared item',
				'https://example.com/file.txt'
			);
		$message
			->expects($this->once())
			->method('setTo')
			->with(['john@doe.com']);
		$this->defaults
			->expects($this->once())
			->method('getName')
			->willReturn('UnitTestCloud');
		$message
			->expects($this->once())
			->method('setFrom')
			->with([
				Util::getDefaultEmailAddress('UnitTestCloud') => 'UnitTestCloud'
			]);
		$message
			->expects($this->never())
			->method('setReplyTo');
		$template
			->expects($this->once())
			->method('addFooter')
			->with('');
		$template
			->expects($this->once())
			->method('setSubject')
			->with('Mr. Initiator User shared file.txt with you');
		$message
			->expects($this->once())
			->method('useTemplate')
			->with($template);

		$this->mailer
			->expects($this->once())
			->method('send')
			->with($message);

		$this->urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', ['token' => 'token'])
			->willReturn('https://example.com/file.txt');

		$node = $this->createMock(File::class);
		$node->expects($this->any())->method('getName')->willReturn('file.txt');

		$share = $this->createMock(IShare::class);
		$share->expects($this->any())->method('getSharedBy')->willReturn('InitiatorUser');
		$share->expects($this->any())->method('getSharedWith')->willReturn('john@doe.com');
		$share->expects($this->any())->method('getNode')->willReturn($node);
		$share->expects($this->any())->method('getId')->willReturn('42');
		$share->expects($this->any())->method('getNote')->willReturn('');
		$share->expects($this->any())->method('getToken')->willReturn('token');

		self::invokePrivate(
			$provider,
			'sendMailNotification',
			[$share]
		);
	}

	public static function dataSendNote(): array {
		return [
			[true, 'sharer@example.com'],
			[false, ''],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataSendNote')]
	public function testSendNote(bool $replyToInitiator, string $senderSubline): void {
		$provider = $this->getInstance();
		$initiatorUser = $this->createMock(IUser::class);
		$initiatorUser->method('getDisplayName')->willReturn('Sharer');
		$initiatorUser->method('getEMailAddress')->willReturn('sharer@example.com');
		$this->userManager->method('get')->with('InitiatorUser')->willReturn($initiatorUser);
		$this->settingsManager->method('replyToInitiator')->willReturn($replyToInitiator);
		$this->defaults->method('getName')->willReturn('UnitTestCloud');
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.com/file.txt');

		$message = $this->createMock(Message::class);
		$this->mailer->method('createMessage')->willReturn($message);
		$template = $this->createMock(IEMailTemplate::class);
		$this->mailer->method('createEMailTemplate')->willReturn($template);
		$this->mailer->expects($this->once())->method('send')->with($message);

		$template->expects($this->once())->method('setLanguage')->with('de');
		$template->expects($this->once())->method('addBodySender')->with('Sharer', $senderSubline);
		$template->expects($this->once())->method('addHeading')->with('Sharer shared file.txt with you', 'Sharer shared file.txt with you');
		$template->expects($this->once())->method('addBodyNote')->with('A note & more', 'Note');
		$template->expects($this->never())->method('addBodyText');
		$template->expects($this->once())->method('addBodyButton')->with('Open shared item', 'https://example.com/file.txt');

		$node = $this->createMock(File::class);
		$node->method('getName')->willReturn('file.txt');
		$share = $this->createMock(IShare::class);
		$share->method('getSharedBy')->willReturn('InitiatorUser');
		$share->method('getSharedWith')->willReturn('john@doe.com');
		$share->method('getNode')->willReturn($node);
		$share->method('getNote')->willReturn('A note & more');
		$share->method('getToken')->willReturn('token');

		self::invokePrivate($provider, 'sendNote', [$share]);
	}

	public function testSendNoteDoesNotEscapeHeading(): void {
		$provider = $this->getInstance();
		$initiatorUser = $this->createMock(IUser::class);
		$initiatorUser->method('getDisplayName')->willReturn('Tom & Jerry\'s');
		$initiatorUser->method('getEMailAddress')->willReturn(null);
		$this->userManager->method('get')->with('InitiatorUser')->willReturn($initiatorUser);
		$this->settingsManager->method('replyToInitiator')->willReturn(false);
		$this->defaults->method('getName')->willReturn('UnitTestCloud');
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturn('https://example.com/file.txt');

		$message = $this->createMock(Message::class);
		$this->mailer->method('createMessage')->willReturn($message);
		$template = $this->createMock(IEMailTemplate::class);
		$this->mailer->method('createEMailTemplate')->willReturn($template);
		$template
			->expects($this->once())
			->method('addHeading')
			->with(
				'Tom & Jerry\'s shared file.txt with you',
				'Tom & Jerry\'s shared file.txt with you'
			);
		$this->mailer->expects($this->once())->method('send')->with($message);

		$node = $this->createMock(File::class);
		$node->method('getName')->willReturn('file.txt');
		$share = $this->createMock(IShare::class);
		$share->method('getSharedBy')->willReturn('InitiatorUser');
		$share->method('getSharedWith')->willReturn('john@doe.com');
		$share->method('getNode')->willReturn($node);
		$share->method('getNote')->willReturn('Some note');
		$share->method('getToken')->willReturn('token');

		self::invokePrivate($provider, 'sendNote', [$share]);
	}

	/**
	 * Set up an initiator with a mail address and the settings deciding which mailer is used
	 */
	private function setUpInitiator(bool $replyToInitiator = true, bool $sendFromInitiator = true, bool $mailProvidersEnabled = true): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('OwnerUser');
		$user->method('getDisplayName')->willReturn('Mrs. Owner User');
		$user->method('getEMailAddress')->willReturn('owner@example.com');
		$this->userManager->method('get')->with('OwnerUser')->willReturn($user);

		$this->settingsManager->method('replyToInitiator')->willReturn($replyToInitiator);
		$this->settingsManager->method('sendFromInitiator')->willReturn($sendFromInitiator);
		$this->appConfig->method('getValueBool')
			->with('core', 'mail_providers_enabled', true)
			->willReturn($mailProvidersEnabled);

		$this->defaults->method('getName')->willReturn('UnitTestCloud');
		$this->urlGenerator->method('linkToRouteAbsolute')
			->with('files_sharing.sharecontroller.showShare', ['token' => 'token'])
			->willReturn('https://example.com/file.txt');
	}

	private function setUpRenderedTemplate(): IEMailTemplate&MockObject {
		$template = $this->createMock(IEMailTemplate::class);
		$template->method('renderSubject')->willReturn('rendered subject');
		$template->method('renderText')->willReturn('rendered text');
		$template->method('renderHtml')->willReturn('<p>rendered html</p>');
		$template->method('addFooter');
		$this->mailer->expects($this->once())->method('createEMailTemplate')->willReturn($template);
		return $template;
	}

	/**
	 * @param list<string> $emails
	 */
	private function createShareForMail(array $emails, string $note = ''): IShare&MockObject {
		$node = $this->createMock(File::class);
		$node->method('getName')->willReturn('file.txt');

		$attributes = $this->createMock(IAttributes::class);
		$attributes->method('getAttribute')->with('shareWith', 'emails')->willReturn($emails);

		$share = $this->createMock(IShare::class);
		$share->method('getId')->willReturn('42');
		$share->method('getSharedBy')->willReturn('OwnerUser');
		$share->method('getSharedWith')->willReturn($emails[0]);
		$share->method('getAttributes')->willReturn($attributes);
		$share->method('getNode')->willReturn($node);
		$share->method('getNote')->willReturn($note);
		$share->method('getToken')->willReturn('token');
		return $share;
	}

	/**
	 * @param list<IProviderMessage> $sentMessages filled with the messages passed to the service
	 */
	private function createMailService(array &$sentMessages): IService&IMessageSend&MockObject {
		$mailService = $this->createMockForIntersectionOfInterfaces([IService::class, IMessageSend::class]);
		$mailService->method('initiateMessage')->willReturnCallback(static fn () => new ProviderMessage());
		$mailService->method('sendMessage')->willReturnCallback(static function (IProviderMessage $message) use (&$sentMessages): void {
			$sentMessages[] = $message;
		});
		return $mailService;
	}

	private function createFailingMailService(SendException $exception): IService&IMessageSend&MockObject {
		$mailService = $this->createMockForIntersectionOfInterfaces([IService::class, IMessageSend::class]);
		$mailService->method('initiateMessage')->willReturnCallback(static fn () => new ProviderMessage());
		$mailService->expects($this->once())->method('sendMessage')->willThrowException($exception);
		return $mailService;
	}

	private function expectServiceLookup(?IService $mailService): void {
		$this->mailManager->expects($this->once())
			->method('findServiceByAddress')
			->with('OwnerUser', 'owner@example.com')
			->willReturn($mailService);
	}

	private function expectSystemMailerUnused(): void {
		$this->mailer->expects($this->never())->method('createMessage');
		$this->mailer->expects($this->never())->method('send');
	}

	private function assertProviderMessage(string $expectedRecipient, IProviderMessage $message): void {
		$this->assertSame('owner@example.com', $message->getFrom()?->getAddress());
		$this->assertSame('Mrs. Owner User', $message->getFrom()->getLabel());
		$this->assertCount(1, $message->getTo());
		$this->assertSame($expectedRecipient, $message->getTo()[0]->getAddress());
		$this->assertSame([], $message->getCc());
		$this->assertSame([], $message->getBcc());
		$this->assertSame('rendered subject', $message->getSubject());
		$this->assertSame('rendered text', $message->getBodyPlain());
		$this->assertSame('<p>rendered html</p>', $message->getBodyHtml());
	}

	public static function dataMailProviderRecipients(): array {
		return [
			'single recipient' => [['john@doe.com']],
			'multiple recipients' => [['john@doe.com', 'jane@doe.com', 'bob@test.com']],
		];
	}

	/**
	 * @param list<string> $emails
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataMailProviderRecipients')]
	public function testSendMailNotificationViaMailProvider(array $emails): void {
		$this->setUpInitiator();
		$template = $this->setUpRenderedTemplate();
		$template->expects($this->once())->method('addBodySender')->with('Mrs. Owner User', 'owner@example.com');
		$sentMessages = [];
		$this->expectServiceLookup($this->createMailService($sentMessages));
		$this->expectSystemMailerUnused();

		$this->getInstance()->sendMailNotification($this->createShareForMail($emails));

		// Every recipient gets a separate message that does not expose the others
		$this->assertCount(count($emails), $sentMessages);
		foreach ($emails as $index => $email) {
			$this->assertProviderMessage($email, $sentMessages[$index]);
		}
	}

	public static function dataMailProviderFailures(): array {
		return [
			'only recipient fails' => [['john@doe.com'], ['john@doe.com']],
			'first of several recipients fails' => [['john@doe.com', 'jane@doe.com', 'bob@test.com'], ['john@doe.com']],
			'all recipients fail' => [['john@doe.com', 'jane@doe.com'], ['john@doe.com', 'jane@doe.com']],
		];
	}

	/**
	 * @param list<string> $emails
	 * @param list<string> $failingEmails
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataMailProviderFailures')]
	public function testSendMailNotificationKeepsShareWhenMailProviderFails(array $emails, array $failingEmails): void {
		$this->setUpInitiator();
		$this->setUpRenderedTemplate();
		$this->expectSystemMailerUnused();

		$attemptedEmails = [];
		$mailService = $this->createMockForIntersectionOfInterfaces([IService::class, IMessageSend::class]);
		$mailService->method('initiateMessage')->willReturnCallback(static fn () => new ProviderMessage());
		$mailService->method('sendMessage')->willReturnCallback(static function (IProviderMessage $message) use (&$attemptedEmails, $failingEmails): void {
			$email = $message->getTo()[0]->getAddress();
			$attemptedEmails[] = $email;
			if (in_array($email, $failingEmails, true)) {
				throw new SendException('SMTP failure');
			}
		});
		$this->expectServiceLookup($mailService);

		$loggedMessages = [];
		$this->logger->method('error')->willReturnCallback(static function (string $message) use (&$loggedMessages): void {
			$loggedMessages[] = $message;
		});
		$instance = $this->getInstance(['removeShareFromTable']);
		$instance->expects($this->never())->method('removeShareFromTable');

		$this->assertTrue($instance->sendMailNotification($this->createShareForMail($emails)));

		$this->assertSame($emails, $attemptedEmails);
		$this->assertCount(count($failingEmails), $loggedMessages);
		foreach ($failingEmails as $index => $email) {
			$this->assertStringContainsString($email, $loggedMessages[$index]);
		}
	}

	public static function dataSystemMailerUsed(): array {
		return [
			'reply to initiator disabled' => [false, true, true, null],
			'send from initiator disabled' => [true, false, true, null],
			'mail providers disabled' => [true, true, false, null],
			'no mail account' => [true, true, true, 'none'],
			'mail account can not send' => [true, true, true, 'incapable'],
		];
	}

	/**
	 * @param ?string $service result of the service lookup, null if there must be no lookup
	 */
	private function setUpSystemMailer(bool $replyToInitiator, bool $sendFromInitiator, bool $mailProvidersEnabled, ?string $service): void {
		$this->setUpInitiator($replyToInitiator, $sendFromInitiator, $mailProvidersEnabled);
		$template = $this->setUpRenderedTemplate();
		if ($service === null) {
			$this->mailManager->expects($this->never())->method('findServiceByAddress');
		} else {
			$this->expectServiceLookup($service === 'incapable' ? $this->createMock(IService::class) : null);
		}

		$message = $this->createMock(Message::class);
		$message->expects($this->once())->method('setTo')->with(['john@doe.com']);
		$message->expects($this->once())->method('setFrom')->with([
			Util::getDefaultEmailAddress('UnitTestCloud') => $replyToInitiator ? 'Mrs. Owner User via UnitTestCloud' : 'UnitTestCloud',
		]);
		if ($replyToInitiator) {
			$message->expects($this->once())->method('setReplyTo')->with(['owner@example.com' => 'Mrs. Owner User']);
		} else {
			$message->expects($this->never())->method('setReplyTo');
		}
		$message->expects($this->once())->method('useTemplate')->with($template);
		$this->mailer->expects($this->once())->method('createMessage')->willReturn($message);
		$this->mailer->expects($this->once())->method('send')->with($message)->willReturn([]);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataSystemMailerUsed')]
	public function testSendMailNotificationViaSystemMailer(bool $replyToInitiator, bool $sendFromInitiator, bool $mailProvidersEnabled, ?string $service): void {
		$this->setUpSystemMailer($replyToInitiator, $sendFromInitiator, $mailProvidersEnabled, $service);

		$this->getInstance()->sendMailNotification($this->createShareForMail(['john@doe.com']));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataSystemMailerUsed')]
	public function testSendNoteViaSystemMailer(bool $replyToInitiator, bool $sendFromInitiator, bool $mailProvidersEnabled, ?string $service): void {
		$this->setUpSystemMailer($replyToInitiator, $sendFromInitiator, $mailProvidersEnabled, $service);

		self::invokePrivate($this->getInstance(), 'sendNote', [$this->createShareForMail(['john@doe.com'], 'A note')]);
	}

	public function testSendNoteViaMailProvider(): void {
		$this->setUpInitiator();
		$template = $this->setUpRenderedTemplate();
		$template->expects($this->once())->method('addBodyNote')->with('A note', 'Note');
		$sentMessages = [];
		$this->expectServiceLookup($this->createMailService($sentMessages));
		$this->expectSystemMailerUnused();

		self::invokePrivate($this->getInstance(), 'sendNote', [$this->createShareForMail(['john@doe.com'], 'A note')]);

		$this->assertCount(1, $sentMessages);
		$this->assertProviderMessage('john@doe.com', $sentMessages[0]);
	}

	public function testSendNoteOnlyLogsWhenMailProviderFails(): void {
		$this->setUpInitiator();
		$this->setUpRenderedTemplate();
		$exception = new SendException('SMTP failure');
		$this->expectServiceLookup($this->createFailingMailService($exception));
		$this->expectSystemMailerUnused();
		$this->logger->expects($this->once())
			->method('error')
			->with($this->anything(), ['app' => 'sharebymail', 'exception' => $exception]);

		self::invokePrivate($this->getInstance(), 'sendNote', [$this->createShareForMail(['john@doe.com'], 'A note')]);
	}

	public static function dataSendPassword(): array {
		return [
			'reply to initiator' => [true, 'Mrs. Owner User via UnitTestCloud', 'UnitTestCloud - Testing like 1990'],
			'no reply to initiator' => [false, 'UnitTestCloud', ''],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataSendPassword')]
	public function testSendPasswordUsesSystemMailer(bool $replyToInitiator, string $senderName, string $footer): void {
		$this->setUpInitiator($replyToInitiator);
		$this->defaults->method('getSlogan')->willReturn('Testing like 1990');
		$template = $this->setUpRenderedTemplate();
		$template->expects($this->once())->method('addFooter')->with($footer);
		$this->settingsManager->method('sendPasswordByMail')->willReturn(true);
		$this->mailManager->expects($this->never())->method('findServiceByAddress');

		$message = $this->createMock(Message::class);
		$message->expects($this->once())->method('setTo')->with(['john@doe.com']);
		$message->expects($this->once())->method('setFrom')->with([Util::getDefaultEmailAddress('UnitTestCloud') => $senderName]);
		if ($replyToInitiator) {
			$message->expects($this->once())->method('setReplyTo')->with(['owner@example.com' => 'Mrs. Owner User']);
		} else {
			$message->expects($this->never())->method('setReplyTo');
		}
		$message->expects($this->once())->method('useTemplate')->with($template);
		$this->mailer->expects($this->once())->method('createMessage')->willReturn($message);
		$this->mailer->expects($this->once())->method('send')->with($message)->willReturn(['john@doe.com']);

		$sent = self::invokePrivate($this->getInstance(), 'sendPassword', [$this->createShareForMail(['john@doe.com']), 'secret', ['john@doe.com']]);

		$this->assertFalse($sent);
	}
}
