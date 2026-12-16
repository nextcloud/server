<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AdminAudit\Tests\BackgroundJobs;

use OCA\AdminAudit\BackgroundJobs\Rotate;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class RotateTest extends TestCase {
	private string $logDir;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->logDir = Server::get(ITempManager::class)->getTemporaryFolder();
	}

	public static function rotationProvider(): array {
		// log_type_audit, logfile_audit, legacy app config logfile (null: unset), file expected to be rotated
		return [
			'logfile_audit' => ['file', 'custom.log', null, 'custom.log'],
			'logfile_audit takes precedence over legacy app config' => ['file', 'custom.log', 'legacy.log', 'custom.log'],
			'legacy app config' => ['file', '', 'legacy.log', 'legacy.log'],
			'empty legacy app config uses main log' => ['file', '', '', null],
			'default in data directory' => ['file', '', null, 'audit.log'],
			'not logging to a file' => ['syslog', 'custom.log', null, null],
		];
	}

	#[DataProvider('rotationProvider')]
	public function testRotatesTheFileTheAuditLogIsWrittenTo(string $logType, string $logfileAudit, ?string $legacyLogfile, ?string $expectedRotated): void {
		$candidates = ['custom.log', 'legacy.log', 'audit.log'];
		foreach ($candidates as $name) {
			file_put_contents($this->logDir . '/' . $name, 'audit entries');
		}

		$config = $this->getAutoMock(IConfig::class);
		$config->method('getSystemValueString')
			->willReturnCallback(fn (string $key, string $default): string => match ($key) {
				'log_type_audit' => $logType,
				'logfile_audit' => $logfileAudit === '' ? '' : $this->logDir . '/' . $logfileAudit,
				default => $default,
			});
		$config->method('getSystemValue')
			->willReturnCallback(fn (string $key, mixed $default): mixed => match ($key) {
				'datadirectory' => $this->logDir,
				'log_rotate_size' => 1,
				default => $default,
			});

		$appConfig = $this->getAutoMock(IAppConfig::class);
		$appConfig->method('getAppValueString')
			->with('logfile', $this->anything())
			->willReturnCallback(fn (string $key, string $default): string => match ($legacyLogfile) {
				null => $default,
				'' => '',
				default => $this->logDir . '/' . $legacyLogfile,
			});

		$job = $this->createInstanceWithMocks(Rotate::class);
		self::invokePrivate($job, 'run', [null]);

		foreach ($candidates as $name) {
			$this->assertSame($name === $expectedRotated, file_exists($this->logDir . '/' . $name . '.1'), $name . '.1');
		}
	}
}
