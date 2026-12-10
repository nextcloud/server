<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Template;

use OCA\Files\Template\OrganizationTemplateProvider;
use OCA\Files_Sharing\SharedMount;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\Share\IAttributes;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class OrganizationTemplateProviderTest extends TestCase {
	private OrganizationTemplateProvider $provider;
	private IAppConfig&MockObject $config;
	private Folder&MockObject $folder;
	private IUserFolder&MockObject $userFolder;
	private IURLGenerator&MockObject $urlGenerator;
	private IEncryptionManager&MockObject $encryption;
	private bool $ownerIsAdmin = true;

	protected function setUp(): void {
		parent::setUp();
		$root = $this->createMock(IRootFolder::class);
		$this->config = $this->createMock(IAppConfig::class);
		$this->userFolder = $this->createMock(IUserFolder::class);
		$root->method('getUserFolder')->with('admin')->willReturn($this->userFolder);
		$this->folder = $this->createMock(Folder::class);
		$this->folder->method('isReadable')->willReturn(true);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isInGroup')->willReturnCallback(fn (string $uid, string $gid): bool => $uid === 'admin' && $gid === 'admin' && $this->ownerIsAdmin);
		$this->encryption = $this->createMock(IEncryptionManager::class);
		$this->provider = new OrganizationTemplateProvider($root, $this->config, $this->urlGenerator, $groupManager, $this->encryption);
	}

	private function configure(): void {
		$this->config->method('getValueArray')->willReturn(['owner' => 'admin', 'folder' => 42]);
		$this->userFolder->method('getById')->with(42)->willReturn([$this->folder]);
	}

	public function testStoresOwnerAndStableFolderIdTogether(): void {
		$this->config->expects(self::once())->method('setValueArray')->with('files', 'organization_template_folder', ['owner' => 'admin', 'folder' => 42]);
		$this->provider->setSelection('admin', 42);
	}

	public function testUnconfiguredFolderHasNoTemplates(): void {
		$this->config->method('getValueArray')->willReturn([]);
		$this->userFolder->expects(self::never())->method('getById');
		self::assertSame([], $this->provider->getCustomTemplates('text/plain'));
	}

	public function testDeletedFolderHasNoTemplates(): void {
		$this->config->method('getValueArray')->willReturn(['owner' => 'admin', 'folder' => 42]);
		$this->userFolder->method('getById')->willReturn([]);
		self::assertSame([], $this->provider->getCustomTemplates('text/plain'));
	}

	public function testListsOnlyReadableFilesOfRequestedMime(): void {
		$this->configure();
		$file = $this->createMock(File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getId')->willReturn(12);
		$unreadable = $this->createMock(File::class);
		$this->folder->method('searchByMime')->with('text/plain')->willReturn([$file, $unreadable, $this->folder]);
		$this->urlGenerator->expects(self::once())->method('linkToOCSRouteAbsolute')->with('files.OrganizationTemplate.preview', ['id' => '12', 'etag' => ''])->willReturn('/ocs/v2.php/template-preview');
		$templates = $this->provider->getCustomTemplates('text/plain');
		self::assertCount(1, $templates);
		self::assertSame('12', $templates[0]->jsonSerialize()['templateId']);
		self::assertSame('/ocs/v2.php/template-preview', $templates[0]->jsonSerialize()['previewUrl']);
		self::assertSame(OrganizationTemplateProvider::class, $templates[0]->jsonSerialize()['templateType']);
	}

	public function testResolvesOnlyWithinPublishedFolder(): void {
		$this->configure();
		$file = $this->createMock(File::class);
		$file->method('isReadable')->willReturn(true);
		$this->folder->method('getById')->with(12)->willReturn([$file]);
		$this->folder->method('getRelativePath')->willReturn('/Letter.txt');
		self::assertSame($file, $this->provider->getCustomTemplate('12'));
	}

	public function testCannotResolveUnpublishedFile(): void {
		$this->configure();
		$this->folder->method('getById')->with(999)->willReturn([]);
		$this->expectException(NotFoundException::class);
		$this->provider->getCustomTemplate('999');
	}

	public function testRejectsPathAsIdentifier(): void {
		$this->userFolder->expects(self::never())->method('getById');
		$this->expectException(NotFoundException::class);
		$this->provider->getCustomTemplate('../private.txt');
	}

	public function testLooksUpFolderOncePerSelection(): void {
		$this->config->method('getValueArray')->willReturn(['owner' => 'admin', 'folder' => 42]);
		$this->userFolder->expects(self::exactly(2))->method('getById')->with(42)->willReturn([$this->folder]);
		$this->folder->method('searchByMime')->willReturn([]);
		$this->provider->getCustomTemplates('text/plain');
		$this->provider->getCustomTemplates('text/markdown');
		$this->provider->setSelection('admin', 42);
		$this->provider->getCustomTemplates('text/plain');
	}

	public function testDemotedOwnerPublishesNothing(): void {
		$this->ownerIsAdmin = false;
		$this->configure();
		$this->folder->expects(self::never())->method('searchByMime');
		self::assertSame([], $this->provider->getCustomTemplates('text/plain'));
		$this->expectException(NotFoundException::class);
		$this->provider->getCustomTemplate('12');
	}

	public function testPerUserEncryptionPublishesNothing(): void {
		$this->encryption->method('isEnabled')->willReturn(true);
		$this->encryption->method('getDefaultEncryptionModuleId')->willReturn('OC_DEFAULT_MODULE');
		$this->config->method('getValueBool')->with('encryption', 'useMasterKey', true)->willReturn(false);
		$this->configure();
		$this->userFolder->expects(self::never())->method('getById');
		self::assertFalse($this->provider->isSupported());
		self::assertSame([], $this->provider->getCustomTemplates('text/plain'));
	}

	public function testMasterKeyEncryptionIsSupported(): void {
		$this->encryption->method('isEnabled')->willReturn(true);
		$this->encryption->method('getDefaultEncryptionModuleId')->willReturn('OC_DEFAULT_MODULE');
				$this->config->expects(self::once())->method('getValueBool')->with('encryption', 'useMasterKey', true)->willReturn(true);
		self::assertTrue($this->provider->isSupported());
	}

	public function testSkipsFilesWithoutDownloadPermission(): void {
		$this->configure();
		$attributes = $this->createMock(IAttributes::class);
		$attributes->method('getAttribute')->with('permissions', 'download')->willReturn(false);
		$share = $this->createMock(IShare::class);
		$share->method('getAttributes')->willReturn($attributes);
		$mount = $this->createMock(SharedMount::class);
		$mount->method('getGroupedShares')->willReturn([$share]);
		$file = $this->createMock(File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getId')->willReturn(12);
		$file->method('getMountPoint')->willReturn($mount);
		$this->folder->method('searchByMime')->willReturn([$file]);
		$this->folder->method('getById')->with(12)->willReturn([$file]);
		$this->folder->method('getRelativePath')->willReturn('/View only/Letter.txt');
		self::assertSame([], $this->provider->getCustomTemplates('text/plain'));
		$this->expectException(NotFoundException::class);
		$this->provider->getCustomTemplate('12');
	}

	public function testOtherEncryptionModulesAreSupported(): void {
		$this->encryption->method('isEnabled')->willReturn(true);
		$this->encryption->method('getDefaultEncryptionModuleId')->willReturn('OTHER_MODULE');
		$this->config->expects(self::never())->method('getValueBool');
		self::assertTrue($this->provider->isSupported());
	}
}
