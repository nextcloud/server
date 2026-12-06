<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Service;

use OCA\Files\ConfigLexicon;
use OCA\Files\Controller\OperationExecutionController;
use OCA\Files\Service\FileOperationExecutionSettings;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\SubAdminRequired;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

class FileOperationExecutionSettingsTest extends TestCase {
	public function testExistingInstallationsDefaultToClientExecution(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('getValueBool')
			->with('files', 'operations_execute_on_server', false)->willReturn(false);

		$this->assertSame(['mode' => 'client'], $this->controller($config)->getMode()->getData());
	}

	public function testAdminWritesAnApplicationSetting(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('setValueBool')
			->with('files', 'operations_execute_on_server', true);

		$this->assertSame(['mode' => 'server'], $this->controller($config)->setMode('server')->getData());
	}

	public function testInvalidModeCannotWriteConfiguration(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->never())->method('setValueBool');

		$this->expectException(OCSBadRequestException::class);
		$this->controller($config)->setMode('invalid');
	}

	public function testOnlyAnAuthenticatedAdministratorCanChangeTheMode(): void {
		$read = new \ReflectionMethod(OperationExecutionController::class, 'getMode');
		$write = new \ReflectionMethod(OperationExecutionController::class, 'setMode');
		$this->assertNotEmpty($read->getAttributes(NoAdminRequired::class));
		foreach ([NoAdminRequired::class, SubAdminRequired::class, PublicPage::class] as $attribute) {
			$this->assertSame([], $write->getAttributes($attribute));
		}
		$this->assertSame([], $read->getAttributes(PublicPage::class));
	}

	public function testModeIsAnApplicationSettingOnly(): void {
		$lexicon = new ConfigLexicon();
		$this->assertContains('operations_execute_on_server', array_map(fn ($entry) => $entry->getKey(), $lexicon->getAppConfigs()));
		$this->assertNotContains('operations_execute_on_server', array_map(fn ($entry) => $entry->getKey(), $lexicon->getUserConfigs()));
	}

	private function controller(IAppConfig $config): OperationExecutionController {
		return new OperationExecutionController('files', $this->createStub(IRequest::class), new FileOperationExecutionSettings($config));
	}
}
