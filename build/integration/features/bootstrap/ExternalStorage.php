<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
use Behat\Gherkin\Node\TableNode;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use PHPUnit\Framework\Assert;

require __DIR__ . '/autoload.php';

trait ExternalStorage {
	private array $storageIds = [];

	private array $lastExternalStorageData;

	/** Data directory of the local external storage created by a scenario */
	private ?string $localStorageDirectory = null;

	#[AfterScenario]
	public function deleteCreatedStorages(): void {
		foreach ($this->storageIds as $storageId) {
			$this->deleteStorage($storageId);
		}
		$this->storageIds = [];

		if ($this->localStorageDirectory !== null) {
			$this->removeLocalStorageDirectory($this->localStorageDirectory);
			$this->localStorageDirectory = null;
		}
	}

	private function deleteStorage(string $storageId): void {
		$this->runExternalStorageOcc(['files_external:delete', '--yes', $storageId]);
	}

	/**
	 * Based on "runOcc" from the OccRunner trait, which is not available in all contexts using this trait
	 *
	 * @return string stdout of the command
	 */
	private function runExternalStorageOcc(array $args): string {
		$args = array_map(function ($arg) {
			return escapeshellarg($arg);
		}, $args);
		$args[] = '--no-ansi --no-warnings';
		$args = implode(' ', $args);

		$descriptor = [
			0 => ['pipe', 'r'],
			1 => ['pipe', 'w'],
			2 => ['pipe', 'w'],
		];
		$process = proc_open('php console.php ' . $args, $descriptor, $pipes, $ocPath = '../..');
		$lastStdOut = stream_get_contents($pipes[1]);
		proc_close($process);
		return $lastStdOut;
	}

	private function removeLocalStorageDirectory(string $directory): void {
		if (!is_dir($directory)) {
			return;
		}
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $file) {
			$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir($directory);
	}

	/**
	 * Mounts an empty local directory as personal external storage of the user
	 * with the "NFD compatibility" mount option (encoding_compatibility) enabled.
	 */
	#[Given('user :user has a local external storage :mountPoint with encoding compatibility')]
	public function userHasALocalExternalStorageWithEncodingCompatibility(string $user, string $mountPoint): void {
		$directory = getcwd() . '/work/encoding_compatibility_storage';
		$this->removeLocalStorageDirectory($directory);
		mkdir($directory, 0777, true);
		$this->localStorageDirectory = $directory;

		$storageId = trim($this->runExternalStorageOcc(['files_external:create', '--user', $user, $mountPoint, 'local', 'null::null', '-c', 'datadir=' . $directory, '--output=json']));
		Assert::assertMatchesRegularExpression('/^\d+$/', $storageId, 'Could not create the local external storage');
		$this->storageIds[] = $storageId;

		$this->runExternalStorageOcc(['files_external:option', $storageId, 'encoding_compatibility', 'true']);
	}

	/**
	 * Writes the file directly to the local external storage, bypassing Nextcloud,
	 * with all path segments in Unicode normalization form D (as created by e.g. macOS).
	 */
	#[Given('the local external storage contains the file :path with content :content in NFD form')]
	public function theLocalExternalStorageContainsTheFileInNfdForm(string $path, string $content): void {
		Assert::assertNotNull($this->localStorageDirectory, 'No local external storage was created');

		$fullPath = $this->localStorageDirectory . '/' . Normalizer::normalize(ltrim($path, '/'), Normalizer::FORM_D);
		if (!is_dir(dirname($fullPath))) {
			mkdir(dirname($fullPath), 0777, true);
		}
		file_put_contents($fullPath, $content);
	}

	/**
	 * Counts the entries on disk whose path equals the given one in any Unicode normalization form.
	 */
	#[Then('the local external storage should contain :count entry/entries named :path')]
	public function theLocalExternalStorageShouldContainEntriesNamed(int $count, string $path): void {
		Assert::assertNotNull($this->localStorageDirectory, 'No local external storage was created');

		$expectedPath = Normalizer::normalize(ltrim($path, '/'), Normalizer::FORM_C);
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($this->localStorageDirectory, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::SELF_FIRST,
		);
		$matches = [];
		foreach ($iterator as $file) {
			$relativePath = substr($file->getPathname(), strlen($this->localStorageDirectory) + 1);
			if (Normalizer::normalize($relativePath, Normalizer::FORM_C) === $expectedPath) {
				$matches[] = $relativePath;
			}
		}

		Assert::assertCount($count, $matches, 'Entries on disk: ' . json_encode($matches));
	}

	/**
	 * @param TableNode $fields
	 */
	#[When('logged in user creates external global storage')]
	public function loggedInUserCreatesExternalGlobalStorage(TableNode $fields): void {
		$this->sendJsonWithRequestTokenAndBasicAuth('POST', '/index.php/apps/files_external/globalstorages', $fields);
		$this->theHTTPStatusCodeShouldBe('201');

		$this->lastExternalStorageData = json_decode($this->response->getBody(), $asAssociativeArray = true);

		$this->storageIds[] = $this->lastExternalStorageData['id'];
	}

	/**
	 * @param TableNode $fields
	 */
	#[When('logged in user updates last external userglobal storage')]
	public function loggedInUserUpdatesLastExternalUserglobalStorage(TableNode $fields): void {
		$this->sendJsonWithRequestTokenAndBasicAuth('PUT', '/index.php/apps/files_external/userglobalstorages/' . $this->lastExternalStorageData['id'], $fields);
		$this->theHTTPStatusCodeShouldBe('200');

		$this->lastExternalStorageData = json_decode($this->response->getBody(), $asAssociativeArray = true);
	}

	/**
	 * @param TableNode $fields
	 */
	#[Then('fields of last external storage match with')]
	public function fieldsOfLastExternalStorageMatchWith(TableNode $fields): void {
		foreach ($fields->getRowsHash() as $expectedField => $expectedValue) {
			if (!array_key_exists($expectedField, $this->lastExternalStorageData)) {
				Assert::fail("$expectedField was not found in response");
			}

			Assert::assertEquals($expectedValue, $this->lastExternalStorageData[$expectedField], "Field '$expectedField' does not match ({$this->lastExternalStorageData[$expectedField]})");
		}
	}

	private function sendJsonWithRequestToken(string $method, string $url, TableNode $fields): void {
		$isFirstField = true;
		$fieldsAsJsonString = '{';
		foreach ($fields->getRowsHash() as $key => $value) {
			$fieldsAsJsonString .= ($isFirstField ? '' : ',') . '"' . $key . '":' . $value;
			$isFirstField = false;
		}
		$fieldsAsJsonString .= '}';

		$body = [
			'headers' => [
				'Content-Type' => 'application/json',
			],
			'body' => $fieldsAsJsonString,
		];
		$this->sendingAToWithRequesttoken($method, $url, $body);
	}

	private function sendJsonWithRequestTokenAndBasicAuth(string $method, string $url, TableNode $fields): void {
		$isFirstField = true;
		$fieldsAsJsonString = '{';
		foreach ($fields->getRowsHash() as $key => $value) {
			$fieldsAsJsonString .= ($isFirstField ? '' : ',') . '"' . $key . '":' . $value;
			$isFirstField = false;
		}
		$fieldsAsJsonString .= '}';

		$body = [
			'headers' => [
				'Content-Type' => 'application/json',
				'Authorization' => 'Basic ' . base64_encode('admin:admin'),
			],
			'body' => $fieldsAsJsonString,
		];
		$this->sendingAToWithRequesttoken($method, $url, $body);
	}
}
