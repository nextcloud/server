<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\FilesMetadata\Schema;

use OC\AppFramework\Bootstrap\Coordinator;
use OC\AppFramework\Bootstrap\ServiceRegistration;
use OC\FilesMetadata\Model\FilesMetadata;
use OCP\FilesMetadata\Exceptions\FilesMetadataKeyFormatException;
use OCP\FilesMetadata\Schema\IMetadataSchemaProvider;
use OCP\FilesMetadata\Schema\MetadataField;
use OCP\FilesMetadata\Schema\MetadataFieldOption;
use OCP\FilesMetadata\Schema\MetadataFieldType;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Loads the metadata fields registered by apps
 */
class MetadataSchemaRegistry {
	/** @var array<string, MetadataField> */
	private array $fields = [];

	/** @var ServiceRegistration<IMetadataSchemaProvider>[]|null registrations the fields were loaded from */
	private ?array $registrations = null;

	// Length of oc_files_metadata_index.meta_key, which holds the keys of indexed metadata
	private const INDEX_KEY_COLUMN_LENGTH = 31;

	/** @var array<string, IMetadataSchemaProvider> providers indexed by the key of the fields they own */
	private array $providers = [];

	public function __construct(
		private Coordinator $coordinator,
		private ContainerInterface $container,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array<string, MetadataField> fields indexed by their key
	 */
	public function getFields(): array {
		$context = $this->coordinator->getRegistrationContext();
		if ($context === null) {
			// apps are not registered yet
			return [];
		}

		// apps registered lazily, e.g. on installation, add registrations to the context
		$registrations = $context->getMetadataSchemaProviders();
		if ($registrations === $this->registrations) {
			return $this->fields;
		}

		$fields = [];
		$providers = [];
		foreach ($registrations as $registration) {
			$appId = $registration->getAppId();
			try {
				/** @var IMetadataSchemaProvider $provider */
				$provider = $this->container->get($registration->getService());
				$providerFields = $provider->getFields();
			} catch (Throwable $e) {
				$this->logger->error('Failed to load metadata schema provider ' . $registration->getService(), [
					'app' => $appId,
					'exception' => $e,
				]);
				continue;
			}

			foreach ($providerFields as $field) {
				try {
					$error = $this->validateField($field, $appId, $fields);
				} catch (Throwable $e) {
					$this->logger->error('Ignoring invalid metadata field of provider ' . $registration->getService(), [
						'app' => $appId,
						'exception' => $e,
					]);
					continue;
				}
				if ($error !== null) {
					$this->logger->error('Ignoring metadata field "' . $field->getKey() . '": ' . $error, ['app' => $appId]);
					continue;
				}

				$fields[$field->getKey()] = $field;
				$providers[$field->getKey()] = $provider;
			}
		}

		$this->fields = $fields;
		$this->providers = $providers;
		$this->registrations = $registrations;
		return $this->fields;
	}

	public function getProvider(string $key): ?IMetadataSchemaProvider {
		$this->getFields();
		return $this->providers[$key] ?? null;
	}

	/**
	 * @param array<string, MetadataField> $fields fields already loaded
	 * @return string|null the reason the field is invalid, null if it is valid
	 */
	private function validateField(MetadataField $field, string $appId, array $fields): ?string {
		$key = $field->getKey();
		if ($field->getApp() !== $appId) {
			return 'it must be registered by app "' . $field->getApp() . '"';
		}
		try {
			FilesMetadata::confirmKeyFormat($key);
		} catch (FilesMetadataKeyFormatException $e) {
			return $e->getMessage();
		}
		$prefix = $appId . '-';
		if (!str_starts_with($key, $prefix) || $key === $prefix) {
			return 'it must start with "' . $prefix . '"';
		}
		if (strlen($key) > self::INDEX_KEY_COLUMN_LENGTH) {
			return 'it cannot exceed ' . self::INDEX_KEY_COLUMN_LENGTH . ' characters';
		}
		if (isset($fields[$key])) {
			return 'it is already registered';
		}
		$values = array_map(static fn (MetadataFieldOption $option): string => $option->getValue(), $field->getOptions() ?? []);
		if ($field->getType() !== MetadataFieldType::ENUM) {
			return $values === [] ? null : 'options are only supported for type ' . MetadataFieldType::ENUM->value;
		}
		if ($values === [] || count(array_unique($values)) !== count($values)) {
			return 'options are required for type ' . MetadataFieldType::ENUM->value . ' and their values must be unique';
		}

		return null;
	}
}
