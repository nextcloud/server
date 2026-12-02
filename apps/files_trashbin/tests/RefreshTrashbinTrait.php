<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Tests;

use OCA\Files_Trashbin\Db\TrashMetadataMapper;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCA\Files_Trashbin\Trash\TrashBackend;
use OCA\Files_Trashbin\Trash\TrashListing;
use OCA\Files_Trashbin\Trashbin;
use OCP\Federation\ICloudIdManager;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\IStorage;
use OCP\IUserManager;
use OCP\Server;

/**
 * The trash bin services are shared for the whole test run, so they keep the
 * services they were created with. Tests replacing one of their dependencies,
 * like the time factory or the command bus, need fresh instances.
 */
trait RefreshTrashbinTrait {
	protected Trashbin $trashbin;
	protected TrashMetadataMapper $metadataMapper;
	protected TrashListing $trashListing;

	protected function refreshTrashbin(): void {
		/** @psalm-suppress InternalMethod */
		$container = \OC::$server->getAppContainerForService(Trashbin::class);
		$this->trashbin = $container->resolve(Trashbin::class);
		$this->metadataMapper = $container->get(TrashMetadataMapper::class);
		$this->trashListing = $container->get(TrashListing::class);
		$this->overwriteService(Trashbin::class, $this->trashbin);
		Server::get(ITrashManager::class)->registerBackend(IStorage::class, new TrashBackend(
			$container->get(IRootFolder::class),
			$container->get(IUserManager::class),
			$container->get(ICloudIdManager::class),
			$this->trashbin,
			$this->trashListing,
		));
	}

	protected function restoreTrashbin(): void {
		$this->restoreService(Trashbin::class);
		Server::get(ITrashManager::class)->registerBackend(IStorage::class, Server::get(TrashBackend::class));
	}
}
