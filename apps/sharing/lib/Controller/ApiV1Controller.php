<?php

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Sharing\Controller;

use Exception;
use NCU\Sharing\Exception\ShareInvalidException;
use NCU\Sharing\Exception\ShareNotFoundException;
use NCU\Sharing\Exception\ShareOperationForbiddenException;
use NCU\Sharing\ISharingManager;
use NCU\Sharing\ISharingRegistry;
use NCU\Sharing\Permission\ISharePermissionPreset;
use NCU\Sharing\Permission\ISharePermissionType;
use NCU\Sharing\Permission\SharePermission;
use NCU\Sharing\Property\ISharePropertyType;
use NCU\Sharing\Property\ISharePropertyTypeFilter;
use NCU\Sharing\Property\ShareProperty;
use NCU\Sharing\Recipient\IShareRecipientType;
use NCU\Sharing\Recipient\ShareRecipient;
use NCU\Sharing\Share;
use NCU\Sharing\ShareAccessContext;
use NCU\Sharing\ShareState;
use NCU\Sharing\ShareUserStatus;
use NCU\Sharing\Source\IShareSourceType;
use NCU\Sharing\Source\ShareSource;
use OC\AppFramework\Http\PaginationTrait;
use OCA\Sharing\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use RuntimeException;
use ValueError;

// TODO: Add "recipient suggestions" endpoint

/**
 * @psalm-import-type SharingShare from ResponseDefinitions
 * @psalm-import-type SharingRecipient from ResponseDefinitions
 * @psalm-import-type SharingState from ResponseDefinitions
 * @psalm-import-type SharingUserStatus from ResponseDefinitions
 * @psalm-import-type SharingPermissionPreset from ResponseDefinitions
 */
final class ApiV1Controller extends OCSController {
	use PaginationTrait;

	public ShareAccessContext $accessContext;

	public function __construct(
		string $appName,
		IRequest $request,
		IUserSession $userSession,
		private readonly ISharingManager $manager,
		private readonly ISharingRegistry $registry,
		private readonly IFactory $l10nFactory,
		private readonly IURLGenerator $urlGenerator,
		private readonly IUserManager $userManager,
		private readonly IDBConnection $dbConnection,
	) {
		parent::__construct($appName, $request);

		$this->accessContext = new ShareAccessContext($userSession->getUser());
	}

	/**
	 * Search for recipients that can be added to a share.
	 *
	 * @param ?non-empty-list<class-string<IShareRecipientType>> $filterRecipientTypeClasses Type classes of recipients to filter by
	 * @param string $query The query to search for, if the query is empty, recommended recipients will be returned
	 * @param int<1, 100> $limit The maximum number of participants
	 * @param non-negative-int $offset The offset of the participants
	 * @param ?non-empty-string $id If provided, recipients that are already part of the share will not be returned.
	 * @return DataResponse<Http::STATUS_OK, list<SharingRecipient>, array{Link?: string}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: Recipients returned
	 * 400: Invalid recipient search parameters
	 * 404: Share used for filtering existing recipients does not exist
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/recipients')]
	#[UserRateLimit(limit: 60, period: 60)]
	public function searchRecipients(?array $filterRecipientTypeClasses, string $query, int $limit = 10, int $offset = 0, ?string $id = null): DataResponse {
		/** @psalm-suppress DocblockTypeContradiction */
		if ($limit < 1) {
			return new DataResponse('The limit is too low.', Http::STATUS_BAD_REQUEST);
		}

		/** @psalm-suppress DocblockTypeContradiction */
		if ($limit > 100) {
			return new DataResponse('The limit is too high.', Http::STATUS_BAD_REQUEST);
		}

		/** @psalm-suppress DocblockTypeContradiction */
		if ($offset < 0) {
			return new DataResponse('The offset is too low.', Http::STATUS_BAD_REQUEST);
		}

		if (!$this->accessContext->currentUser instanceof IUser) {
			throw new \RuntimeException('No user in session for endpoint that requires authentication');
		}

