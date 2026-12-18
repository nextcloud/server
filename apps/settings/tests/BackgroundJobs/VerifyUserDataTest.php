<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\Tests\BackgroundJobs;

use OCA\Settings\BackgroundJobs\VerifyUserData;
use OCP\Accounts\IAccountManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\GlobalScale\IConfig as GlobalScaleConfig;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class VerifyUserDataTest extends TestCase {
	public function testStartRetriesAFailedVerificationAfterAFinishedOne(): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException(new \RuntimeException());
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturn('https://lookup.test');
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())
			->method('add')
			->with(VerifyUserData::class, $this->callback(
				static fn (array $argument): bool => $argument['type'] === IAccountManager::PROPERTY_WEBSITE && $argument['try'] === 1,
			));
		$argument = ['verificationCode' => 'code', 'data' => 'https://alice.test', 'uid' => 'alice', 'try' => 0, 'lastRun' => 0];

		$job = new VerifyUserData(
			$this->createMock(IAccountManager::class),
			$this->createMock(IUserManager::class),
			$clientService,
			$this->createMock(LoggerInterface::class),
			$this->createMock(ITimeFactory::class),
			$config,
			$this->createMock(GlobalScaleConfig::class),
		);
		// a type that can't be verified ends the job without a retry
		$job->setArgument(['type' => 'unknown'] + $argument);
		$job->start($jobList);
		$job->setArgument(['type' => IAccountManager::PROPERTY_WEBSITE] + $argument);
		$job->start($jobList);
	}
}
