<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Teams;

use OC\AppFramework\Bootstrap\Coordinator;
use OCA\Circles\CirclesManager;
use OCA\Circles\Exceptions\CircleNotFoundException;
use OCA\Circles\Model\Circle;
use OCA\Circles\Model\Member;
use OCA\Circles\Model\Probes\CircleProbe;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Server;
use OCP\Teams\ITeamFolderProvider;
use OCP\Teams\ITeamManager;
use OCP\Teams\ITeamOwnedResourceProvider;
use OCP\Teams\ITeamResourceProvider;
use OCP\Teams\Team;
use OCP\Teams\TeamMemberRole;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

class TeamManager implements ITeamManager {

	/** @var ?ITeamResourceProvider[] */
	private ?array $providers = null;

	public function __construct(
		private Coordinator $bootContext,
		private IURLGenerator $urlGenerator,
		private ?CirclesManager $circlesManager,
		private IUserManager $userManager,
	) {
	}

	/**
	 * @psalm-assert-if-true CirclesManager $this->circlesManager
	 */
	#[\Override]
	public function hasTeamSupport(): bool {
		return $this->circlesManager !== null;
	}

	#[\Override]
	public function getProviders(): array {
		if (!$this->hasTeamSupport()) {
			return [];
		}

		if ($this->providers !== null) {
			return $this->providers;
		}

		$this->providers = [];
		$context = $this->bootContext->getRegistrationContext();
		if ($context === null) {
			return [];
		}

		foreach ($context->getTeamResourceProviders() as $providerRegistration) {
			try {
				/** @var ITeamResourceProvider $provider */
				$provider = Server::get($providerRegistration->getService());
				$this->providers[$provider->getId()] = $provider;
			} catch (NotFoundExceptionInterface|ContainerExceptionInterface $e) {
			}
		}
		return $this->providers;
	}

	#[\Override]
	public function getProvider(string $providerId): ITeamResourceProvider {
		$providers = $this->getProviders();
		if (isset($providers[$providerId])) {
			return $providers[$providerId];
		}

		throw new \RuntimeException('No provider found for id ' . $providerId);
	}

	#[\Override]
	public function getTeamFolderProvider(): ?ITeamFolderProvider {
		foreach ($this->getProviders() as $provider) {
			if ($provider instanceof ITeamFolderProvider) {
				return $provider;
			}
		}

		return null;
	}

	#[\Override]
	public function getOwningTeamId(string $objectType, string $objectId): ?string {
		foreach ($this->getProviders() as $provider) {
			if (!$provider instanceof ITeamOwnedResourceProvider) {
				continue;
			}

			$teamId = $provider->getOwningTeamId($objectType, $objectId);
			if ($teamId !== null) {
				return $teamId;
			}
		}

		return null;
	}

	#[\Override]
	public function getSharedWith(string $teamId, string $userId): array {
		if (!$this->hasTeamSupport()) {
			return [];
		}

		$probe = new CircleProbe();
		$probe->mustBeMember();

		if ($this->getTeamInternal($teamId, $userId, $probe) === null) {
			return [];
		}

		$resources = [];

		foreach ($this->getProviders() as $provider) {
			array_push($resources, ...$provider->getSharedWith($teamId));
		}

		return array_values($resources);
	}

	#[\Override]
	public function getSharedWithList(array $teams, string $userId, string $resourceId): array {
		if (!$this->hasTeamSupport()) {
			return [];
		}

		$resources = [];
		foreach ($this->getProviders() as $provider) {
			if (method_exists($provider, 'getSharedWithList')) {
				$resources[] = $provider->getSharedWithList($teams, $resourceId);
			} else {
				foreach ($teams as $team) {
					$resources[] = [$team => $provider->getSharedWith($team)];
				}
			}
		}

		return array_merge_recursive(...$resources);
	}