		try {
			try {
				$this->dbConnection->beginTransaction();
				$forShare = ($id === null) ? null : $this->manager->getShare($this->accessContext, $id);
				$recipients = $this->manager->searchRecipients($this->accessContext, $filterRecipientTypeClasses, $query, $limit, $offset, $forShare);

				$this->dbConnection->commit();

				$headers = $this->buildOffsetNextPageLinkHeader($recipients, [
					'filterRecipientTypeClasses' => $filterRecipientTypeClasses,
					'query' => $query,
					'id' => $id,
				], $limit, $offset);

				return new DataResponse(ShareRecipient::formatMultiple($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $recipients), headers: $headers);
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				throw $exception;
			}
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Generate a new secret.
	 *
	 * @return DataResponse<Http::STATUS_OK, string, array{}>
	 *
	 * 200: Generated secret returned
	 */
	#[PublicPage]
	#[ApiRoute(verb: 'GET', url: '/api/v1/secret')]
	public function generateSecret(): DataResponse {
		return new DataResponse($this->manager->generateSecret());
	}

	/**
	 * Create a new share.
	 *
	 * @return DataResponse<Http::STATUS_CREATED, SharingShare, array{}>
	 *
	 * 201: Share created successfully
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/share')]
	#[UserRateLimit(limit: 30, period: 60)]
	public function createShare(): DataResponse {
		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->createShare($this->accessContext);

				$this->dbConnection->commit();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext), Http::STATUS_CREATED);
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				throw $exception;
			}
		} catch (ShareNotFoundException $shareNotFoundException) {
			throw new RuntimeException($shareNotFoundException->getHint(), $shareNotFoundException->getCode(), $shareNotFoundException);
		}
	}

	/**
	 * Update the state of a share.
	 *
	 * @param non-empty-string $id ID of the share
	 * @param SharingState $state New state of the share
	 * @return DataResponse<Http::STATUS_OK, SharingShare, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: Share state updated successfully
	 * 400: Invalid share state
	 * 403: Updating the share state is not allowed
	 * 404: Share not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/share/{id}/state')]
	#[UserRateLimit(limit: 60, period: 60)]
	public function updateShareState(string $id, string $state): DataResponse {
		try {
			$shareState = ShareState::from($state);
		} catch (ValueError $valueError) {
			return new DataResponse($valueError->getMessage(), Http::STATUS_BAD_REQUEST);
		}

		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$share = $this->manager->updateShareState($this->accessContext, $share, $shareState);
				$this->dbConnection->commit();
				$this->manager->dispatchPendingEvents();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext));
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				$this->manager->discardPendingEvents();
				throw $exception;
			}
		} catch (ShareOperationForbiddenException $shareOperationForbiddenException) {
			return new DataResponse($shareOperationForbiddenException->getHint(), Http::STATUS_FORBIDDEN);
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Update the user status for a share.
	 *
	 * @param non-empty-string $id ID of the share
	 * @param SharingUserStatus $userStatus New user status for the share
	 * @return DataResponse<Http::STATUS_OK, SharingShare, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: User status for share updated successfully
	 * 400: Invalid share user status
	 * 404: Share not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/share/{id}/user-status')]
	#[UserRateLimit(limit: 60, period: 60)]
	public function updateShareUserStatus(string $id, string $userStatus): DataResponse {
		try {
			$shareUserStatus = ShareUserStatus::from($userStatus);
		} catch (ValueError $valueError) {
			return new DataResponse($valueError->getMessage(), Http::STATUS_BAD_REQUEST);
		}

		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$share = $this->manager->updateShareUserStatus($this->accessContext, $share, $shareUserStatus);
				$this->dbConnection->commit();
				$this->manager->dispatchPendingEvents();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext));
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				$this->manager->discardPendingEvents();
				throw $exception;
			}
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Add a new source to a share.
	 *
	 * @param non-empty-string $id ID of the share
	 * @param class-string<IShareSourceType> $class Type class of the source
	 * @param non-empty-string $value Value of the source
	 * @return DataResponse<Http::STATUS_OK, SharingShare, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: Share source added successfully
	 * 400: Invalid share source
	 * 403: Adding the share source is not allowed
	 * 404: Share not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/share/{id}/source')]
	#[UserRateLimit(limit: 60, period: 60)]
	public function addShareSource(string $id, string $class, string $value): DataResponse {
		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$share = $this->manager->addShareSource($this->accessContext, $share, new ShareSource($class, $value));
				$this->dbConnection->commit();
				$this->manager->dispatchPendingEvents();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext));
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				$this->manager->discardPendingEvents();
				throw $exception;
			}
		} catch (ShareInvalidException $shareInvalidException) {
			return new DataResponse($shareInvalidException->getHint(), Http::STATUS_BAD_REQUEST);
		} catch (ShareOperationForbiddenException $shareOperationForbiddenException) {
			return new DataResponse($shareOperationForbiddenException->getHint(), Http::STATUS_FORBIDDEN);
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Remove an existing source from a share.
	 *
	 * @param non-empty-string $id ID of the share
	 * @param class-string<IShareSourceType> $class Type class of the source
	 * @param non-empty-string $value Value of the source
	 * @return DataResponse<Http::STATUS_OK, SharingShare, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: Share source removed successfully
	 * 403: Removing the share source is not allowed
	 * 404: Share not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/share/{id}/source')]
	#[UserRateLimit(limit: 60, period: 60)]
	public function removeShareSource(string $id, string $class, string $value): DataResponse {
		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$share = $this->manager->removeShareSource($this->accessContext, $share, new ShareSource($class, $value));
				$this->dbConnection->commit();
				$this->manager->dispatchPendingEvents();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext));
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				$this->manager->discardPendingEvents();
				throw $exception;
			}
		} catch (ShareOperationForbiddenException $shareOperationForbiddenException) {
			return new DataResponse($shareOperationForbiddenException->getHint(), Http::STATUS_FORBIDDEN);
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Add a new recipient to a share.
	 *
	 * @param non-empty-string $id ID of the share
	 * @param class-string<IShareRecipientType> $class Type class of the recipient
	 * @param non-empty-string $value Value of the recipient
	 * @param ?non-empty-string $instance Instance of the recipient
	 * @return DataResponse<Http::STATUS_OK, SharingShare, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: Share recipient added successfully
	 * 400: Invalid share recipient
	 * 403: Adding the share recipient is not allowed
	 * 404: Share not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/share/{id}/recipient')]
	#[UserRateLimit(limit: 120, period: 60)]
	public function addShareRecipient(string $id, string $class, string $value, ?string $instance): DataResponse {
		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$share = $this->manager->addShareRecipient($this->accessContext, $share, new ShareRecipient($class, $value, $instance));
				$this->dbConnection->commit();
				$this->manager->dispatchPendingEvents();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext));
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				$this->manager->discardPendingEvents();
				throw $exception;
			}
		} catch (ShareInvalidException $shareInvalidException) {
			return new DataResponse($shareInvalidException->getHint(), Http::STATUS_BAD_REQUEST);
		} catch (ShareOperationForbiddenException $shareOperationForbiddenException) {
			return new DataResponse($shareOperationForbiddenException->getHint(), Http::STATUS_FORBIDDEN);
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Remove an existing recipient from a share.
	 *
	 * @param non-empty-string $id ID of the share
	 * @param class-string<IShareRecipientType> $class Type class of the recipient
	 * @param non-empty-string $value Value of the recipient
	 * @param ?non-empty-string $instance Instance of the recipient
	 * @return DataResponse<Http::STATUS_OK, SharingShare, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: Share recipient removed successfully
	 * 403: Removing the share recipient is not allowed
	 * 404: Share not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/share/{id}/recipient')]
	#[UserRateLimit(limit: 120, period: 60)]
	public function removeShareRecipient(string $id, string $class, string $value, ?string $instance): DataResponse {
		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$share = $this->manager->removeShareRecipient($this->accessContext, $share, new ShareRecipient($class, $value, $instance));
				$this->dbConnection->commit();
				$this->manager->dispatchPendingEvents();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext));
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				$this->manager->discardPendingEvents();
				throw $exception;
			}
		} catch (ShareOperationForbiddenException $shareOperationForbiddenException) {
			return new DataResponse($shareOperationForbiddenException->getHint(), Http::STATUS_FORBIDDEN);
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Update the secret of a recipient.
	 *
	 * @param non-empty-string $id ID of the share
	 * @param class-string<IShareRecipientType> $class Type class of the recipient
	 * @param non-empty-string $value Value of the recipient
	 * @param ?non-empty-string $instance Instance of the recipient
	 * @param non-empty-string $secret Secret of the recipient
	 * @return DataResponse<Http::STATUS_OK, SharingShare, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: Share recipient secret updated successfully
	 * 400: Invalid secret
	 * 403: Updating the share recipient secret is not allowed
	 * 404: Share not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/share/{id}/recipient/secret')]
	#[UserRateLimit(limit: 20, period: 60)]
	public function updateShareRecipientSecret(string $id, string $class, string $value, ?string $instance, string $secret): DataResponse {
		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$share = $this->manager->updateShareRecipientSecret($this->accessContext, $share, new ShareRecipient($class, $value, $instance), $secret);
				$this->dbConnection->commit();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext));
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				throw $exception;
			}
		} catch (ShareInvalidException $shareInvalidException) {
			return new DataResponse($shareInvalidException->getHint(), Http::STATUS_BAD_REQUEST);
		} catch (ShareOperationForbiddenException $shareOperationForbiddenException) {
			return new DataResponse($shareOperationForbiddenException->getHint(), Http::STATUS_FORBIDDEN);
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Update a property of a share.
	 *
	 * @param non-empty-string $id ID of the share
	 * @param class-string<ISharePropertyType> $class Type class of the property
	 * @param ?string $value Value of the property
	 * @return DataResponse<Http::STATUS_OK, SharingShare, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: Share property updated successfully
	 * 400: Invalid share property
	 * 403: Updating the share property is not allowed
	 * 404: Share not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/share/{id}/property')]
	#[UserRateLimit(limit: 120, period: 60)]
	public function updateShareProperty(string $id, string $class, ?string $value): DataResponse {
		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$share = $this->manager->updateShareProperty($this->accessContext, $share, new ShareProperty($class, $value));
				$this->dbConnection->commit();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext));
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				throw $exception;
			}
		} catch (ShareInvalidException $shareInvalidException) {
			return new DataResponse($shareInvalidException->getHint(), Http::STATUS_BAD_REQUEST);
		} catch (ShareOperationForbiddenException $shareOperationForbiddenException) {
			return new DataResponse($shareOperationForbiddenException->getHint(), Http::STATUS_FORBIDDEN);
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Update a permission of a share.
	 *
	 * @param non-empty-string $id ID of the share
	 * @param class-string<ISharePermissionType> $class Type class of the permission
	 * @param bool $enabled Enabled state of the permission
	 * @return DataResponse<Http::STATUS_OK, SharingShare, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: Share permission updated successfully
	 * 400: Invalid share permission
	 * 403: Updating the share permission is not allowed
	 * 404: Share not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/share/{id}/permission')]
	#[UserRateLimit(limit: 240, period: 60)]
	public function updateSharePermission(string $id, string $class, bool $enabled): DataResponse {
		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$share = $this->manager->updateSharePermission($this->accessContext, $share, new SharePermission($class, $enabled));
				$this->dbConnection->commit();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext));
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				throw $exception;
			}
		} catch (ShareInvalidException $shareInvalidException) {
			return new DataResponse($shareInvalidException->getHint(), Http::STATUS_BAD_REQUEST);
		} catch (ShareOperationForbiddenException $shareOperationForbiddenException) {
			return new DataResponse($shareOperationForbiddenException->getHint(), Http::STATUS_FORBIDDEN);
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Update a permission for a recipient of a share.
	 *
	 * @param non-empty-string $id ID of the share
	 * @param class-string<IShareRecipientType> $recipientClass Type class of the recipient
	 * @param non-empty-string $recipientValue Value of the recipient
	 * @param ?non-empty-string $recipientInstance Instance of the recipient
	 * @param class-string<ISharePermissionType> $permissionClass Type class of the permission
	 * @param bool $enabled Enabled state of the permission
	 * @return DataResponse<Http::STATUS_OK, SharingShare, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: Share recipient permission updated successfully
	 * 403: Updating the share recipient permission is not allowed
	 * 404: Share not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/share/{id}/recipient/permission')]
	#[UserRateLimit(limit: 240, period: 60)]
	public function updateShareRecipientPermission(string $id, string $recipientClass, string $recipientValue, ?string $recipientInstance, string $permissionClass, bool $enabled): DataResponse {
		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$share = $this->manager->updateShareRecipientPermission($this->accessContext, $share, new ShareRecipient($recipientClass, $recipientValue, $recipientInstance), new SharePermission($permissionClass, $enabled));
				$this->dbConnection->commit();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext));
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				throw $exception;
			}
		} catch (ShareOperationForbiddenException $shareOperationForbiddenException) {
			return new DataResponse($shareOperationForbiddenException->getHint(), Http::STATUS_FORBIDDEN);
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Select a permission preset for a share.
	 *
	 * @param non-empty-string $id ID of the share
	 * @param class-string<ISharePermissionPreset> $permissionPresetClass New permission preset of the share
	 * @return DataResponse<Http::STATUS_OK, SharingShare, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: Share permission preset selected successfully
	 * 400: Invalid share permission preset
	 * 403: Selecting the share permission preset is not allowed
	 * 404: Share not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/share/{id}/permission/preset')]
	#[UserRateLimit(limit: 60, period: 60)]
	public function selectSharePermissionPreset(string $id, string $permissionPresetClass): DataResponse {
		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$share = $this->manager->selectSharePermissionPreset($this->accessContext, $share, $permissionPresetClass);
				$this->dbConnection->commit();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext));
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				throw $exception;
			}
		} catch (ShareOperationForbiddenException $shareOperationForbiddenException) {
			return new DataResponse($shareOperationForbiddenException->getHint(), Http::STATUS_FORBIDDEN);
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Delete a share.
	 *
	 * @param non-empty-string $id ID of the share
	 * @return DataResponse<Http::STATUS_NO_CONTENT, list<empty>, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 204: Share deleted
	 * 403: Deleting the share is not allowed
	 * 404: Share not found
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/share/{id}')]
	#[UserRateLimit(limit: 60, period: 60)]
	public function deleteShare(string $id): DataResponse {
		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare($this->accessContext, $id);
				$this->manager->deleteShare($this->accessContext, $share);
				$this->dbConnection->commit();
				$this->manager->dispatchPendingEvents();
				return new DataResponse([], Http::STATUS_NO_CONTENT);
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				$this->manager->discardPendingEvents();
				throw $exception;
			}
		} catch (ShareNotFoundException $shareNotFoundException) {
			return new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
		} catch (ShareOperationForbiddenException $shareOperationNotAllowedException) {
			return new DataResponse($shareOperationNotAllowedException->getHint(), Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * Get a share.
	 *
	 * @param non-empty-string $id ID of the share
	 * @param ?string $secret Secret of the share
	 * @param array<class-string<IShareRecipientType|ISharePropertyTypeFilter>, mixed> $arguments Arguments for accessing the share
	 * @return DataResponse<Http::STATUS_OK, SharingShare, array{}>|DataResponse<Http::STATUS_NOT_FOUND, string, array{}>
	 *
	 * 200: Share returned
	 * 404: Share not found
	 */
	#[PublicPage]
	// This should be a GET, but GET doesn't allow a request body which is required for the $arguments.
	#[ApiRoute(verb: 'POST', url: '/api/v1/share/{id}')]
	#[UserRateLimit(limit: 120, period: 60)]
	#[AnonRateLimit(limit: 1, period: 5)]
	#[BruteForceProtection(action: 'getShare')]
	public function getShare(string $id, ?string $secret = null, array $arguments = []): DataResponse {
		try {
			try {
				$this->dbConnection->beginTransaction();

				$share = $this->manager->getShare(new ShareAccessContext($this->accessContext->currentUser, $secret, $arguments, $this->accessContext->overrideChecks), $id);
				$this->dbConnection->commit();
				return new DataResponse($share->format($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext));
			} catch (Exception $exception) {
				$this->dbConnection->rollBack();
				throw $exception;
			}
		} catch (ShareNotFoundException $shareNotFoundException) {
			$response = new DataResponse($shareNotFoundException->getHint(), Http::STATUS_NOT_FOUND);
			// Share might not be found due to the secret being wrong or filtering removing the share due to wrong arguments.
			$response->throttle();
			return $response;
		}
	}

	/**
	 * Get multiple shares.
	 *
	 * @param ?class-string<IShareSourceType> $filterSourceTypeClass Source type class to filter by.
	 * @param ?non-empty-string $filterSourceTypeValue Source type value to filter by.
	 * @param ?SharingState $filterState State to filter by.
	 * @param ?SharingUserStatus $filterUserStatus User status to filter by.
	 * @param ?non-empty-string $lastShareID The ID of the previous share. This is used as an offset and only shares with higher IDs are returned.
	 * @param int<1, 100> $limit The number of shares to return.
	 * @return DataResponse<Http::STATUS_OK, list<SharingShare>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, string, array{}>
	 *
	 * 200: Shares returned
	 * 400: Invalid parameters
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/shares')]
	#[UserRateLimit(limit: 240, period: 60)]
	public function getShares(?string $filterSourceTypeClass, ?string $filterSourceTypeValue, ?string $filterState, ?string $filterUserStatus, ?string $lastShareID, int $limit = 100): DataResponse {
		/** @psalm-suppress DocblockTypeContradiction */
		if ($limit < 1) {
			return new DataResponse('The limit is too low.', Http::STATUS_BAD_REQUEST);
		}

		/** @psalm-suppress DocblockTypeContradiction */
		if ($limit > 100) {
			return new DataResponse('The limit is too high.', Http::STATUS_BAD_REQUEST);
		}

		/** @psalm-suppress TypeDoesNotContainType */
		if ($filterSourceTypeValue === '') {
			return new DataResponse('Filter source value is empty.', Http::STATUS_BAD_REQUEST);
		}

		if ($filterSourceTypeClass && !isset($this->registry->getSourceTypes()[$filterSourceTypeClass])) {
			return new DataResponse('The filter source type is not registered: ' . $filterSourceTypeClass, Http::STATUS_BAD_REQUEST);
		}

		if ($filterState !== null) {
			try {
				$filterState = ShareState::from($filterState);
			} catch (ValueError $valueError) {
				return new DataResponse($valueError->getMessage(), Http::STATUS_BAD_REQUEST);
			}
		}

		if ($filterUserStatus !== null) {
			try {
				$filterUserStatus = ShareUserStatus::from($filterUserStatus);
			} catch (ValueError $valueError) {
				return new DataResponse($valueError->getMessage(), Http::STATUS_BAD_REQUEST);
			}
		}

		try {
			$this->dbConnection->beginTransaction();

			$shares = $this->manager->getShares($this->accessContext, $filterSourceTypeClass, $filterSourceTypeValue, $filterState, $filterUserStatus, $lastShareID, $limit);
			$this->dbConnection->commit();
			return new DataResponse(Share::formatMultiple($this->registry, $this->l10nFactory, $this->urlGenerator, $this->userManager, $this->accessContext, $shares));
		} catch (Exception $exception) {
			$this->dbConnection->rollBack();
			throw $exception;
		}
	}
}
