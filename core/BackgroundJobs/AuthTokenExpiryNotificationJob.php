<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 John Molakvoæ <skjnldsv@protonmail.com>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\BackgroundJobs;

use OC\Authentication\Token\PublicKeyTokenMapper;
use OC\Core\AppInfo\ConfigLexicon;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Config\IUserConfig;
use OCP\Config\ValueType;
use OCP\Notification\IManager as INotificationManager;

/**
 * Warns users 7 days and 24 hours before an app password reaches the hard
 * expiration date set by token_auth_max_lifetime, and once it has expired.
 * The last notice sent per token is kept in the user config, so missed runs
 * still send the current one and nothing is sent twice.
 */
class AuthTokenExpiryNotificationJob extends TimedJob {
	public const NOTIFICATION_OBJECT_TYPE = 'auth_token';
	public const STAGE_WEEK = 'week';
	public const STAGE_DAY = 'day';
	public const STAGE_EXPIRED = 'expired';

	private const WEEK = 7 * 24 * 60 * 60;
	private const DAY = 24 * 60 * 60;

	public function __construct(
		ITimeFactory $time,
		private readonly PublicKeyTokenMapper $mapper,
		private readonly IUserConfig $userConfig,
		private readonly INotificationManager $notificationManager,
	) {
		parent::__construct($time);

		$this->setInterval(60 * 60);
		$this->setAllowParallelRuns(false);
	}

	#[\Override]
	protected function run($argument): void {
		$now = $this->time->getTime();

		/** @var array<string, array<int, int>> $tokensByUser user id => token id => hard expiration date */
		$tokensByUser = [];
		foreach ($this->mapper->getMaxExpiresBefore($now + self::WEEK) as $token) {
			$tokensByUser[$token['uid']][$token['id']] = $token['maxExpires'];
		}

		/** @var array<string, array<int|string, string>> $notifiedByUser */
		$notifiedByUser = $this->userConfig->getValuesByUsers('core', ConfigLexicon::AUTH_TOKEN_EXPIRY_NOTIFIED, ValueType::ARRAY);

		foreach (array_keys($tokensByUser + $notifiedByUser) as $uid) {
			$uid = (string)$uid;
			$notified = $notifiedByUser[$uid] ?? [];
			$stages = [];
			foreach ($tokensByUser[$uid] ?? [] as $tokenId => $maxExpires) {
				$stages[$tokenId] = $this->getStage($maxExpires - $now);
				if (($notified[$tokenId] ?? null) !== $stages[$tokenId]) {
					$this->notify($uid, $tokenId, $stages[$tokenId], $maxExpires, $now);
				}
			}

			// Tokens that are gone are dropped from the list
			if ($stages === []) {
				$this->userConfig->deleteUserConfig($uid, 'core', ConfigLexicon::AUTH_TOKEN_EXPIRY_NOTIFIED);
			} elseif ($stages != $notified) {
				$this->userConfig->setValueArray($uid, 'core', ConfigLexicon::AUTH_TOKEN_EXPIRY_NOTIFIED, $stages, lazy: true);
			}
		}
	}

	private function getStage(int $remaining): string {
		if ($remaining <= 0) {
			return self::STAGE_EXPIRED;
		}
		return $remaining <= self::DAY ? self::STAGE_DAY : self::STAGE_WEEK;
	}

	private function notify(string $uid, int $tokenId, string $stage, int $maxExpires, int $now): void {
		$notification = $this->notificationManager->createNotification();
		$notification->setApp('core')
			->setUser($uid)
			->setObject(self::NOTIFICATION_OBJECT_TYPE, (string)$tokenId);
		$this->notificationManager->markProcessed($notification);

		$notification->setSubject($stage === self::STAGE_EXPIRED ? 'auth_token_expired' : 'auth_token_expiring', ['expires' => $maxExpires])
			->setDateTime($this->time->getDateTime('@' . $now));
		$this->notificationManager->notify($notification);
	}
}
