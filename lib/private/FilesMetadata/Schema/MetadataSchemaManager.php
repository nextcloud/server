<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\FilesMetadata\Schema;

use DateTimeImmutable;
use DateTimeInterface;
use OCP\Actor\Actor;
use OCP\Actor\PrincipalType;
use OCP\App\IAppManager;
use OCP\Files\Node;
use OCP\FilesMetadata\Exceptions\FilesMetadataNotFoundException;
use OCP\FilesMetadata\Exceptions\FilesMetadataValidationException;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\FilesMetadata\Model\IFilesMetadata;
use OCP\FilesMetadata\Model\IMetadataValueWrapper;
use OCP\FilesMetadata\Schema\IMetadataSchemaManager;
use OCP\FilesMetadata\Schema\MetadataField;
use OCP\FilesMetadata\Schema\MetadataFieldType;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Throwable;

class MetadataSchemaManager implements IMetadataSchemaManager {
	// ISO 8601 formats of an instant, the time zone offset is required
	private const DATE_FORMATS = [
		'!Y-m-d\TH:i:sP',
		'!Y-m-d\TH:i:s.uP',
	];

	// Maximum length of values of string fields in characters, all metadata of a file is limited to 100000 bytes of JSON
	private const STRING_FIELD_MAX_LENGTH = 255;

	// Length of oc_files_metadata_index.meta_value_string, which holds indexed string values
	private const INDEX_STRING_COLUMN_LENGTH = 63;

	public function __construct(
		private MetadataSchemaRegistry $registry,
		private IFilesMetadataManager $filesMetadataManager,
		private IAppManager $appManager,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function getFields(): array {
		return array_filter(
			$this->registry->getFields(),
			fn (MetadataField $field): bool => $this->appManager->isEnabledForUser($field->getApp()),
		);
	}

	#[\Override]
	public function setValue(IFilesMetadata $metadata, string $key, mixed $value): void {
		$field = $this->registry->getFields()[$key] ?? null;
		if ($field === null) {
			throw new FilesMetadataNotFoundException('No metadata field registered for "' . $key . '"');
		}
		$storageType = $field->getType()->getStorageType();
		if ($metadata->hasKey($key) && $metadata->getType($key) !== $storageType) {
			throw new FilesMetadataValidationException('Metadata "' . $key . '" already holds a value of type ' . $metadata->getType($key));
		}

		$normalized = match ($field->getType()) {
			MetadataFieldType::STRING => $this->normalizeString($value),
			MetadataFieldType::INT => $this->normalizeInt($value),
			MetadataFieldType::FLOAT => $this->normalizeFloat($value),
			MetadataFieldType::BOOL => $this->normalizeBool($value),
			MetadataFieldType::DATE => $this->normalizeDate($value),
			MetadataFieldType::ENUM => $this->normalizeEnum($field, $value),
		};
		if ($normalized === null) {
			throw new FilesMetadataValidationException('Invalid value for metadata field "' . $key . '" of type ' . $field->getType()->value);
		}
		$index = $metadata->hasKey($key) ? $metadata->isIndex($key) : $this->isKnownIndex($key);
		if ($index && is_string($normalized) && mb_strlen($normalized, 'UTF-8') > self::INDEX_STRING_COLUMN_LENGTH) {
			throw new FilesMetadataValidationException('Value for indexed metadata field "' . $key . '" cannot exceed ' . self::INDEX_STRING_COLUMN_LENGTH . ' characters');
		}

		try {
			$this->registry->getProvider($key)?->validateValue($field, $normalized);
		} catch (FilesMetadataValidationException $e) {
			throw $e;
		} catch (Throwable $e) {
			$this->logger->error('Failed to validate value of metadata field "' . $key . '"', [
				'app' => $field->getApp(),
				'exception' => $e,
			]);
			throw new FilesMetadataValidationException('Could not validate value for metadata field "' . $key . '"', previous: $e);
		}

		match ($storageType) {
			IMetadataValueWrapper::TYPE_STRING => $metadata->setString($key, (string)$normalized, $index),
			IMetadataValueWrapper::TYPE_INT => $metadata->setInt($key, (int)$normalized, $index),
			IMetadataValueWrapper::TYPE_FLOAT => $metadata->setFloat($key, (float)$normalized),
			IMetadataValueWrapper::TYPE_BOOL => $metadata->setBool($key, (bool)$normalized, $index),
		};
	}

	private function isKnownIndex(string $key): bool {
		$known = $this->filesMetadataManager->getKnownMetadata();
		return $known->hasKey($key) && $known->isIndex($key);
	}

	#[\Override]
	public function canRead(string $key, Node $node, ?Actor $actor): bool {
		return $this->checkAccess($key, $node, $actor, false);
	}

	#[\Override]
	public function canEdit(string $key, Node $node, ?Actor $actor): bool {
		return $this->checkAccess($key, $node, $actor, true);
	}

	private function checkAccess(string $key, Node $node, ?Actor $actor, bool $edit): bool {
		$field = $this->registry->getFields()[$key] ?? null;
		$provider = $this->registry->getProvider($key);
		if ($field === null || $provider === null || !$this->isAppAvailable($field->getApp(), $actor)) {
			return false;
		}

		try {
			return $edit
				? $provider->canEdit($field, $node, $actor)
				: $provider->canRead($field, $node, $actor);
		} catch (Throwable $e) {
			$this->logger->error('Failed to check access to metadata field "' . $key . '"', [
				'app' => $field->getApp(),
				'exception' => $e,
			]);
			return false;
		}
	}

	private function isAppAvailable(string $appId, ?Actor $actor): bool {
		$principal = $actor?->principal;
		if ($principal?->type === PrincipalType::User && $principal->origin === null) {
			$user = $this->userManager->get($principal->id);
			return $user !== null && $this->appManager->isEnabledForUser($appId, $user);
		}

		// without a local account there are no groups, so only apps enabled for everyone are available
		return $this->appManager->isEnabledForAnyone($appId) && $this->appManager->getAppRestriction($appId) === [];
	}

	private function normalizeString(mixed $value): ?string {
		return is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value, 'UTF-8') <= self::STRING_FIELD_MAX_LENGTH ? $value : null;
	}

	private function normalizeInt(mixed $value): ?int {
		if (is_int($value)) {
			return $value;
		}

		return is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : null;
	}

	private function normalizeFloat(mixed $value): ?float {
		if (is_int($value) || is_float($value)) {
			$value = (float)$value;
		} elseif (is_string($value)) {
			$value = filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE);
		} else {
			return null;
		}

		return $value !== null && is_finite($value) ? $value : null;
	}

	private function normalizeBool(mixed $value): ?bool {
		return match ($value) {
			true, '1', 'true' => true,
			false, '0', 'false' => false,
			default => null,
		};
	}

	private function normalizeDate(mixed $value): ?int {
		if ($value instanceof DateTimeInterface) {
			return $value->getTimestamp();
		}
		if (is_int($value)) {
			return $value;
		}
		if (!is_string($value)) {
			return null;
		}

		foreach (self::DATE_FORMATS as $format) {
			$date = DateTimeImmutable::createFromFormat($format, $value);
			// out of range parts such as a 13th month are rolled over and only reported as warnings
			$errors = DateTimeImmutable::getLastErrors();
			if ($date !== false && ($errors === false || $errors['warning_count'] === 0)) {
				return $date->getTimestamp();
			}
		}

		return null;
	}

	private function normalizeEnum(MetadataField $field, mixed $value): ?string {
		foreach ($field->getOptions() ?? [] as $option) {
			if ($option->getValue() === $value) {
				return $value;
			}
		}

		return null;
	}
}
