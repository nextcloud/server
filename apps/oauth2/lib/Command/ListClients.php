<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OAuth2\Command;

use OC\Core\Command\Base;
use OCA\OAuth2\Db\ClientMapper;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ListClients extends Base {
	public function __construct(
		private readonly ClientMapper $clientMapper,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		parent::configure();

		$this->setName('oauth2:list-clients');
		$this->setDescription('List registered OAuth 2.0 clients.');
		$this->setHelp('Client secrets are stored hashed and are never shown. Use the id column with oauth2:delete-client.');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$clients = [];
		foreach ($this->clientMapper->getClients() as $client) {
			$clients[] = [
				'id' => $client->id,
				'name' => $client->name,
				'redirectUri' => $client->redirectUri,
				'clientId' => $client->clientIdentifier,
			];
		}

		if ($clients === [] && $input->getOption('output') === self::OUTPUT_FORMAT_PLAIN) {
			$output->writeln('No OAuth 2.0 clients registered.');
			return Command::SUCCESS;
		}

		$this->writeTableInOutputFormat($input, $output, $clients);
		return Command::SUCCESS;
	}
}
