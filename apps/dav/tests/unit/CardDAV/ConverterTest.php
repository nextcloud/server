<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\DAV\Tests\unit\CardDAV;

use OCA\DAV\CardDAV\Converter;
use OCP\Accounts\IAccount;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\IAccountProperty;
use OCP\Config\IUserConfig;
use OCP\IImage;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCard;
use Test\TestCase;

class ConverterTest extends TestCase {
	private IAccountManager&MockObject $accountManager;
	private IUserManager&MockObject $userManager;
	private IURLGenerator&MockObject $urlGenerator;
	private LoggerInterface&MockObject $logger;
	private IUserConfig&MockObject $config;

	protected function setUp(): void {
		parent::setUp();

		$this->accountManager = $this->createMock(IAccountManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->config = $this->createMock(IUserConfig::class);
		$this->config->method('getValueString')->willReturn('');
	}

	/**
	 * @return IAccountProperty&MockObject
	 */
	protected function getAccountPropertyMock(string $name, ?string $value, string $scope) {
		$property = $this->createMock(IAccountProperty::class);
		$property->expects($this->any())
			->method('getName')
			->willReturn($name);
		$property->expects($this->any())
			->method('getValue')
			->willReturn((string)$value);
		$property->expects($this->any())
			->method('getScope')
			->willReturn($scope);
		$property->expects($this->any())
			->method('getVerified')
			->willReturn(IAccountManager::NOT_VERIFIED);
		return $property;
	}

	public function getAccountManager(IUser $user) {
		$account = $this->createMock(IAccount::class);
		$account->expects($this->any())
			->method('getAllProperties')
			->willReturnCallback(function () use ($user) {
				yield $this->getAccountPropertyMock(IAccountManager::PROPERTY_DISPLAYNAME, $user->getDisplayName(), IAccountManager::SCOPE_FEDERATED);
				yield $this->getAccountPropertyMock(IAccountManager::PROPERTY_ADDRESS, '', IAccountManager::SCOPE_LOCAL);
				yield $this->getAccountPropertyMock(IAccountManager::PROPERTY_WEBSITE, '', IAccountManager::SCOPE_LOCAL);
				yield $this->getAccountPropertyMock(IAccountManager::PROPERTY_EMAIL, $user->getEMailAddress(), IAccountManager::SCOPE_FEDERATED);
				yield $this->getAccountPropertyMock(IAccountManager::PROPERTY_AVATAR, $user->getAvatarImage(-1)->data(), IAccountManager::SCOPE_FEDERATED);
				yield $this->getAccountPropertyMock(IAccountManager::PROPERTY_PHONE, '', IAccountManager::SCOPE_LOCAL);
				yield $this->getAccountPropertyMock(IAccountManager::PROPERTY_TWITTER, '', IAccountManager::SCOPE_LOCAL);
			});

		$accountManager = $this->createMock(IAccountManager::class);

		$accountManager->expects($this->any())
			->method('getAccount')
			->willReturn($account);

		return $accountManager;
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesNewUsers')]
	public function testCreation($expectedVCard, $displayName = null, $eMailAddress = null, $cloudId = null): void {
		$user = $this->getUserMock((string)$displayName, $eMailAddress, $cloudId);
		$accountManager = $this->getAccountManager($user);

		$converter = new Converter($accountManager, $this->userManager, $this->urlGenerator, $this->logger, $this->config);
		$vCard = $converter->createCardFromUser($user);
		if ($expectedVCard !== null) {
			$this->assertInstanceOf('Sabre\VObject\Component\VCard', $vCard);
			$cardData = $vCard->jsonSerialize();
			$this->compareData($expectedVCard, $cardData);
		} else {
			$this->assertSame($expectedVCard, $vCard);
		}
	}

	public function testManagerProp(): void {
		$user = $this->getUserMock('user', 'user@domain.tld', 'user@cloud.domain.tld');
		$user->method('getManagerUids')
			->willReturn(['mgr']);
		$this->userManager->expects(self::once())
			->method('getDisplayName')
			->with('mgr')
			->willReturn('Manager');
		$accountManager = $this->getAccountManager($user);

		$converter = new Converter($accountManager, $this->userManager, $this->urlGenerator, $this->logger, $this->config);
		$vCard = $converter->createCardFromUser($user);

		$this->compareData(
			[
				'cloud' => 'user@cloud.domain.tld',
				'email' => 'user@domain.tld',
				'x-managersname' => 'Manager',
			],
			$vCard->jsonSerialize()
		);
	}

	public function testDepartmentsAsOrgUnits(): void {
		$user = $this->getUserMock('user', 'user@domain.tld', 'user@cloud.domain.tld');
		$user->method('getDepartments')->willReturn([['Files department', 'Files team'], ['Viewer']]);
		$converter = new Converter($this->getAccountManager($user), $this->userManager, $this->urlGenerator, $this->logger, $this->config);

		$orgs = array_values($converter->createCardFromUser($user)->select('ORG'));
		$this->assertSame([['', 'Files department', 'Files team'], ['', 'Viewer']], array_map(static fn ($org) => $org->getParts(), $orgs));
		$this->assertSame(IAccountManager::SCOPE_LOCAL, $orgs[0]['X-NC-SCOPE']->getValue());
		$this->assertStringContainsString('ORG;X-NC-SCOPE=v2-local:;Files department;Files team', $orgs[0]->serialize());
	}

	protected function compareData(array $expected, array $data): void {
		foreach ($expected as $key => $value) {
			$found = false;
			foreach ($data[1] as $d) {
				if ($d[0] === $key && $d[3] === $value) {
					$found = true;
					break;
				}
			}
			if (!$found) {
				$this->assertTrue(false, 'Expected data: ' . $key . ' not found.');
			}
		}
	}

	public static function providesNewUsers(): array {
		return [
			[
				null
			],
			[
				null,
				null,
				'foo@bar.net'
			],
			[
				[
					'cloud' => 'foo@cloud.net',
					'email' => 'foo@bar.net',
					'photo' => 'data:image/jpeg;base64,MTIzNDU2Nzg5',
				],
				null,
				'foo@bar.net',
				'foo@cloud.net'
			],
			[
				[
					'cloud' => 'foo@cloud.net',
					'email' => 'foo@bar.net',
					'fn' => 'Dr. Foo Bar',
					'photo' => 'data:image/jpeg;base64,MTIzNDU2Nzg5',
				],
				'Dr. Foo Bar',
				'foo@bar.net',
				'foo@cloud.net'
			],
			[
				[
					'cloud' => 'foo@cloud.net',
					'fn' => 'Dr. Foo Bar',
					'photo' => 'data:image/jpeg;base64,MTIzNDU2Nzg5',
				],
				'Dr. Foo Bar',
				null,
				'foo@cloud.net'
			],
			[
				[
					'cloud' => 'foo@cloud.net',
					'fn' => 'Dr. Foo Bar',
					'photo' => 'data:image/jpeg;base64,MTIzNDU2Nzg5',
				],
				'Dr. Foo Bar',
				'',
				'foo@cloud.net'
			],
		];
	}

	public function testCreatesValidVCard4(): void {
		$user = $this->getUserMock('Foo Bar', 'foo@bar.net', 'foo@cloud.net');
		$converter = new Converter($this->getAccountManager($user), $this->userManager, $this->urlGenerator, $this->logger, $this->config);

		$vCard = $converter->createCardFromUser($user);

		$this->assertSame('4.0', $vCard->VERSION->getValue());
		$this->assertSame([], $vCard->validate());
	}

	public function testPhotoKeepsItsScope(): void {
		$user = $this->getUserMock('Foo Bar', 'foo@bar.net', 'foo@cloud.net');
		$converter = new Converter($this->getAccountManager($user), $this->userManager, $this->urlGenerator, $this->logger, $this->config);

		$photo = $converter->createCardFromUser($user)->PHOTO;

		$this->assertSame('URI', $photo->getValueType());
		$this->assertSame(IAccountManager::SCOPE_FEDERATED, $photo['X-NC-SCOPE']->getValue());
	}

	public static function providesLanguageAndTimezone(): array {
		return [
			'both' => ['de_DE', 'Europe/Berlin', 'de-DE', 'Europe/Berlin'],
			'plain language' => ['fr', 'America/Montreal', 'fr', 'America/Montreal'],
			'nothing set' => ['', '', null, null],
			'invalid timezone' => ['en', 'Mars/Olympus_Mons', 'en', null],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesLanguageAndTimezone')]
	public function testLanguageAndTimezone(string $language, string $timezone, ?string $expectedLanguage, ?string $expectedTimezone): void {
		$config = $this->createMock(IUserConfig::class);
		$config->method('getValueString')->willReturnMap([
			['12345', 'core', 'lang', '', false, $language],
			['12345', 'core', 'timezone', '', false, $timezone],
		]);
		$user = $this->getUserMock('Foo Bar', 'foo@bar.net', 'foo@cloud.net');
		$converter = new Converter($this->getAccountManager($user), $this->userManager, $this->urlGenerator, $this->logger, $config);

		$vCard = $converter->createCardFromUser($user);

		$this->assertLocalProperty($vCard, 'LANG', $expectedLanguage);
		$this->assertLocalProperty($vCard, 'TZ', $expectedTimezone);
		$this->assertSame([], $vCard->validate());
	}

	private function assertLocalProperty(VCard $vCard, string $name, ?string $expected): void {
		if ($expected === null) {
			$this->assertNull($vCard->$name);
			return;
		}
		$this->assertSame($expected, $vCard->$name->getValue());
		// Kept off the federated copies on trusted servers
		$this->assertSame(IAccountManager::SCOPE_LOCAL, $vCard->$name['X-NC-SCOPE']->getValue());
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'providesNames')]
	public function testNameSplitter(string $expected, string $fullName): void {
		$converter = new Converter($this->accountManager, $this->userManager, $this->urlGenerator, $this->logger, $this->config);
		$r = $converter->splitFullName($fullName);
		$r = implode(';', $r);
		$this->assertEquals($expected, $r);
	}

	public static function providesNames(): array {
		return [
			['Sauron;;;;', 'Sauron'],
			['Baggins;Bilbo;;;', 'Bilbo Baggins'],
			['Tolkien;John;Ronald Reuel;;', 'John Ronald Reuel Tolkien'],
			['Doe;Jane;;;MD', 'Jane Doe, MD'],
			['Williams;Mary;;;MD, PhD', 'Mary Williams, MD, PhD'],
			['King;Martin;Luther;;Jr.', 'Martin Luther King, Jr.'],
			['King;Martin;Luther;;Jr.', 'King, Martin Luther, Jr.'],
			['Doe;Jane;;Dr.;', 'Dr. Jane Doe'],
			['Doe;Jane;;Prof. Dr.;', 'Prof. Dr. Jane Doe'],
			['Lastname;Firstname;;;', 'Lastname, Firstname'],
			['Lastname;Firstname;Middlename;;', 'Lastname, Firstname Middlename'],
			['b;a;;;c', 'a b, c'],
			['a;b;c;;', 'a, b c'],
			['Doe;Jane;;;', 'Jane Doe (Contracting)'],
			['Smith;Jane;;;Ph.D.', 'Jane Smith Ph.D.'],
			['Smith;R.;Jason;;', 'R. Jason Smith'],
		];
	}

	/**
	 * @return IUser&MockObject
	 */
	protected function getUserMock(string $displayName, ?string $eMailAddress, ?string $cloudId) {
		$image0 = $this->createMock(IImage::class);
		$image0->method('mimeType')->willReturn('image/jpeg');
		$image0->method('data')->willReturn('123456789');
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('12345');
		$user->method('getDisplayName')->willReturn($displayName);
		$user->method('getEMailAddress')->willReturn($eMailAddress);
		$user->method('getCloudId')->willReturn($cloudId);
		$user->method('getAvatarImage')->willReturn($image0);
		return $user;
	}
}
