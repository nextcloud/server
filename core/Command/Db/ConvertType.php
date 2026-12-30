<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Core\Command\Db;

use RuntimeException;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Schema\AbstractAsset;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use OC\DB\Connection;
use OC\DB\ConnectionAdapter;
use OC\DB\ConnectionFactory;
use OC\DB\MigrationService;
use OC\DB\MySqlTools;
use OC\DB\PgSqlTools;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Server;
use Stecman\Component\Symfony\Console\BashCompletion\Completion\CompletionAwareInterface;
use Stecman\Component\Symfony\Console\BashCompletion\CompletionContext;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use function preg_match;
use function preg_quote;

class ConvertType extends Command implements CompletionAwareInterface {
	protected array $columnTypes = [];

	public function __construct(
		protected IConfig $config,
		protected ConnectionFactory $connectionFactory,
		protected IAppManager $appManager,
		protected IURLGenerator $urlGenerator,
		protected MySqlTools $mySqlTools,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure() {
		$this
			->setName('db:convert-type')
			->setDescription('Convert the Nextcloud database to the newly configured one')
			->addArgument(
				'type',
				InputArgument::REQUIRED,
				'the type of the database to convert to'
			)
			->addArgument(
				'username',
				InputArgument::REQUIRED,
				'the username of the database to convert to'
			)
			->addArgument(
				'hostname',
				InputArgument::REQUIRED,
				'the hostname of the database to convert to'
			)
			->addArgument(
				'database',
				InputArgument::REQUIRED,
				'the name of the database to convert to'
			)
			->addOption(
				'port',
				null,
				InputOption::VALUE_REQUIRED,
				'the port of the database to convert to'
			)
			->addOption(
				'password',
				null,
				InputOption::VALUE_REQUIRED,
				'the password of the database to convert to. Will be asked when not specified. Can also be passed via stdin.'
			)
			->addOption(
				'clear-schema',
				null,
				InputOption::VALUE_NONE,
				'remove all tables from the destination database'
			)
			->addOption(
				'all-apps',
				null,
				InputOption::VALUE_NONE,
				'whether to create schema for all apps instead of only installed apps'
			)
			->addOption(
				'chunk-size',
				null,
				InputOption::VALUE_REQUIRED,
				'the maximum number of database rows to handle in a single query, bigger tables will be handled in chunks of this size. Lower this if the process runs out of memory during conversion.',
				'1000'
			)
			->addOption(
				'skip-utf8mb4-check',
				null,
				InputOption::VALUE_NONE,
				'convert to MySQL even if the target database does not support 4-byte characters (utf8mb4)'
			)
		;
	}

	protected function validateInput(InputInterface $input, OutputInterface $output) {
		$type = $this->connectionFactory->normalizeType($input->getArgument('type'));
		if ($type === 'sqlite3') {
			throw new \InvalidArgumentException(
				'Converting to SQLite (sqlite3) is currently not supported.'
			);
		}
		if ($type === $this->config->getSystemValue('dbtype', '')) {
			throw new \InvalidArgumentException(sprintf(
				'Can not convert from %1$s to %1$s.',
				$type
			));
		}
		if ($type === 'oci' && $input->getOption('clear-schema')) {
			// Doctrine unconditionally tries (at least in version 2.3)
			// to drop sequence triggers when dropping a table, even though
			// such triggers may not exist. This results in errors like
			// "ORA-04080: trigger 'OC_STORAGES_AI_PK' does not exist".
			throw new \InvalidArgumentException(
				'The --clear-schema option is not supported when converting to Oracle (oci).'
			);
		}
	}

	protected function readPassword(InputInterface $input, OutputInterface $output) {
		// Explicitly specified password
		if ($input->getOption('password')) {
			return;
		}

		// Read from stdin. stream_set_blocking is used to prevent blocking
		// when nothing is passed via stdin.
		stream_set_blocking(STDIN, 0);
		$password = file_get_contents('php://stdin');
		stream_set_blocking(STDIN, 1);
		if (trim($password) !== '') {
			$input->setOption('password', $password);
			return;
		}

		// Read password by interacting
		if ($input->isInteractive()) {
			/** @var QuestionHelper $helper */
			$helper = $this->getHelper('question');
			$question = new Question('What is the database password (press <enter> for none)? ');
			$question->setHidden(true);
			$question->setHiddenFallback(false);
			$password = $helper->ask($input, $output, $question);
			if ($password === null) {
				$password = ''; // possibly unnecessary
			}
			$input->setOption('password', $password);
			return;
		}
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$this->validateInput($input, $output);
		$this->readPassword($input, $output);

		/** @var Connection $fromDB */
		$fromDB = Server::get(Connection::class);
		$toDB = $this->getToDBConnection($input, $output);

		if (!$this->checkTargetSupports4Byte($toDB, $input, $output)) {
			return 1;
		}

		if ($input->getOption('clear-schema')) {
			$this->clearSchema($toDB, $input, $output);
		}

		$this->createSchema($fromDB, $toDB, $input, $output);

		$toTables = $this->getTables($toDB);
		$fromTables = $this->getTables($fromDB);

		// warn/fail if there are more tables in 'from' database
		$extraFromTables = array_diff($fromTables, $toTables);
		if (!empty($extraFromTables)) {
			$output->writeln('<comment>The following tables will not be converted:</comment>');
			$output->writeln($extraFromTables);
			if (!$input->getOption('all-apps')) {
				$output->writeln('<comment>Please note that tables belonging to disabled (but not removed) apps</comment>');
				$output->writeln('<comment>can be included by specifying the --all-apps option.</comment>');
			}

			$continueConversion = !$input->isInteractive(); // assume yes for --no-interaction and no otherwise.
			$question = new ConfirmationQuestion('Continue with the conversion (y/n)? [n] ', $continueConversion);

			/** @var QuestionHelper $helper */
			$helper = $this->getHelper('question');

			if (!$helper->ask($input, $output, $question)) {
				return 1;
			}
		}
		$intersectingTables = array_intersect($toTables, $fromTables);
		$intersectingTables = $this->sortTablesByForeignKeys($toDB, $intersectingTables);

		$this->convertDB($fromDB, $toDB, $intersectingTables, $input, $output);
		return 0;
	}

	protected function checkTargetSupports4Byte(Connection $toDB, InputInterface $input, OutputInterface $output): bool {
		if ($input->getArgument('type') !== 'mysql' || $this->mySqlTools->supports4ByteCharset(new ConnectionAdapter($toDB))) {
			return true;
		}

		if ($input->getOption('skip-utf8mb4-check')) {
			$output->writeln('<comment>The target MySQL database does not support 4-byte characters. Continuing because --skip-utf8mb4-check was given.</comment>');
			return true;
		}

		$output->writeln('<error>The target MySQL database does not support 4-byte characters. To be able to handle 4-byte characters (like emojis) without issues in filenames or comments for example it is required to enable the 4-byte support in MySQL.</error>');
		$output->writeln('For more information please read the documentation at ' . $this->urlGenerator->linkToDocs('admin-mysql-utf8mb4'));
		$output->writeln('To convert anyway, run the command again with --skip-utf8mb4-check.');

		return false;
	}

	protected function createSchema(Connection $fromDB, Connection $toDB, InputInterface $input, OutputInterface $output) {
		$output->writeln('<info>Creating schema in new database</info>');

		$fromMS = new MigrationService('core', $fromDB);
		$currentMigration = $fromMS->getMigration('current');
		if ($currentMigration !== '0') {
			$toMS = new MigrationService('core', $toDB);
			$toMS->migrate($currentMigration, true);
		}

		$apps = $input->getOption('all-apps')
			? $this->appManager->getAllAppsInAppsFolders()
			: $this->appManager->getEnabledApps();
		foreach ($apps as $app) {
			$output->writeln('<info> - ' . $app . '</info>');
			// Make sure autoloading works...
			$this->appManager->loadApp($app);

			$fromMS = new MigrationService($app, $fromDB);
			$currentMigration = $fromMS->getMigration('current');
			if ($currentMigration !== '0') {
				$toMS = new MigrationService($app, $toDB);
				$toMS->migrate($currentMigration, true);
			}
		}
	}

	protected function getToDBConnection(InputInterface $input, OutputInterface $output) {
		$type = $input->getArgument('type');
		$connectionParams = $this->connectionFactory->createConnectionParams(type: $type);
		$connectionParams = array_merge($connectionParams, [
			'host' => $input->getArgument('hostname'),
			'user' => $input->getArgument('username'),
			'password' => $input->getOption('password'),
			'dbname' => $input->getArgument('database'),
		]);

		// parse port
		if ($input->getOption('port')) {
			$connectionParams['port'] = $input->getOption('port');
		}

		// parse hostname for unix socket
		if (preg_match('/^(.+)(:(\d+|[^:]+))?$/', $input->getArgument('hostname'), $matches)) {
			$connectionParams['host'] = $matches[1];
			if (isset($matches[3])) {
				if (is_numeric($matches[3])) {
					$connectionParams['port'] = $matches[3];
				} else {
					$connectionParams['unix_socket'] = $matches[3];
				}
			}
		}

		return $this->connectionFactory->getConnection($type, $connectionParams);
	}

	protected function clearSchema(Connection $db, InputInterface $input, OutputInterface $output) {
		$toTables = $this->getTables($db);
		if (!empty($toTables)) {
			$output->writeln('<info>Clearing schema in new database</info>');
		}

		$toTables = $this->sortTablesByForeignKeys($db, $toTables, true);

		foreach ($toTables as $table) {
			$db->createSchemaManager()->dropTable($table);
		}
	}

	protected function getTables(Connection $db) {
		$db->getConfiguration()->setSchemaAssetsFilter(function ($asset) {
			/** @var string|AbstractAsset $asset */
			$filterExpression = '/^' . preg_quote($this->config->getSystemValue('dbtableprefix', 'oc_')) . '/';
			if ($asset instanceof AbstractAsset) {
				return preg_match($filterExpression, $asset->getName()) === 1;
			}
			return preg_match($filterExpression, $asset) === 1;
		});
		return $db->createSchemaManager()->listTableNames();
	}

	/**
	 * @param Connection $fromDB
	 * @param Connection $toDB
	 * @param Table $table
	 * @param InputInterface $input
	 * @param OutputInterface $output
	 */
	protected function copyTable(Connection $fromDB, Connection $toDB, Table $table, InputInterface $input, OutputInterface $output) {
		if ($table->getName() === $toDB->getPrefix() . 'migrations') {
			$output->writeln('<comment>Skipping migrations table because it was already filled by running the migrations</comment>');
			return;
		}

		$chunkSize = (int)$input->getOption('chunk-size');

		$query = $fromDB->getQueryBuilder();
		$query->automaticTablePrefix(false);
		$query->select($query->func()->count('*', 'num_entries'))
			->from($table->getName());
		$result = $query->executeQuery();
		$count = $result->fetchOne();
		$result->closeCursor();

		$numChunks = ceil($count / $chunkSize);
		if ($numChunks > 1) {
			$output->writeln('chunked query, ' . $numChunks . ' chunks');
		}

		$progress = new ProgressBar($output, $count);
		$progress->setFormat('very_verbose');
		$progress->start();
		$redraw = $count > $chunkSize ? 100 : ($count > 100 ? 5 : 1);
		$progress->setRedrawFrequency($redraw);

		$query = $fromDB->getQueryBuilder();
		$query->automaticTablePrefix(false);
		$query->select('*')
			->from($table->getName())
			->setMaxResults($chunkSize);

		try {
			$orderColumns = $table->getPrimaryKeyColumns();
		} catch (Exception $e) {
			$orderColumns = $table->getColumns();
		}

		foreach ($orderColumns as $column) {
			$query->addOrderBy($column->getName());
		}

		$insertQuery = $toDB->getQueryBuilder();
		$insertQuery->automaticTablePrefix(false);
		$insertQuery->insert($table->getName());
		$parametersCreated = false;

		for ($chunk = 0; $chunk < $numChunks; $chunk++) {
			$query->setFirstResult($chunk * $chunkSize);

			$result = $query->executeQuery();

			try {
				$toDB->beginTransaction();

				foreach ($result->iterateAssociative() as $row) {
					$progress->advance();
					if (!$parametersCreated) {
						foreach ($row as $key => $value) {
							$insertQuery->setValue($key, $insertQuery->createParameter($key));
						}
						$parametersCreated = true;
					}

					foreach ($row as $key => $value) {
						$type = $this->getColumnType($table, $key);
						if ($type !== false) {
							$insertQuery->setParameter($key, $value, $type);
						} else {
							$insertQuery->setParameter($key, $value);
						}
					}
					$insertQuery->executeStatement();
				}
				$result->closeCursor();

				$toDB->commit();
			} catch (\Throwable $e) {
				$toDB->rollBack();
				throw $e;
			}
		}

		$progress->finish();
		$output->writeln('');
	}

	protected function getColumnType(Table $table, $columnName) {
		$tableName = $table->getName();
		if (isset($this->columnTypes[$tableName][$columnName])) {
			return $this->columnTypes[$tableName][$columnName];
		}

		$type = Type::lookupName($table->getColumn($columnName)->getType());

		switch ($type) {
			case Types::BLOB:
			case Types::TEXT:
				$this->columnTypes[$tableName][$columnName] = IQueryBuilder::PARAM_LOB;
				break;
			case Types::BOOLEAN:
				$this->columnTypes[$tableName][$columnName] = IQueryBuilder::PARAM_BOOL;
				break;
			default:
				$this->columnTypes[$tableName][$columnName] = false;
		}

		return $this->columnTypes[$tableName][$columnName];
	}

	/**
	 * Sort tables so that tables referenced by foreign keys are copied
	 * before the tables containing those foreign keys.
	 *
	 * The dependency information is obtained from the target database,
	 * making this independent of the source/target database vendor.
	 *
	 * @param Connection $connection Target database connection
	 * @param array<string> $tables Tables to sort
	 * @param bool $dependenciesFirst Whether to place FK dependencies before dependent tables
	 * @return array<string> Tables in dependency order
	 */
	protected function sortTablesByForeignKeys(Connection $connection, array $tables, bool $dependenciesFirst = false): array {
		$tableSet = array_fill_keys($tables, true);

		// dependencies[table] = tables that must be copied before it
		$dependencies = array_fill_keys($tables, []);

		// dependents[table] = tables that depend on it
		$dependents = array_fill_keys($tables, []);

		$schemaManager = $connection->createSchemaManager();

		foreach ($tables as $table) {
			foreach ($schemaManager->listTableForeignKeys($table) as $foreignKey) {
				$foreignTable = $foreignKey->getForeignTableName();

				// $tables is the complete set of tables being converted.
				// Every FK parent must therefore be in scope; anything else means the
				// caller passed an incomplete list or the schema changed underneath us.
				if (!isset($tableSet[$foreignTable])) {
					throw new RuntimeException(sprintf(
						'Foreign key on table "%s" references table "%s", '
						. 'which is not in the list of tables to convert. '
						. 'The table list must contain every table being converted.',
						$table,
						$foreignTable,
					));
				}

				// Ignore self-references. They don't impose an ordering
				// requirement on the table itself.
				if ($foreignTable === $table) {
					continue;
				}

				$dependencies[$table][$foreignTable] = true;
				$dependents[$foreignTable][$table] = true;
			}
		}

		/*
		 * Kahn's topological sort.
		 *
		 * Tables without dependencies can be copied immediately.
		 */
		$readyTables = [];

		foreach ($tables as $table) {
			if ($dependencies[$table] === []) {
				$readyTables[] = $table;
			}
		}

		$sortedTables = [];

		while ($readyTables !== []) {
			$table = array_shift($readyTables);
			$sortedTables[] = $table;

			foreach (array_keys($dependents[$table]) as $dependent) {
				unset($dependencies[$dependent][$table]);

				if ($dependencies[$dependent] === []) {
					$readyTables[] = $dependent;
				}
			}
		}

		/*
		 *  If not all tables were emitted, some subset of them forms a
		 * dependency cycle (or depends on one). There is no valid
		 * topological ordering in that case.
		 *
		 * $remaining is the set of tables that couldn't be ordered;
		 * it includes every table involved in a cycle plus anything
		 * transitively blocked behind one.
		 */
		if (count($sortedTables) !== count($tables)) {
			$remaining = array_diff($tables, $sortedTables);
			throw new RuntimeException(sprintf(
				'Cyclic foreign key dependency detected among tables: %s', implode(', ', $remaining)
			));
		}

		if ($dependenciesFirst) {
			$sortedTables = array_reverse($sortedTables);
		}

		return $sortedTables;
	}

	protected function convertDB(Connection $fromDB, Connection $toDB, array $tables, InputInterface $input, OutputInterface $output) {
		$this->config->setSystemValue('maintenance', true);
		$schema = $fromDB->createSchema();

		try {
			// copy table rows
			foreach ($tables as $table) {
				$output->writeln('<info> - ' . $table . '</info>');
				$this->copyTable($fromDB, $toDB, $schema->getTable($table), $input, $output);
			}
			if ($input->getArgument('type') === 'pgsql') {
				$tools = new PgSqlTools($this->config);
				$tools->resynchronizeDatabaseSequences($toDB);
			}
			// save new database config
			$this->saveDBInfo($input);
		} catch (\Exception $e) {
			$this->config->setSystemValue('maintenance', false);
			throw $e;
		}
		$this->config->setSystemValue('maintenance', false);
	}

	protected function saveDBInfo(InputInterface $input) {
		$type = $input->getArgument('type');
		$username = $input->getArgument('username');
		$dbHost = $input->getArgument('hostname');
		$dbName = $input->getArgument('database');
		$password = $input->getOption('password');
		if ($input->getOption('port')) {
			$dbHost .= ':' . $input->getOption('port');
		}

		$this->config->setSystemValues([
			'dbtype' => $type,
			'dbname' => $dbName,
			'dbhost' => $dbHost,
			'dbuser' => $username,
			'dbpassword' => $password,
		]);
	}

	/**
	 * Return possible values for the named option
	 *
	 * @param string $optionName
	 * @param CompletionContext $context
	 * @return string[]
	 */
	#[\Override]
	public function completeOptionValues($optionName, CompletionContext $context) {
		return [];
	}

	/**
	 * Return possible values for the named argument
	 *
	 * @param string $argumentName
	 * @param CompletionContext $context
	 * @return string[]
	 */
	#[\Override]
	public function completeArgumentValues($argumentName, CompletionContext $context) {
		if ($argumentName === 'type') {
			return ['mysql', 'oci', 'pgsql'];
		}
		return [];
	}
}
