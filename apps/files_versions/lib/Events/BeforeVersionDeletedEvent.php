<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Events;

use OCP\AppFramework\Attribute\Dispatchable;
use OCP\AppFramework\Attribute\Listenable;

/**
 * Event dispatched before a version of a file is deleted
 *
 * @since 36.0.0
 */
#[Dispatchable(since: '36.0.0')]
#[Listenable(since: '36.0.0')]
final class BeforeVersionDeletedEvent extends AbstractVersionDeletionEvent {
}
