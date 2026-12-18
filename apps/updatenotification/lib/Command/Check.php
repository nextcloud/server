<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UpdateNotification\Command;

use OC\App\AppManager;
use OC\Core\Command\Base;
use OC\Installer;
use OCA\UpdateNotification\UpdateChecker;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Check extends Base {

	public function __construct(
		private AppManager $appManager,
		private UpdateChecker $updateChecker,
		private Installer $installer,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		parent::configure();
		$this
			->setName('update:check')
			->setDescription('Check for server and app updates')
		;
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$updates = [];

		$format = $input->getOption('output');
		$isJsonFormat = $format === self::OUTPUT_FORMAT_JSON || $format === self::OUTPUT_FORMAT_JSON_PRETTY;

		// Server
		$r = $this->updateChecker->getUpdateState();
		if (isset($r['updateAvailable']) && $r['updateAvailable']) {
			if (!$isJsonFormat) {
				$output->writeln($r['updateVersionString'] . ' is available. Get more information on how to update at ' . $r['updateLink'] . '.');
			}
			$updates['server'] = $r['updateVersion'];
		}

		// Apps
		$apps = $this->appManager->getEnabledApps();
		foreach ($apps as $app) {
			$update = $this->installer->isUpdateAvailable($app);
			if ($update !== false) {
				if (!$isJsonFormat) {
					$output->writeln('Update for ' . $app . ' to version ' . $update . ' is available.');
				}
				$updates[$app] = $update;
			}
		}

		if ($isJsonFormat) {
			$this->writeArrayInOutputFormat($input, $output, $updates);
			return 0;
		}

		// Report summary
		$updatesAvailableCount = count($updates);
		if ($updatesAvailableCount === 0) {
			$output->writeln('<info>Everything up to date</info>');
		} elseif ($updatesAvailableCount === 1) {
			$output->writeln('<comment>1 update available</comment>');
		} else {
			$output->writeln('<comment>' . $updatesAvailableCount . ' updates available</comment>');
		}

		return 0;
	}
}
