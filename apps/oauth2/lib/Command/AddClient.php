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

final class AddClient extends Base {
	private const string ARGUMENT_CLIENT_NAME = 'client-name';

	private const string ARGUMENT_CLIENT_REDIRECT_URI = 'client-redirect-uri';

	public function __construct(
		private readonly ClientService $clientService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		parent::configure();

		$this->setName('oauth2:add-client');
		$this->setDescription('Register a new OAuth 2.0 client.');
		$this->setHelp('The output includes a client secret. Copy and store it securely; it cannot be retrieved later.');
		$this->addArgument(
			self::ARGUMENT_CLIENT_NAME,
			InputArgument::REQUIRED,
			'Name of the OAuth 2.0 client',
		);
		$this->addArgument(
			self::ARGUMENT_CLIENT_REDIRECT_URI,
			InputArgument::REQUIRED,
			'Redirect URL provided by the external application',
		);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		/** @var string $name */
		$name = $input->getArgument(self::ARGUMENT_CLIENT_NAME);

		/** @var string $redirectUri */
		$redirectUri = $input->getArgument(self::ARGUMENT_CLIENT_REDIRECT_URI);

		// Should not happen but just to be sure
		if (empty($redirectUri) || empty($name)) {
			$output->writeln('<error>Client name and redirect URL must not be empty.</error>');
			return Command::FAILURE;
		}

		if (filter_var($redirectUri, FILTER_VALIDATE_URL) === false) {
			$output->writeln('<error>Enter a complete redirect URL, for example: https://example.com/path.</error>');
			return Command::FAILURE;
		}

		$result = $this->clientService->addClient($name, $redirectUri);
		$this->writeArrayInOutputFormat($input, $output, $result);
		return Command::SUCCESS;
	}
}
