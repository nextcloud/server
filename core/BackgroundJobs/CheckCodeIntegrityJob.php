<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Core\BackgroundJobs;

use OC\Core\AppInfo\ConfigLexicon;
use OC\IntegrityCheck\Checker;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\L10N\IFactory;
use OCP\Mail\Headers\AutoSubmitted;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * Re-runs the code integrity check daily and notifies and emails admins whenever
 * its result differs from the one they were last notified about.
 * Disabled by setting `integrity.check.scheduled` to false.
 */
class CheckCodeIntegrityJob extends TimedJob {
	public const NOTIFICATION_OBJECT_TYPE = 'code_integrity';
	private const MAX_MAILED_FILES = 25;

	public function __construct(
		ITimeFactory $time,
		private readonly Checker $checker,
		private readonly IConfig $config,
		private readonly IAppConfig $appConfig,
		private readonly IGroupManager $groupManager,
		private readonly INotificationManager $notificationManager,
		private readonly IMailer $mailer,
		private readonly IFactory $l10nFactory,
		private readonly IURLGenerator $urlGenerator,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);

		$this->setInterval(24 * 60 * 60);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	#[\Override]
	protected function run($argument): void {
		if (!$this->config->getSystemValueBool('integrity.check.scheduled', true)
			|| !$this->checker->isCodeCheckEnforced()) {
			return;
		}

		$this->checker->runInstanceVerification();
		$results = $this->checker->getResults() ?? [];

		$fingerprint = $this->fingerprint($results);
		$notifiedFingerprint = $this->appConfig->getValueString('core', ConfigLexicon::INTEGRITY_CHECK_NOTIFIED_RESULT, lazy: true);
		if ($fingerprint === $notifiedFingerprint) {
			return;
		}

		if ($notifiedFingerprint !== '') {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp('core')
				->setObject(self::NOTIFICATION_OBJECT_TYPE, $notifiedFingerprint);
			$this->notificationManager->markProcessed($notification);
		}

		if ($fingerprint !== '') {
			$this->notifyAdmins($fingerprint, $this->summarize($results), $this->listFiles($results));
		}

		$this->appConfig->setValueString('core', ConfigLexicon::INTEGRITY_CHECK_NOTIFIED_RESULT, $fingerprint, lazy: true);
	}

	/**
	 * Stable hash of the check result, or an empty string when the check passed
	 */
	private function fingerprint(array $results): string {
		$entries = [];
		foreach ($results as $scope => $scopeResult) {
			foreach ($scopeResult as $type => $details) {
				if ($type === 'EXCEPTION') {
					$entries[] = json_encode([$scope, $type, $details['message'] ?? ''], JSON_THROW_ON_ERROR);
					continue;
				}
				foreach ($details as $file => $hashes) {
					$entries[] = json_encode([$scope, $type, $file, $hashes['current'] ?? ''], JSON_THROW_ON_ERROR);
				}
			}
		}

		if ($entries === []) {
			return '';
		}

		// Scope and file order depend on filesystem iteration order
		sort($entries);
		return hash('sha256', implode("\n", $entries));
	}

	/**
	 * Number of files that failed, and the scopes (core or app ids) whose
	 * signature could not be verified at all
	 *
	 * @return array{files: int, unverified: list<string>}
	 */
	private function summarize(array $results): array {
		$files = 0;
		$unverified = [];
		foreach ($results as $scope => $scopeResult) {
			foreach ($scopeResult as $type => $entries) {
				if ($type === 'EXCEPTION') {
					$unverified[] = (string)$scope;
				} elseif (is_array($entries)) {
					$files += count($entries);
				}
			}
		}
		sort($unverified);
		return ['files' => $files, 'unverified' => $unverified];
	}

	/**
	 * Failed files grouped by result type, modified first, each group sorted
	 * by path. App paths are prefixed with the app id since the checker
	 * reports them relative to the app folder.
	 *
	 * @return array<string, list<string>> paths by result type, without empty groups
	 */
	private function listFiles(array $results): array {
		$files = ['INVALID_HASH' => [], 'FILE_MISSING' => [], 'EXTRA_FILE' => []];
		foreach ($results as $scope => $scopeResult) {
			foreach ($scopeResult as $type => $entries) {
				if (!isset($files[$type])) {
					continue;
				}
				foreach ($entries as $file => $hashes) {
					$files[$type][] = $scope === 'core' ? (string)$file : $scope . '/' . $file;
				}
			}
		}
		foreach ($files as $type => $paths) {
			sort($paths, SORT_STRING);
			$files[$type] = $paths;
		}
		return array_filter($files);
	}

