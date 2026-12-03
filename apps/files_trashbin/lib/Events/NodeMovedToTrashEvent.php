<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Trashbin\Events;

use OCP\AppFramework\Attribute\Listenable;
use OCP\Files\Events\Node\AbstractNodesEvent;
use OCP\Files\Node;

/**
 * Dispatched after a file or folder was moved into the trash bin of its owner
 *
 * The source is the no longer existing original node, the target the node in the trash bin.
 *
 * @since 36.0.0
 */
#[Listenable(since: '36.0.0')]
final class NodeMovedToTrashEvent extends AbstractNodesEvent {
	public function __construct(Node $source, Node $target) {
		parent::__construct($source, $target);
	}
}
