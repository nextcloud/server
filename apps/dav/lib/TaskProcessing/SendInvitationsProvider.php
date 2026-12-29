<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\TaskProcessing;

use OCA\DAV\CalDAV\Schedule\InvitationSender;
use OCA\DAV\CalDAV\Schedule\InvitationTaskInput;
use OCP\IL10N;
use OCP\TaskProcessing\Exception\ProcessingException;
use OCP\TaskProcessing\ISynchronousProvider;
use Psr\Container\ContainerInterface;

class SendInvitationsProvider implements ISynchronousProvider {
	public function __construct(
		private readonly IL10N $l10n,
		private readonly InvitationTaskInput $taskInput,
		private readonly ContainerInterface $container,
	) {
	}

	#[\Override]
	public function getId(): string {
		return 'dav:send_invitations';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Calendar');
	}

	#[\Override]
	public function getTaskTypeId(): string {
		return SendInvitationsTaskType::ID;
	}

	#[\Override]
	public function getExpectedRuntime(): int {
		return 10;
	}

	#[\Override]
	public function getOptionalInputShape(): array {
		return [];
	}

	#[\Override]
	public function getOptionalOutputShape(): array {
		return [];
	}

	#[\Override]
	public function getInputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getInputShapeDefaults(): array {
		return [];
	}

	#[\Override]
	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getOptionalInputShapeDefaults(): array {
		return [];
	}

	#[\Override]
	public function getOutputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function process(?string $userId, array $input, callable $reportProgress): array {
		try {
			$invitations = $this->taskInput->decode((string)$input['invitations']);
		} catch (\Exception $e) {
			throw new ProcessingException('The invitations were not created by this server', previous: $e);
		}

		// Providers are created whenever task types are listed, the sender is only needed here
		return ['failed' => $this->container->get(InvitationSender::class)->send($invitations)];
	}
}
