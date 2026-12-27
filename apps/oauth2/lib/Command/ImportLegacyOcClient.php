<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OAuth2\Command;

use OCA\OAuth2\Db\Client;
use OCA\OAuth2\Db\ClientMapper;
use OCP\IConfig;
use OCP\Security\ICrypto;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ImportLegacyOcClient extends Command {
	private const string ARGUMENT_CLIENT_ID = 'client-id';

	private const string ARGUMENT_CLIENT_SECRET = 'client-secret';

	public function __construct(
		private readonly IConfig $config,
		private readonly ICrypto $crypto,
		private readonly ClientMapper $clientMapper,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('oauth2:import-legacy-oc-client');
		$this->setDescription('Import a legacy ownCloud desktop OAuth 2.0 client.');
		$this->setHelp('Only use this if oauth2.enable_oc_clients was not enabled when instance was originally migrated from ownCloud.');
		$this->addArgument(
			self::ARGUMENT_CLIENT_ID,
			InputArgument::REQUIRED,
			'Value of the "identifier" column from ownCloud oc_oauth2_clients database table',
		);
		$this->addArgument(
			self::ARGUMENT_CLIENT_SECRET,
			InputArgument::REQUIRED,
			'Value of the "secret" column from ownCloud oc_oauth2_clients database table',
		);
	}

	#[\Override]
	public function isEnabled(): bool {
		return $this->config->getSystemValueBool('oauth2.enable_oc_clients', false);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		/** @var string $clientId */
		$clientId = $input->getArgument(self::ARGUMENT_CLIENT_ID);

		/** @var string $clientSecret */
		$clientSecret = $input->getArgument(self::ARGUMENT_CLIENT_SECRET);

		// Should not happen but just to be sure
		if (empty($clientId) || empty($clientSecret)) {
			$output->writeln('<error>Client identifier and secret must not be empty.</error>');
			return Command::FAILURE;
		}

		$hashedClientSecret = bin2hex($this->crypto->calculateHMAC($clientSecret));

		$client = new Client();
		$client->name = 'ownCloud Desktop Client';
		$client->redirectUri = 'http://localhost:*';
		$client->clientIdentifier = $clientId;
		$client->secret = $hashedClientSecret;

		$this->clientMapper->insert($client);

		$output->writeln('<info>Client imported successfully</info>');
		return 0;
	}
}