	/**
	 * Human readable sentences for a summary, shared by the notification and the email
	 *
	 * @param array{files?: int, unverified?: list<string>} $summary
	 * @return list<string>
	 */
	public static function formatSummary(IL10N $l, array $summary): array {
		$files = (int)($summary['files'] ?? 0);
		$unverified = $summary['unverified'] ?? [];

		$sentences = [];
		if ($files > 0) {
			$sentences[] = $l->n(
				'%n file does not match the signed release. It may have been modified or added without authorization.',
				'%n files do not match the signed release. They may have been modified or added without authorization.',
				$files,
			);
		}
		if ($unverified !== []) {
			$sentences[] = $l->n(
				'%n component could not be verified because its signature is missing or invalid: %s',
				'%n components could not be verified because their signatures are missing or invalid: %s',
				count($unverified),
				[implode(', ', $unverified)],
			);
		}
		return $sentences;
	}

	/**
	 * @param array{files: int, unverified: list<string>} $summary
	 * @param array<string, list<string>> $files paths by result type
	 */
	private function notifyAdmins(string $fingerprint, array $summary, array $files): void {
		$admins = $this->groupManager->get('admin')?->getUsers() ?? [];
		if ($admins === []) {
			return;
		}

		$notification = $this->notificationManager->createNotification();
		$notification->setApp('core')
			->setDateTime($this->time->getDateTime())
			->setObject(self::NOTIFICATION_OBJECT_TYPE, $fingerprint)
			->setSubject('code_integrity_changed', $summary);

		foreach ($admins as $admin) {
			$notification->setUser($admin->getUID());
			$this->notificationManager->notify($notification);
			$this->sendMail($admin, $summary, $files);
		}
	}

	/**
	 * @param array{files: int, unverified: list<string>} $summary
	 * @param array<string, list<string>> $files paths by result type
	 */
	private function sendMail(IUser $admin, array $summary, array $files): void {
		$email = $admin->getEMailAddress();
		if ($email === null || $email === '') {
			return;
		}

		$l = $this->l10nFactory->get('core', $this->l10nFactory->getUserLanguage($admin));
		$instanceUrl = $this->urlGenerator->getAbsoluteURL('/');
		$instanceHost = parse_url($instanceUrl, PHP_URL_HOST) ?: $instanceUrl;

		$template = $this->mailer->createEMailTemplate('core.CodeIntegrityChanged', $summary);
		$template->setLanguage($l->getLanguageCode());
		$template->setSubject($l->t('The code integrity check result has changed on %s', [$instanceHost]));
		$template->addHeader();
		$template->addHeading($l->t('The code integrity check result has changed'));
		$template->addBodyText($l->t('Instance: %s', [$instanceUrl]));
		foreach (self::formatSummary($l, ['files' => $summary['files']]) as $sentence) {
			$template->addBodyNote($sentence, '', IEMailTemplate::NOTE_WARNING);
		}

		$typeLabels = [
			// TRANSLATORS Heading above a list of files whose content differs from the signed release
			'INVALID_HASH' => $l->t('Modified files'),
			// TRANSLATORS Heading above a list of files that are part of the signed release but do not exist on the server
			'FILE_MISSING' => $l->t('Missing files'),
			// TRANSLATORS Heading above a list of files that exist on the server but are not part of the signed release
			'EXTRA_FILE' => $l->t('Extra files'),
		];
		$listed = 0;
		foreach ($files as $type => $paths) {
			$paths = array_slice($paths, 0, self::MAX_MAILED_FILES - $listed);
			if ($paths === []) {
				break;
			}
			$template->addBodyText($typeLabels[$type]);
			foreach ($paths as $path) {
				$template->addBodyListItem($path, plainMetaInfo: false);
			}
			$listed += count($paths);
		}
		$remaining = $summary['files'] - $listed;
		if ($remaining > 0) {
			$template->addBodyText($l->n('And %n more file.', 'And %n more files.', $remaining));
		}
		foreach (self::formatSummary($l, ['unverified' => $summary['unverified']]) as $sentence) {
			$template->addBodyNote($sentence, '', IEMailTemplate::NOTE_WARNING);
		}
		$template->addBodyButton(
			$l->t('Review integrity check results'),
			$this->urlGenerator->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => 'overview']),
		);
		$template->addFooter();

		$message = $this->mailer->createMessage();
		$message->setTo([$email => $admin->getDisplayName()]);
		$message->useTemplate($template);
		$message->setAutoSubmitted(AutoSubmitted::VALUE_AUTO_GENERATED);

		try {
			$this->mailer->send($message);
		} catch (\Exception $e) {
			$this->logger->error('Could not send code integrity email to ' . $admin->getUID(), ['exception' => $e]);
		}
	}
}
