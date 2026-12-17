<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Command\Object;

use OCP\Console\Attribute\AsCommand;
use OCP\Console\Attribute\Option;
use OCP\Console\ExitCode;
use OCP\Console\IInput;
use OCP\Console\IOutput;
use OCP\Console\OutputFormat;
use OCP\Files\ObjectStore\IObjectStoreMetaData;
use OCP\Util;

#[AsCommand(
	name: 'files:object:missing',
	description: 'List all files in the database that don\'t have a matching object in the object store',
	help: 'Only lists the files, nothing is changed. Once checked, remove a file with "occ files:delete <fileid>".',
	supportsOutputFormat: true,
)]
class Missing {
	private const int CHUNK_SIZE = 100;

	public function __construct(
		private readonly ObjectUtil $objectUtils,
		private readonly MissingObjectFinder $finder,
	) {
	}

	public function __invoke(
		IInput $input,
		IOutput $output,
		OutputFormat $outputFormat,
		#[Option(description: "Bucket to list the objects from, only required in cases where it can't be determined from the config", shortcut: 'b')]
		?string $bucket = null,
		#[Option(description: 'Also list files whose object has a different size than the database', name: 'size-mismatch')]
		bool $sizeMismatch = false,
	): ExitCode {
		$objectStore = $this->objectUtils->getObjectStore($bucket, $output);
		if (!$objectStore) {
			return ExitCode::Failure;
		}
		if (!$objectStore instanceof IObjectStoreMetaData) {
			$output->writeln('<error>Configured object store does currently not support listing objects</error>');
			return ExitCode::Failure;
		}

		$files = $this->finder->find($objectStore, $this->finder->getStorages($bucket), $sizeMismatch);
		if ($outputFormat === OutputFormat::Plain) {
			$files = $this->formatSizes($files);
		}
		try {
			$output->writeStreamingTableInOutputFormat($files, self::CHUNK_SIZE);
		} catch (\UnexpectedValueException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return ExitCode::Failure;
		}
		return ExitCode::Success;
	}

	private function formatSizes(\Iterator $files): \Generator {
		foreach ($files as $file) {
			$file['size'] = Util::humanFileSize($file['size']);
			if ($file['object_size'] !== null) {
				$file['object_size'] = Util::humanFileSize($file['object_size']);
			}
			yield $file;
		}
	}
}
