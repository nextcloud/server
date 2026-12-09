<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\Settings\Controller;

use OCA\Settings\Settings\Admin\Mail;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

class MailSettingsController extends Controller {

	/**
	 * @param string $appName
	 * @param IRequest $request
	 * @param IL10N $l10n
	 * @param IConfig $config
	 * @param IUserSession $userSession
	 * @param IURLGenerator $urlGenerator,
	 * @param IMailer $mailer
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private IL10N $l10n,
		private IConfig $config,
		private IUserSession $userSession,
		private IURLGenerator $urlGenerator,
		private IMailer $mailer,
		private LoggerInterface $logger,
		private IEventDispatcher $eventDispatcher,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Sets the email settings
	 */
	#[AuthorizedAdminSetting(settings: Mail::class)]
	#[PasswordConfirmationRequired]
	public function setMailSettings(
		string $mail_domain,
		string $mail_from_address,
		string $mail_smtpmode,
		string $mail_smtpsecure,
		string $mail_smtphost,
		?bool $mail_smtpauth,
		string $mail_smtpport,
		string $mail_sendmailmode,
		?bool $mail_noverify = null,
		string $mail_smime_certificate = '',
		string $mail_smime_key = '',
		string $mail_smime_chain = '',
	): DataResponse {
		$mail_smtpauth = $mail_smtpauth === true;

		if ($mail_smime_certificate === '') {
			// the certificate path is the switch: without it the other S/MIME values are cleared
			$mail_smime_key = '';
			$mail_smime_chain = '';
		} elseif ($mail_smime_key === '') {
			return new DataResponse($this->l10n->t('The S/MIME certificate requires a private key.'), Http::STATUS_BAD_REQUEST);
		}
		foreach ([
			'mail_smime_certificate' => $mail_smime_certificate,
			'mail_smime_key' => $mail_smime_key,
			'mail_smime_chain' => $mail_smime_chain,
		] as $key => $value) {
			if ($value !== '' && !is_readable($value)) {
				return new DataResponse($this->l10n->t('The file "%s" for %s does not exist or is not readable.', [$value, $key]), Http::STATUS_BAD_REQUEST);
			}
		}

		$configs = [
			'mail_domain' => $mail_domain,
			'mail_from_address' => $mail_from_address,
			'mail_smtpmode' => $mail_smtpmode,
			'mail_smtpsecure' => $mail_smtpsecure,
			'mail_smtphost' => $mail_smtphost,
			'mail_smtpauth' => $mail_smtpauth,
			'mail_smtpport' => $mail_smtpport,
			'mail_sendmailmode' => $mail_sendmailmode,
			'mail_smime_certificate' => $mail_smime_certificate,
			'mail_smime_key' => $mail_smime_key,
			'mail_smime_chain' => $mail_smime_chain,
		];
		foreach ($configs as $key => $value) {
			$configs[$key] = empty($value) ? null : $value;
		}

		if ($mail_noverify !== null) {
			$options = $this->config->getSystemValue('mail_smtpstreamoptions', []);
			$options['ssl'] ??= [];
			$options['ssl']['allow_self_signed'] = $mail_noverify;
			$options['ssl']['verify_peer'] = !$mail_noverify;
			$options['ssl']['verify_peer_name'] = !$mail_noverify;
			$configs['mail_smtpstreamoptions'] = $options;
		}

		// Delete passwords from config in case no auth is specified
		if (!$mail_smtpauth) {
			$configs['mail_smtpname'] = null;
			$configs['mail_smtppassword'] = null;
		}

		$this->config->setSystemValues($configs);

		$this->config->setAppValue('core', 'emailTestSuccessful', '0');

		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Mail server settings were changed: mode "%s", host "%s", port "%s", security "%s", from address "%s", domain "%s"',
			[
				'mailSmtpMode' => $mail_smtpmode,
				'mailSmtpHost' => $mail_smtphost,
				'mailSmtpPort' => $mail_smtpport,
				'mailSmtpSecure' => $mail_smtpsecure,
				'mailFromAddress' => $mail_from_address,
				'mailDomain' => $mail_domain,
			],
			false,
			'settings.mail.updated',
		));

		return new DataResponse();
	}

	/**
	 * Store the credentials used for SMTP in the config
	 */
	#[AuthorizedAdminSetting(settings: Mail::class)]
	#[PasswordConfirmationRequired]
	public function storeCredentials(string $mail_smtpname, ?string $mail_smtppassword): DataResponse {
		if ($mail_smtppassword === '********') {
			return new DataResponse($this->l10n->t('Invalid SMTP password.'), Http::STATUS_BAD_REQUEST);
		}

		if ($mail_smtppassword !== null) {
			$this->config->setSystemValue('mail_smtppassword', $mail_smtppassword);
		}
		$this->config->setSystemValue('mail_smtpname', $mail_smtpname);
		$this->config->setAppValue('core', 'emailTestSuccessful', '0');

		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Mail server credentials were changed for SMTP user "%s"',
			['mailSmtpName' => $mail_smtpname],
			false,
			'settings.mail_credentials.updated',
		));

		return new DataResponse();
	}

	/**
	 * Store the passphrase of the S/MIME private key in the config
	 */
	#[AuthorizedAdminSetting(settings: Mail::class)]
	#[PasswordConfirmationRequired]
	public function storeSmimeKeyPassphrase(?string $mail_smime_passphrase): DataResponse {
		if ($mail_smime_passphrase === '********') {
			return new DataResponse($this->l10n->t('Invalid S/MIME key passphrase.'), Http::STATUS_BAD_REQUEST);
		}

		if ($mail_smime_passphrase !== null) {
			$this->config->setSystemValue('mail_smime_passphrase', $mail_smime_passphrase);
		}
		$this->config->setAppValue('core', 'emailTestSuccessful', '0');

		return new DataResponse();
	}

	/**
	 * Send a mail to test the settings
	 * @return DataResponse
	 */
	#[AuthorizedAdminSetting(settings: Mail::class)]
	public function sendTestMail() {
		$email = $this->config->getUserValue($this->userSession->getUser()->getUID(), $this->appName, 'email', '');
		if (!empty($email)) {
			try {
				$displayName = $this->userSession->getUser()->getDisplayName();

				$template = $this->mailer->createEMailTemplate('settings.TestEmail', [
					'displayname' => $displayName,
				]);
				$template->setLanguage($this->l10n->getLanguageCode());

				$template->setSubject($this->l10n->t('Email setting test'));
				$template->addHeader();
				$template->addHeading($this->l10n->t('Well done, %s!', [$displayName]));
				$template->addBodyText($this->l10n->t('If you received this email, the email configuration seems to be correct.'));
				$template->addFooter();

				$message = $this->mailer->createMessage();
				$message->setTo([$email => $displayName]);
				$message->useTemplate($template);
				$errors = $this->mailer->send($message);
				if (!empty($errors)) {
					$this->config->setAppValue('core', 'emailTestSuccessful', '0');
					throw new \RuntimeException($this->l10n->t('Email could not be sent. Check your mail server log'));
				}
				// Store the successful config in the app config
				$this->config->setAppValue('core', 'emailTestSuccessful', '1');
				return new DataResponse();
			} catch (\Exception $e) {
				$this->config->setAppValue('core', 'emailTestSuccessful', '0');
				$this->logger->error('Failed sending test email: ' . $e->getMessage(), ['exception' => $e]);
				return new DataResponse($this->l10n->t('A problem occurred while sending the email. Please revise your settings. (Error: %s)', [$e->getMessage()]), Http::STATUS_BAD_REQUEST);
			}
		}

		$this->config->setAppValue('core', 'emailTestSuccessful', '0');
		$this->logger->error('Failed sending test email: User ' . $this->userSession->getUser()->getUID() . ' has no email address configured in their account settings');
		return new DataResponse($this->l10n->t('You need to set your account email before being able to send test emails. Go to %s for that.', [$this->urlGenerator->linkToRouteAbsolute('settings.PersonalSettings.index')]), Http::STATUS_BAD_REQUEST);
	}
}
