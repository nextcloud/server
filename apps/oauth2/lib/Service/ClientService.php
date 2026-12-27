<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH
 * SPDX-FileContributor: Carl Schwan
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\OAuth2\Service;

use OC\Authentication\Token\IProvider as IAuthTokenProvider;
use OCA\OAuth2\Db\AccessTokenMapper;
use OCA\OAuth2\Db\Client;
use OCA\OAuth2\Db\ClientMapper;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Exceptions\WipeTokenException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

final readonly class ClientService {
	public const string validChars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

	public function __construct(
		private ISecureRandom $secureRandom,
		private ICrypto $crypto,
		private ClientMapper $clientMapper,
		private IUserManager $userManager,
		private IAuthTokenProvider $tokenProvider,
		private LoggerInterface $logger,
		private AccessTokenMapper $accessTokenMapper,
		private IEventDispatcher $eventDispatcher,
	) {
	}

	/**
	 * @param non-empty-string $name
	 * @param non-empty-string $redirectUri
	 * @return array{
	 *     id: int,
	 *     name: string,
	 *     redirectUri: string,
	 *     clientId: string,
	 *     clientSecret: string,
	 * }
	 */
	public function addClient(string $name, string $redirectUri): array {
		$client = new Client();
		$client->name = $name;
		$client->redirectUri = $redirectUri;

		$secret = $this->secureRandom->generate(64, self::validChars);
		$hashedSecret = bin2hex($this->crypto->calculateHMAC($secret));
		$client->secret = $hashedSecret;
		$client->clientIdentifier = $this->secureRandom->generate(64, self::validChars);
		$client = $this->clientMapper->insert($client);

		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'OAuth2 client with ID "%s" and name "%s" was created with redirect URI "%s"',
			['clientId' => $client->id, 'clientName' => $client->name, 'redirectUri' => $client->redirectUri],
			false,
			'oauth2.client.created',
		));

		return [
			'id' => $client->id,
			'name' => $client->name,
			'redirectUri' => $client->redirectUri,
			'clientId' => $client->clientIdentifier,
			'clientSecret' => $secret,
		];
	}

	public function deleteClient(int $id): void {
		$client = $this->clientMapper->getByUid($id);

		$this->userManager->callForSeenUsers(function (IUser $user) use ($client): void {
			// Skip tokens that are marked for remote wipe so revoking the
			// OAuth2 client does not silently cancel a pending wipe.
			$tokens = $this->tokenProvider->getAllTokensByUser($user->getUID());
			foreach ($tokens as $token) {
				if ($token->getName() !== $client->name) {
					continue;
				}

				try {
					$this->tokenProvider->getTokenById($token->getId());
				} catch (WipeTokenException) {
					$this->logger->info('Preserving token {tokenId} of user {uid}: marked for remote wipe, OAuth2 client revoke would cancel the wipe.', [
						'tokenId' => $token->getId(),
						'uid' => $user->getUID(),
					]);
					continue;
				} catch (InvalidTokenException) {
					// Token already invalid; let invalidateTokenById handle it.
				}

				$this->tokenProvider->invalidateTokenById($user->getUID(), $token->getId());
			}
		});

		$this->accessTokenMapper->deleteByClientId($id);
		$this->clientMapper->delete($client);

		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'OAuth2 client with ID "%s" and name "%s" was deleted',
			['clientId' => $id, 'clientName' => $client->name],
			false,
			'oauth2.client.deleted',
		));
	}
}
