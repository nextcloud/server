<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Setup;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use OC\Setup;
use OC\SystemConfig;
use OCP\IBinaryFinder;
use OCP\ITempManager;
use OCP\Server;
use Symfony\Component\Process\Process;
use Test\TestCase;

class ApacheRewriteTest extends TestCase {
	public function testStaticAssetsWithPrettyUrls(): void {
		$apache = Server::get(IBinaryFinder::class)->findBinaryPath('apache2');
		if (!$apache || posix_geteuid() === 0) {
			$this->markTestSkipped('Requires Apache 2 and a non-root user');
		}
		$modules = dirname($apache, 2) . '/lib/apache2/modules';
		if (!is_file($modules . '/mod_rewrite.so')) {
			$this->markTestSkipped('Requires the Debian Apache module layout');
		}

		$tmp = Server::get(ITempManager::class)->getTemporaryFolder();
		$this->assertIsString($tmp);
		$root = $tmp . 'www';
		mkdir($root . '/apps/demo/.private', 0700, true);
		$asset = '/apps/demo/map.bcmap';
		$contents = "map\x00data";
		// Distinct content identifies the selected handler even when both return HTTP 200.
		file_put_contents($root . '/index.php', 'front controller');
		file_put_contents($root . $asset, $contents);
		file_put_contents($root . '/apps/demo/.private/file.json', 'hidden');
		file_put_contents($root . '/apps/demo/internal.php', 'internal');
		$protected = ['/composer.json', '/composer.lock', '/package.json', '/package-lock.json', '/core/shipped.json', '/data/example.txt'];
		mkdir($root . '/core');
		mkdir($root . '/data');
		foreach ($protected as $path) {
			file_put_contents($root . $path, 'private');
		}

		$this->generateHtaccess($root);

		[$server, $address] = $this->configureApache($tmp, $root, $apache, $modules);
		$client = new Client([
			'base_uri' => 'http://' . $address,
			'allow_redirects' => false,
			'http_errors' => false,
			'proxy' => '',
			'timeout' => 5,
		]);
		$server->start();
		try {
			for ($attempt = 0;; $attempt++) {
				try {
					$response = $client->request('GET', $asset . '?v=1');
					break;
				} catch (ConnectException $e) {
					if (!$server->isRunning() || $attempt >= 50) {
						$this->fail($server->getErrorOutput() . $e->getMessage());
					}
					usleep(20_000);
				}
			}
			$this->assertSame(200, $response->getStatusCode());
			$this->assertSame($contents, (string)$response->getBody());
			$head = $client->request('HEAD', $asset);
			$this->assertSame(200, $head->getStatusCode());
			$this->assertSame((string)strlen($contents), $head->getHeaderLine('Content-Length'));

			foreach ([$asset, '/apps/demo'] as $path) {
				$this->assertSame('front controller', (string)$client->request('POST', $path)->getBody(), $path);
			}
			foreach (['/apps/demo', '/apps/demo/missing.bcmap', $asset . '/extra', '/apps/demo/.private/file.json', '/apps/demo/internal.php'] as $path) {
				$this->assertSame('front controller', (string)$client->request('GET', $path)->getBody(), $path);
			}
			foreach ($protected as $path) {
				$this->assertSame(404, $client->request('GET', $path)->getStatusCode(), $path);
				$this->assertSame(404, $client->request('HEAD', $path)->getStatusCode(), $path);
			}
		} finally {
			$server->stop();
		}
	}

	private function generateHtaccess(string $root): void {
		copy(\OC::$SERVERROOT . '/.htaccess', $root . '/.htaccess');
		$config = $this->createMock(SystemConfig::class);
		$config->method('getValue')->willReturnMap([
			['overwrite.cli.url', '', 'http://localhost'],
			['htaccess.RewriteBase', '', '/'],
		]);
		$this->overwriteService(SystemConfig::class, $config);
		$previousRoot = \OC::$SERVERROOT;
		try {
			\OC::$SERVERROOT = $root;
			$this->assertTrue(Setup::updateHtaccess());
		} finally {
			\OC::$SERVERROOT = $previousRoot;
			$this->restoreService(SystemConfig::class);
		}
	}

	/** @return array{Process, string} */
	private function configureApache(string $tmp, string $root, string $apache, string $modules): array {
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$this->assertIsResource($socket);
		$address = stream_socket_get_name($socket, false);
		fclose($socket);
		$this->assertIsString($address);
		file_put_contents($tmp . 'httpd.conf', <<<CONF
			ServerRoot "$tmp"
			LoadModule mpm_event_module "$modules/mod_mpm_event.so"
			LoadModule authz_core_module "$modules/mod_authz_core.so"
			LoadModule alias_module "$modules/mod_alias.so"
			LoadModule rewrite_module "$modules/mod_rewrite.so"
			LoadModule dir_module "$modules/mod_dir.so"
			LoadModule env_module "$modules/mod_env.so"
			Listen $address
			ServerName localhost
			PidFile httpd.pid
			ErrorLog error.log
			DocumentRoot "$root"
			<Directory "$root">
				AllowOverride All
				Options FollowSymLinks
				Require all granted
			</Directory>
			CONF
		);

		$server = new Process([$apache, '-X', '-f', $tmp . 'httpd.conf']);
		return [$server, $address];
	}
}
