<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\TaskProcessing;

use OCP\IL10N;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\IInternalTaskType;
use OCP\TaskProcessing\ShapeDescriptor;

class SendInvitationsTaskType implements IInternalTaskType {
	public const string ID = 'dav:send_invitations';

	public function __construct(
		private readonly IL10N $l10n,
	) {
	}

	#[\Override]
	public function getId(): string {
		return self::ID;
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Send calendar invitations');
	}

	#[\Override]
	public function getDescription(): string {
		return $this->l10n->t('Sends the invitation emails of an event after it was saved');
	}

	#[\Override]
	public function getInputShape(): array {
		return [
			'invitations' => new ShapeDescriptor(
				$this->l10n->t('Invitations'),
				$this->l10n->t('The encrypted invitations to send'),
				EShapeType::Text,
			),
		];
	}

	#[\Override]
	public function getOutputShape(): array {
		return [
			'failed' => new ShapeDescriptor(
				$this->l10n->t('Failed invitations'),
				$this->l10n->t('The number of invitations that could not be delivered'),
				EShapeType::Number,
			),
		];
	}
}
