<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Files\ObjectStore;

use GuzzleHttp\Psr7\Uri;
use OpenStack\Common\Api\Operation;
use OpenStack\Common\Transport\Utils;
use OpenStack\ObjectStore\v1\Models\StorageObject;

final class SwiftPathObject extends StorageObject {
	#[\Override]
	public function getOperation(array $definition): Operation {
		// SDK reserved expansion treats # and ? in object names as URL delimiters.
		$definition['path'] = str_replace('{+name}', '{name}', $definition['path']);
		return parent::getOperation($definition);
	}

	#[\Override]
	public function getPublicUri(): Uri {
		return Utils::addPaths($this->getHttpBaseUrl(), rawurlencode($this->containerName), self::encodePath($this->name));
	}

	public static function encodePath(string $name): string {
		return str_replace('%2F', '/', rawurlencode($name));
	}

	public function getManifestCopyETag(): string {
		$response = $this->execute($this->api->headObject(), [
			'name' => $this->name,
			'containerName' => $this->containerName,
			'requestOptions' => ['query' => ['multipart-manifest' => 'get']],
		]);
		return trim($response->getHeaderLine('ETag'), '"');
	}
}
