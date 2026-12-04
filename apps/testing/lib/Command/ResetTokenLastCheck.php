<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Testing\Command;

use OCP\IDBConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Make the periodic credential check of all auth tokens of a user due, so
 * that the next request with one of them checks its stored password again.
 */
class ResetTokenLastCheck extends Command {
	public function __construct(
		private IDBConnection $db,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('testing:reset-token-last-check')
			->setDescription('Make the credential check of all auth tokens of a user due')
			->addArgument('user', InputArgument::REQUIRED, 'Owner of the tokens');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update('authtoken')
			->set('last_check', $qb->createNamedParameter(0))
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($input->getArgument('user'))))
			->executeStatement();

		return self::SUCCESS;
	}
}
