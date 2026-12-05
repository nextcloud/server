<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileContributor: Carl Schwan
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OAuth2\Command;

use OC\Core\Command\Base;
use OCA\OAuth2\Service\ClientService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class DeleteClient extends Base {
	private const string ARGUMENT_CLIENT_ID = 'client-id';

	public function __construct(
		private readonly ClientService $clientService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		parent::configure();

		$this->setName('oauth2:delete-client');
		$this->setDescription('Delete a registered OAuth 2.0 client.');
		$this->setHelp('Deleting a client revokes its associated access tokens.');
		$this->addArgument(
			self::ARGUMENT_CLIENT_ID,
			InputArgument::REQUIRED,
			'Numeric internal ID of the client (the id returned by oauth2:add-client, not clientId)',
		);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = filter_var($input->getArgument(self::ARGUMENT_CLIENT_ID), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if ($id === false) {
			$output->writeln('<error>The numeric internal ID of the client must be a positive integer.</error>');
			return Command::FAILURE;
		}

		try {
			$this->clientService->deleteClient($id);
		} catch (\Exception $exception) {
			$output->writeln('<error>' . $exception->getMessage() . '</error>');
			return Command::FAILURE;
		}

		return Command::SUCCESS;
	}
}
