<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Schedule;

use OCA\DAV\AppInfo\Application;
use OCA\DAV\CalDAV\Calendar;
use OCA\DAV\TaskProcessing\SendInvitationsTaskType;
use OCP\IConfig;
use OCP\IUserSession;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\ITip\Message;
use function Sabre\Uri\split;

/**
 * Collects the invitations of a request and sends them in one task after the
 * response, so that saving an event does not wait for the mail server.
 *
 * Created for every DAV request, so other services are only loaded when needed.
 *
 * @psalm-import-type InvitationMessage from InvitationTaskInput
 * @psalm-import-type InvitationData from InvitationTaskInput
 */
class DeferredInvitationsPlugin extends ServerPlugin {
	private ?Server $server = null;
	/** @var list<InvitationMessage> */
	private array $messages = [];
	private ?string $oldObject = null;

	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IUserSession $userSession,
		private readonly IConfig $config,
		private readonly LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function initialize(Server $server): void {
		$this->server = $server;
		$server->on('afterMethod:*', $this->afterMethod(...));
	}

	/**
	 * Whether a task can run right after the response. Otherwise invitations
	 * would wait for the next background job.
	 */
	public function isAvailable(): bool {
		return $this->canFinishRequest()
			&& $this->config->getSystemValueBool('flush_response_early', true)
			&& $this->config->getSystemValueInt('deferred_task_time_limit', 60) > 0;
	}

	protected function canFinishRequest(): bool {
		return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
	}

	public function add(Message $message, ?VCalendar $oldObject): void {
		$this->messages[] = [
			'uid' => (string)$message->uid,
			'component' => (string)$message->component,
			'method' => (string)$message->method,
			'sequence' => (int)$message->sequence,
			'sender' => (string)$message->sender,
			'senderName' => $message->senderName === null ? null : (string)$message->senderName,
			'recipient' => (string)$message->recipient,
			'recipientName' => $message->recipientName === null ? null : (string)$message->recipientName,
			'message' => $message->message->serialize(),
		];
		$this->oldObject = $oldObject?->serialize();
	}

	/**
	 * Only called when the request succeeded, so nothing is sent for an event
	 * that could not be saved
	 */
	private function afterMethod(RequestInterface $request): void {
		if ($this->messages === []) {
			return;
		}

		[$calendarId, $objectUri] = $this->getSavedObject($request);
		$data = [
			'userId' => $this->userSession->getUser()?->getUID(),
			'calendarId' => $calendarId,
			'objectUri' => $objectUri,
			'oldObject' => $this->oldObject,
			'messages' => $this->messages,
		];
		$this->messages = [];
		$this->oldObject = null;

		try {
			$task = new Task(
				SendInvitationsTaskType::ID,
				['invitations' => $this->container->get(InvitationTaskInput::class)->encode($data)],
				Application::APP_ID,
				null,
			);
			$this->container->get(IManager::class)->scheduleTask($task, deferred: true);
		} catch (\Throwable $e) {
			$this->logger->info('Could not defer sending invitations, sending them now', ['exception' => $e]);
			$this->container->get(InvitationSender::class)->send($data);
		}
	}

	/**
	 * @return array{0: ?int, 1: ?string} calendar id and object uri, null when the event was deleted
	 */
	private function getSavedObject(RequestInterface $request): array {
		if ($request->getMethod() !== 'PUT') {
			return [null, null];
		}

		[$calendarPath, $objectUri] = split($request->getPath());
		try {
			$calendar = $this->server?->tree->getNodeForPath((string)$calendarPath);
		} catch (NotFound) {
			return [null, null];
		}

		return $calendar instanceof Calendar ? [$calendar->getResourceId(), $objectUri] : [null, null];
	}
}
