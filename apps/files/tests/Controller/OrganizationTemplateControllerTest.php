<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Controller;

use OCA\Files\Controller\OrganizationTemplateController;
use OCA\Files\Template\OrganizationTemplateProvider;
use OCA\Files_Sharing\SharedMount;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\NotFoundException;
use OCP\IPreview;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Share\IAttributes;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class OrganizationTemplateControllerTest extends TestCase {
	private OrganizationTemplateController $controller;
	private OrganizationTemplateProvider&MockObject $provider;
	private IUserFolder&MockObject $userFolder;
	private IUserManager&MockObject $userManager;

	protected function setUp(): void {
		parent::setUp();
		$this->provider = $this->createMock(OrganizationTemplateProvider::class);
		$this->provider->method('getSelection')->willReturn(['owner' => 'admin', 'folder' => 42]);
		$this->provider->method('isSupported')->willReturn(true);
		$root = $this->createMock(IRootFolder::class);
		$this->userFolder = $this->createMock(IUserFolder::class);
		$root->method('getUserFolder')->with('admin')->willReturn($this->userFolder);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->controller = new OrganizationTemplateController($this->createMock(IRequest::class), $this->provider, $root, $this->createMock(IPreview::class), $this->userManager, 'admin');
	}

	public function testOnlyAdminsMayReadOrChangeSelection(): void {
		foreach (['getPath', 'setPath'] as $name) {
			$method = new \ReflectionMethod(OrganizationTemplateController::class, $name);
			self::assertSame([], $method->getAttributes(NoAdminRequired::class));
			self::assertSame([], $method->getAttributes(PublicPage::class));
		}
		$preview = new \ReflectionMethod(OrganizationTemplateController::class, 'preview');
		self::assertCount(1, $preview->getAttributes(NoAdminRequired::class));
		self::assertSame([], $preview->getAttributes(PublicPage::class));
	}

	public function testReturnsUnavailableSelection(): void {
		$this->provider->method('getFolder')->willThrowException(new NotFoundException());
		$this->userManager->method('getDisplayName')->with('admin')->willReturn(null);
		self::assertSame(['template_path' => '', 'available' => false, 'owner' => 'admin', 'owner_display_name' => 'admin', 'supported' => true], $this->controller->getPath()->getData());
	}

	public function testReturnsNoOwnerWhenNothingIsPublished(): void {
		$provider = $this->createMock(OrganizationTemplateProvider::class);
		$provider->method('getSelection')->willReturn(['owner' => '', 'folder' => 0]);
		$provider->method('getFolder')->willThrowException(new NotFoundException());
		$provider->method('isSupported')->willReturn(true);
		$this->userManager->expects(self::never())->method('getDisplayName');
		$controller = new OrganizationTemplateController($this->createMock(IRequest::class), $provider, $this->createMock(IRootFolder::class), $this->createMock(IPreview::class), $this->userManager, 'admin');
		self::assertSame(['template_path' => '', 'available' => false, 'owner' => '', 'owner_display_name' => '', 'supported' => true], $controller->getPath()->getData());
	}

	public function testPublishesReadableFolder(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(42);
		$folder->method('isReadable')->willReturn(true);
		$this->userFolder->method('get')->with('/Templates')->willReturn($folder);
		$this->userFolder->method('getRelativePath')->willReturn('/Templates');
		$this->provider->method('getFolder')->willReturn($folder);
		$this->provider->expects(self::once())->method('setSelection')->with('admin', 42);
		$this->userManager->method('getDisplayName')->with('admin')->willReturn('Ada Admin');
		self::assertSame(['template_path' => '/Templates', 'available' => true, 'owner' => 'admin', 'owner_display_name' => 'Ada Admin', 'supported' => true], $this->controller->setPath('/Templates')->getData());
	}

	public function testRejectsFolderWithoutDownloadPermission(): void {
		$attributes = $this->createMock(IAttributes::class);
		$attributes->method('getAttribute')->with('permissions', 'download')->willReturn(false);
		$share = $this->createMock(IShare::class);
		$share->method('getAttributes')->willReturn($attributes);
		$mount = $this->createMock(SharedMount::class);
		$mount->method('getGroupedShares')->willReturn([$share]);
		$folder = $this->createMock(Folder::class);
		$folder->method('isReadable')->willReturn(true);
		$folder->method('getMountPoint')->willReturn($mount);
		$this->userFolder->method('get')->willReturn($folder);
		$this->provider->expects(self::never())->method('setSelection');
		$this->expectException(OCSBadRequestException::class);
		$this->controller->setPath('/View only');
	}

	public function testRejectsSelectionWithPerUserEncryption(): void {
		$provider = $this->createMock(OrganizationTemplateProvider::class);
		$provider->method('isSupported')->willReturn(false);
		$provider->expects(self::never())->method('setSelection');
		$controller = new OrganizationTemplateController($this->createMock(IRequest::class), $provider, $this->createMock(IRootFolder::class), $this->createMock(IPreview::class), $this->userManager, 'admin');
		$this->expectException(OCSBadRequestException::class);
		$controller->setPath('/Templates');
	}

	public function testRejectsUnreadableFolder(): void {
		$this->userFolder->method('get')->willReturn($this->createMock(Folder::class));
		$this->provider->expects(self::never())->method('setSelection');
		$this->expectException(OCSBadRequestException::class);
		$this->controller->setPath('/Private');
	}

	public function testRejectsMissingFolder(): void {
		$this->userFolder->method('get')->willThrowException(new NotFoundException());
		$this->provider->expects(self::never())->method('setSelection');
		$this->expectException(OCSBadRequestException::class);
		$this->controller->setPath('/Missing');
	}

	public function testClearsWithoutDeletingFiles(): void {
		$this->userFolder->expects(self::never())->method('get');
		$this->provider->expects(self::once())->method('setSelection')->with('', 0);
		$this->provider->method('getFolder')->willThrowException(new NotFoundException());
		$this->controller->setPath('');
	}

	public function testPreviewCannotReadUnpublishedFile(): void {
		$this->provider->method('getCustomTemplate')->with('99')->willThrowException(new NotFoundException());
		$this->expectException(OCSNotFoundException::class);
		$this->controller->preview('99');
	}
}
