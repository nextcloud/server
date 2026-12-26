<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FederatedFileSharing\Sharing\Source;

use NCU\Sharing\Source\IShareSourceMetadata;
use NCU\Sharing\Source\IShareSourceTypeRemote;
use NCU\Sharing\Source\ShareSourceMetadata;
use OC\Core\Sharing\Permission\ReshareSharePermissionType;
use OCA\FederatedFileSharing\AppInfo\Application;
use OCA\Files\Sharing\Permission\NodeCreateSharePermissionType;
use OCA\Files\Sharing\Permission\NodeDeleteSharePermissionType;
use OCA\Files\Sharing\Permission\NodeReadSharePermissionType;
use OCA\Files\Sharing\Permission\NodeUpdateSharePermissionType;
use OCA\Files\Sharing\Source\NodeShareSourceType;
use OCA\Sharing\Federation\ShareSourceRemoteMapper;
use OCP\Constants;
use OCP\Files\IFilenameValidator;
use OCP\Interaction\InteractionResource;
use OCP\IUser;
use OCP\L10N\IFactory;
use RuntimeException;

final readonly class RemoteNodeShareSourceType implements IShareSourceTypeRemote {
	public function __construct(
		private ShareSourceRemoteMapper $shareSourceRemoteMapper,
		private IFilenameValidator $filenameValidator,
	) {
	}

	#[\Override]
	public function getDisplayName(IFactory $l10nFactory): string {
		return $l10nFactory->get(Application::APP_ID)->t('Remote file');
	}

	#[\Override]
	public function validateSource(IUser $owner, string $source): bool {
		// remote sources are only accessible by their remote owner
		return false;
	}

	#[\Override]
	public function getSourceMetadata(string $source): ?IShareSourceMetadata {
		return $this->getSourcesMetadata([$source])[$source] ?? null;
	}

	#[\Override]
	public function getSourcesMetadata(array $sources): array {
		$metadata = [];
		foreach ($this->shareSourceRemoteMapper->findBySourceValues(array_values($sources)) as $shareSourceRemote) {
			$metadata[$shareSourceRemote->sourceValue] = new ShareSourceMetadata($shareSourceRemote->name, null);
		}
		// we actually have an `array<int, IShareSourceMetadata>` instead of an `array<non-empty-string, IShareSourceMetadata>` here,
		// but since numeric string array keys are automatically casted to ints anyway they are functionally equivalent
		/** @var array<non-empty-string, IShareSourceMetadata> $metadata */
		return $metadata;
	}

	#[\Override]
	public function getSourceInteractionResource(IUser $user, string $source): InteractionResource {
		throw new RuntimeException('Remote sources can not be shared.');
	}

	#[\Override]
	public function userHasDirectSharingAccessToSource(IUser $user, string $source): bool {
		// local users have no direct access to remote sources (without taking sharing into account)
		return false;
	}

	#[\Override]
	public function getLocalSourceTypeClass(): string {
		return NodeShareSourceType::class;
	}

	#[\Override]
	public function getResourceType(): string {
		return 'file';
	}

	#[\Override]
	public function getPermissions(): array {
		return [
			NodeReadSharePermissionType::class => Constants::PERMISSION_READ,
			NodeUpdateSharePermissionType::class => Constants::PERMISSION_UPDATE,
			NodeCreateSharePermissionType::class => Constants::PERMISSION_CREATE,
			NodeDeleteSharePermissionType::class => Constants::PERMISSION_DELETE,
			ReshareSharePermissionType::class => Constants::PERMISSION_SHARE,
		];
	}

	#[\Override]
	public function isResourceNameValid(string $name): bool {
		return $this->filenameValidator->isFilenameValid($name);
	}
}
