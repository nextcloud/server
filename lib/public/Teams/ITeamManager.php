<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\Teams;

use OCP\IUser;

/**
 * @since 29.0.0
 */
interface ITeamManager {
	/**
	 * Get all providers that have registered as a team resource provider
	 *
	 * @return ITeamResourceProvider[]
	 * @since 29.0.0
	 */
	public function getProviders(): array;

	/**
	 * Get a specific team resource provider by its id
	 *
	 * @since 29.0.0
	 */
	public function getProvider(string $providerId): ITeamResourceProvider;

	/**
	 * Get the registered provider of exclusive team folders.
	 *
	 * @return ITeamFolderProvider|null Null when no folder provider is enabled.
	 * @since 35.0.0
	 */
	public function getTeamFolderProvider(): ?ITeamFolderProvider;

	/**
	 * Whether the user is a member of the team, including inherited membership.
	 *
	 * @since 36.0.0
	 */
	public function isMemberOfTeam(string $teamId, string $userId): bool;

	/**
	 * Whether the user may manage an app's data or one of its resources in the team.
	 *
	 * The Teams backend decides, so apps do not need to know about team roles.
	 * Per-resource permissions are not supported yet, so a resource currently
	 * gets the same answer as the app's data in the team.
	 *
	 * @param string $appId App that owns the data or resource, the resource provider ID for team resources
	 * @param string|null $resourceId App-local resource ID, or null for the app's data in the team, such as its team app config
	 * @throws \InvalidArgumentException When the app ID is empty or contains ':', or the resource ID is empty
	 * @since 36.0.0
	 */
	public function canManageTeamResource(string $teamId, string $userId, string $appId, ?string $resourceId = null): bool;

	/**
	 * Get a config value an app stores for the team.
	 *
	 * Values are scoped by app, so apps cannot read the settings of the
	 * Teams backend or the config of other apps.
	 *
	 * @return string|null Null when the value is not set or the user is not a member of the team
	 * @throws \InvalidArgumentException When the app ID or key is empty, or the app ID contains ':'
	 * @since 36.0.0
	 */
	public function getTeamAppConfig(string $teamId, string $userId, string $appId, string $key): ?string;

	/**
	 * Set a config value an app stores for the team.
	 *
	 * The Teams backend checks the permission, see {@see self::canManageTeamResource()}.
	 *
	 * @param string|null $value Null removes the value
	 * @throws \InvalidArgumentException When the app ID or key is empty, or the app ID contains ':'
	 * @throws \RuntimeException When the user may not change the app's config or the Teams backend is unavailable
	 * @since 36.0.0
	 */
	public function setTeamAppConfig(string $teamId, string $userId, string $appId, string $key, ?string $value): void;

	/**
	 * Returns all team resources for a given team and user
	 *
	 * @return list<TeamResource>
	 * @since 29.0.0
	 */
	public function getSharedWith(string $teamId, string $userId): array;

	/**
	 * Returns all teams for a given resource and user
	 *
	 * @since 29.0.0
	 */
	public function getTeamsForResource(string $providerId, string $resourceId, string $userId): array;

	/**
	 * Returns all team resources for the given teams, user and resource
	 *
	 * @return array<string, list<TeamResource>>
	 * @since 33.0.0
	 * @since 34.0.0 Added $resourceId param
	 */
	public function getSharedWithList(array $teams, string $userId, string $resourceId): array;

	/**
	 * Returns all teams that a given user is a member of
	 *
	 * @return list<Team>
	 * @since 33.0.0
	 */
	public function getTeamsForUser(string $userId): array;

	/**
	 * Returns a mapping of user ID to display name for all members of a given team.
	 *
	 * @param string $teamId ID of the team whose members are being queried
	 * @param ?string $userId ID of the user from whose point of view the members are being queried
	 *
	 * @return array<string, string> userId => displayName
	 * @since 34.0.0
	 */
	public function getMembersOfTeam(string $teamId, ?string $userId): array;

	/**
	 * Returns all local members of a given team.
	 *
	 * @param string $teamId ID of the team whose members are being queried
	 * @param ?string $userId ID of the user from whose point of view the members are being queried
	 *
	 * @return list<IUser>
	 * @since 36.0.0
	 */
	public function getLocalMembersOfTeam(string $teamId, ?string $userId): array;

	/**
	 * Returns whether the Teams backend is available
	 *
	 * @return bool
	 * @since 34.0.0
	 */
	public function hasTeamSupport(): bool;

	/**
	 * @since 35.0.0
	 */
	public function getTeam(string $teamId, ?string $userId = null): ?Team;
}