	#[\Override]
	public function getTeamsForResource(string $providerId, string $resourceId, string $userId): array {
		if (!$this->hasTeamSupport()) {
			return [];
		}

		$provider = $this->getProvider($providerId);
		return array_map($this->circleToTeam(...), $this->getTeams($provider->getTeamsForResource($resourceId), $userId));
	}

	private function getTeamInternal(string $teamId, ?string $userId, ?CircleProbe $probe = null): ?Circle {
		if (!$this->hasTeamSupport()) {
			return null;
		}

		if ($userId !== null) {
			$this->circlesManager->startSession($this->circlesManager->getLocalFederatedUser($userId));
		} else {
			$this->circlesManager->startSuperSession();
		}

		try {
			return $this->circlesManager->getCircle($teamId, $probe);
		} catch (CircleNotFoundException) {
			return null;
		}
	}

	/**
	 * Returns a mapping of user id to display name for all members of a given team.
	 *
	 * @return array<string, string> userId => displayName
	 */
	#[\Override]
	public function getMembersOfTeam(string $teamId, ?string $userId): array {
		$team = $this->getTeamInternal($teamId, $userId);
		if ($team === null) {
			return [];
		}
		$members = $team->getInheritedMembers();
		$result = [];
		foreach ($members as $member) {
			$result[$member->getUserId()] = $member->getDisplayName();
		}
		return $result;
	}

	#[\Override]
	public function getLocalMembersOfTeam(string $teamId, ?string $userId): array {
		$team = $this->getTeamInternal($teamId, $userId);
		if ($team === null) {
			return [];
		}
		$members = $team->getInheritedMembers();
		$result = [];
		foreach ($members as $member) {
			if ($member->getUserType() === Member::TYPE_USER && $member->isLocal()) {
				$result[] = $this->userManager->getExistingUser($member->getUserId(), $member->getDisplayName());
			}
		}
		return $result;
	}

	/**
	 * @psalm-suppress UndefinedDocblockClass
	 * @return Circle[]
	 */
	private function getTeams(array $teams, string $userId): array {
		if (!$this->hasTeamSupport()) {
			return [];
		}

		$federatedUser = $this->circlesManager->getFederatedUser($userId, Member::TYPE_USER);
		$this->circlesManager->startSession($federatedUser);
		return $this->circlesManager->getCirclesByIds($teams);
	}

	#[\Override]
	public function getTeamsForUser(string $userId): array {
		if (!$this->hasTeamSupport()) {
			return [];
		}

		$federatedUser = $this->circlesManager->getFederatedUser($userId, Member::TYPE_USER);
		$this->circlesManager->startSession($federatedUser);

		return array_values(array_map($this->circleToTeam(...), $this->circlesManager->probeCircles()));
	}

	#[\Override]
	public function getTeam(string $teamId, ?string $userId = null): ?Team {
		if (!$this->hasTeamSupport()) {
			return null;
		}

		if ($userId !== null) {
			$this->circlesManager->startSession($this->circlesManager->getLocalFederatedUser($userId));
		} else {
			$this->circlesManager->startSuperSession();
		}

		try {
			return $this->circleToTeam($this->circlesManager->getCircle($teamId));
		} catch (CircleNotFoundException) {
			return null;
		}
	}

	#[\Override]
	public function getMemberRole(string $teamId, string $userId): ?TeamMemberRole {
		$probe = new CircleProbe();
		$probe->mustBeMember();

		$circle = $this->getTeamInternal($teamId, $userId, $probe);
		if ($circle === null || !$circle->hasInitiator()) {
			return null;
		}

		return TeamMemberRole::tryFrom($circle->getInitiator()->getLevel());
	}

	private function circleToTeam(Circle $circle): Team {
		return new Team(
			$circle->getSingleId(),
			$circle->getDisplayName(),
			$this->urlGenerator->linkToRouteAbsolute('contacts.contacts.directcircle', ['singleId' => $circle->getSingleId()]),
		);
	}
}
