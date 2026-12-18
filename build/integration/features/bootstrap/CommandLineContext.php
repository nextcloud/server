<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */
require __DIR__ . '/autoload.php';

use Behat\Behat\Context\Exception\ContextNotFoundException;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Hook\BeforeScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use PHPUnit\Framework\Assert;

class CommandLineContext implements \Behat\Behat\Context\Context {
	use CommandLine;

	private $lastTransferPath;

	private $featureContext;

	public function __construct(
		$ocPath,
		private $baseUrl,
	) {
		$this->ocPath = rtrim($ocPath, '/') . '/';
	}

	#[Given('Maintenance mode is enabled')]
	public function maintenanceModeIsEnabled() {
		$this->runOcc(['maintenance:mode', '--on']);
	}

	#[Then('Maintenance mode is disabled')]
	public function maintenanceModeIsDisabled() {
		$this->runOcc(['maintenance:mode', '--off']);
	}

	#[BeforeScenario]
	public function gatherContexts(BeforeScenarioScope $scope) {
		$environment = $scope->getEnvironment();
		// this should really be "WebDavContext"
		try {
			$this->featureContext = $environment->getContext('FeatureContext');
		} catch (ContextNotFoundException) {
			$this->featureContext = $environment->getContext('DavFeatureContext');
		}
	}

	private function findLastTransferFolderForUser($sourceUser, $targetUser) {
		$foundPaths = [];
		$results = $this->featureContext->listFolder($targetUser, '', 1);
		foreach ($results as $path => $data) {
			$path = rawurldecode($path);
			$parts = explode(' ', $path);
			if (basename($parts[0]) !== 'Transferred') {
				continue;
			}
			if (isset($parts[2]) && $parts[2] === $sourceUser) {
				// store timestamp as key
				$foundPaths[] = [
					'date' => strtotime(trim($parts[4], '/')),
					'path' => $path,
				];
			}
		}

		if (empty($foundPaths)) {
			return null;
		}

		usort($foundPaths, function ($a, $b) {
			return $a['date'] - $b['date'];
		});

		$davPath = rtrim($this->featureContext->getDavFilesPath($targetUser), '/');

		$foundPath = end($foundPaths)['path'];
		// strip dav path
		return substr($foundPath, strlen($davPath) + 1);
	}

	#[When('/^transferring ownership from "([^"]+)" to "([^"]+)"$/')]
	public function transferringOwnership($user1, $user2) {
		if ($this->runOcc(['files:transfer-ownership', $user1, $user2]) === 0) {
			$this->lastTransferPath = $this->findLastTransferFolderForUser($user1, $user2);
		} else {
			// failure
			$this->lastTransferPath = null;
		}
	}

	#[When('/^transferring ownership of path "([^"]+)" from "([^"]+)" to "([^"]+)"$/')]
	public function transferringOwnershipPath($path, $user1, $user2) {
		$path = '--path=' . $path;
		if ($this->runOcc(['files:transfer-ownership', $path, $user1, $user2]) === 0) {
			$this->lastTransferPath = $this->findLastTransferFolderForUser($user1, $user2);
		} else {
			// failure
			$this->lastTransferPath = null;
		}
	}

	#[When('/^using received transfer folder of "([^"]+)" as dav path$/')]
	public function usingTransferFolderAsDavPath($user) {
		$davPath = $this->featureContext->getDavFilesPath($user);
		$davPath = rtrim($davPath, '/') . $this->lastTransferPath;
		$this->featureContext->usingDavPath($davPath);
	}

	#[Then('/^transfer folder name contains "([^"]+)"$/')]
	public function transferFolderNameContains($text) {
		Assert::assertStringContainsString($text, $this->lastTransferPath);
	}

	#[When('/^user "([^"]+)" accepts the ownership transfer from "([^"]+)"$/')]
	public function acceptingOwnershipTransfer(string $targetUser, string $sourceUser): void {
		$transferId = $this->getPendingTransferId($sourceUser, $targetUser);
		$this->featureContext->asAn($targetUser);
		$this->featureContext->sendingTo('POST', '/apps/files/api/v1/transferownership/' . $transferId);
	}

	/**
	 * Run the background job queued by accepting a transfer, as cron would
	 */
	#[When('/^the ownership transfer from "([^"]+)" to "([^"]+)" is carried out$/')]
	public function carryingOutOwnershipTransfer(string $sourceUser, string $targetUser): void {
		$transferId = $this->getPendingTransferId($sourceUser, $targetUser);

		$this->runOcc(['background-job:list', '--class', 'OCA\Files\BackgroundJob\TransferOwnership', '--output', 'json']);
		$this->theCommandWasSuccessful();
		$jobs = array_filter(
			json_decode($this->lastStdOut, true),
			static fn (array $job): bool => json_decode($job['argument'], true)['id'] === $transferId,
		);
		Assert::assertCount(1, $jobs, 'Expected one queued job for transfer ' . $transferId);

		$this->runOcc(['background-job:execute', (string)reset($jobs)['id'], '--force-execute']);
		$this->theCommandWasSuccessful();
		$this->lastTransferPath = $this->findLastTransferFolderForUser($sourceUser, $targetUser);
	}

	#[Then('/^user "([^"]+)" did not receive files transferred from "([^"]+)"$/')]
	public function userDidNotReceiveTransferredFiles(string $targetUser, string $sourceUser): void {
		Assert::assertNull($this->findLastTransferFolderForUser($sourceUser, $targetUser));
	}

	/**
	 * The recipient of a transfer gets its id from a notification,
	 * but the notifications app is not installed, so read it from the database.
	 * Transfers are not removed with their users, so take the latest one.
	 */
	private function getPendingTransferId(string $sourceUser, string $targetUser): int {
		$script = <<<'PHP'
			require_once 'lib/base.php';
			$query = \OCP\Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
			$query->select('id')
				->from('user_transfer_owner')
				->where($query->expr()->eq('source_user', $query->createNamedParameter($argv[1])))
				->andWhere($query->expr()->eq('target_user', $query->createNamedParameter($argv[2])))
				->orderBy('id', 'DESC')
				->setMaxResults(1);
			echo json_encode($query->executeQuery()->fetchOne());
			PHP;

		$process = proc_open(['php', '-r', $script, '--', $sourceUser, $targetUser], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->ocPath);
		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);
		Assert::assertSame(0, proc_close($process), $stderr);

		$id = json_decode($stdout, true);
		Assert::assertNotFalse($id, "No pending transfer from $sourceUser to $targetUser");
		return (int)$id;
	}
}
