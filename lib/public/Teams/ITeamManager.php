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
	 * Returns the user's effective membership level, including inherited membership.
	 *
	 * Levels are Member (1), Moderator (4), Admin (8), and Owner (9).
	 * Returns null if the user is not a member or the Teams backend is unavailable.
	 * Callers must check access before exposing the result.
	 *
	 * @throws \ValueError if the backend returns an unknown membership level
	 * @since 36.0.0
	 */
	public function getMembershipLevel(string $userId, string $teamId): ?TeamMemberRole;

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
