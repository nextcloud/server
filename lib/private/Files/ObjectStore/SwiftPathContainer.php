<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Files\ObjectStore;

use OpenStack\Common\Resource\ResourceInterface;
use OpenStack\ObjectStore\v1\Models\Container;
use OpenStack\ObjectStore\v1\Models\StorageObject;
use OpenStack\ObjectStore\v1\Service;

final class SwiftPathContainer extends Container {
	#[\Override]
	protected function getService(): Service {
		// The SDK derives this class from the model's namespace.
		return new Service($this->client, $this->api);
	}

	#[\Override]
	public function model(string $class, $data = null): ResourceInterface {
		return parent::model($class === StorageObject::class ? SwiftPathObject::class : $class, $data);
	}
}
