<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\Notification;

use OC\Authentication\Token\IProvider;
use OC\Core\BackgroundJobs\CheckCodeIntegrityJob;
use OCP\Authentication\Exceptions\ExpiredTokenException;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Token\IToken;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\IDateTimeZone;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\IAction;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class CoreNotifier implements INotifier {
	public function __construct(
		private IConfig $config,
		private IFactory $factory,
		private IURLGenerator $url,
		private IProvider $tokenProvider,
		private IDateTimeFormatter $dateTimeFormatter,
		private IDateTimeZone $dateTimeZone,
	) {
	}

	/**
	 * Identifier of the notifier, only use [a-z0-9_]
	 *
	 * @return string
	 * @since 17.0.0
	 */
	#[\Override]
	public function getID(): string {
		return 'core';
	}

	/**
	 * Human readable name describing the notifier
	 *
	 * @return string
	 * @since 17.0.0
	 */
	#[\Override]
	public function getName(): string {
		return $this->factory->get('core')->t('Nextcloud Server');
	}

	#[\Override]
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== 'core') {
			throw new UnknownNotificationException();
		}
		$l = $this->factory->get('core', $languageCode);

		if ($notification->getSubject() === 'repair_exposing_links') {
			$notification->setParsedSubject($l->t('Some of your link shares have been removed'));
			$notification->setParsedMessage($l->t('Due to a security bug we had to remove some of your link shares. Please see the link for more information.'));
			$notification->setLink('https://nextcloud.com/security/advisory/?id=NC-SA-2019-003');
			return $notification;
		}

		if ($notification->getSubject() === 'user_limit_reached') {
			$notification->setParsedSubject($l->t('The account limit of this instance is reached.'));
			$notification->setParsedMessage($l->t('Enter your subscription key in the support app in order to increase the account limit. This does also grant you all additional benefits that Nextcloud Enterprise offers and is highly recommended for the operation in companies.'));
			$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath('core', 'places/contacts.svg')));
			$action = $notification->createAction();
			$label = $l->t('Learn more ↗');
			$link = $this->config->getSystemValueString('one-click-instance.link', 'https://nextcloud.com/enterprise/');
			$action->setLabel($label)
				->setParsedLabel($label)
				->setLink($link, IAction::TYPE_WEB)
				->setPrimary(true);
			$notification->addParsedAction($action);
			return $notification;
		}

		if ($notification->getSubject() === 'code_integrity_changed') {
			$sentences = CheckCodeIntegrityJob::formatSummary($l, $notification->getSubjectParameters());
			$sentences[] = $l->t('Review the results in the administration overview.');
			$notification->setParsedSubject($l->t('The code integrity check result has changed'));
			$notification->setParsedMessage(implode("\n", $sentences));
			$notification->setLink($this->url->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => 'overview']));
			$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath('core', 'actions/error.svg')));
			return $notification;
		}

		if ($notification->getSubject() === 'auth_token_expiring' || $notification->getSubject() === 'auth_token_expired') {
			$token = $this->getNotifiedToken($notification);
			if ($notification->getSubject() === 'auth_token_expiring') {
				$expires = (int)($notification->getSubjectParameters()['expires'] ?? 0);
				$timeZone = $this->dateTimeZone->getTimeZone($expires, $notification->getUser());
				$notification->setParsedSubject($l->t('Your app password "%s" expires soon', [$token->getName()]));
				$notification->setParsedMessage($l->t('It stops working on %s. To keep the device connected, log in again from it.', [$this->dateTimeFormatter->formatDateTime($expires, 'long', 'short', $timeZone, $l)]));
			} else {
				$notification->setParsedSubject($l->t('Your app password "%s" has expired', [$token->getName()]));
				$notification->setParsedMessage($l->t('Log in again from the device that used it to reconnect it.'));
			}
			$notification->setLink($this->url->linkToRouteAbsolute('settings.PersonalSettings.index', ['section' => 'security']));
			$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath('core', 'actions/password.svg')));
			return $notification;
		}

		throw new UnknownNotificationException('Invalid subject');
	}

	/**
	 * @throws AlreadyProcessedException when the token was deleted in the meantime
	 */
	private function getNotifiedToken(INotification $notification): IToken {
		try {
			$token = $this->tokenProvider->getTokenById((int)$notification->getObjectId());
		} catch (ExpiredTokenException $e) {
			$token = $e->getToken();
		} catch (InvalidTokenException) {
			throw new AlreadyProcessedException();
		}
		if ($token->getUID() !== $notification->getUser()) {
			throw new AlreadyProcessedException();
		}
		return $token;
	}
}
