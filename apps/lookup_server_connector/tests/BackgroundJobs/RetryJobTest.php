<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LookupServerConnector\Tests\BackgroundJobs;

use OC\Security\IdentityProof\Signer;
use OCA\LookupServerConnector\BackgroundJobs\RetryJob;
use OCP\Accounts\IAccountManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\GlobalScale\IConfig as GlobalScaleConfig;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use Test\TestCase;

class RetryJobTest extends TestCase {
	public function testStartRemovesTheJobOfADeletedUserAfterAFailedOne(): void {
		$client = $this->createMock(IClient::class);
		$client->method('delete')->willThrowException(new \RuntimeException());
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturn('https://lookup.test');
		$config->method('getSystemValueString')->willReturn('https://lookup.test');
		$config->method('getSystemValueBool')->willReturn(true);
		// alice has no failed tries yet, and her data is on the lookup server
		$config->method('getUserValue')->willReturnMap([
			['alice', 'lookup_server_connector', 'update_retries', '0', '0'],
			['alice', 'lookup_server_connector', 'dataSend', '0', '1'],
			['bob', 'lookup_server_connector', 'update_retries', '0', '0'],
		]);
		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnMap([['alice', $alice], ['bob', null]]);
		$globalScaleConfig = $this->createMock(GlobalScaleConfig::class);
		$globalScaleConfig->method('isGlobalScaleEnabled')->willReturn(true);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);

		$job = new RetryJob($time, $clientService, $config, $userManager, $this->createMock(IAccountManager::class), $this->createMock(Signer::class), $globalScaleConfig);
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())->method('remove')->with($job, ['userId' => 'bob']);

		$job->setArgument(['userId' => 'alice']);
		$job->start($jobList);
		$job->setArgument(['userId' => 'bob']);
		$job->start($jobList);
	}
}
