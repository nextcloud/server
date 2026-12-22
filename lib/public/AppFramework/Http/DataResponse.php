<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCP\AppFramework\Http;

use OCP\AppFramework\Http;

/**
 * A response containing data to be formatted by a controller's responder.
 *
 * Use this class to return data from a controller without specifying
 * the output format. The same data can be rendered in different formats
 * (such as JSON or XML) depending on the requested format and registered
 * responders.
 *
 * @since 8.0.0
 * @template-covariant S of Http::STATUS_*
 * @template-covariant T of mixed
 * @template-covariant H of array<string, mixed>
 * @template-extends Response<Http::STATUS_*, array<string, mixed>>
 */
class DataResponse extends Response {
	/**
	 * @var T
	 */
	protected $data;

	/**
	 * @param T $data The data to format
	 * @param S $statusCode The HTTP status code
	 * @param H $headers Additional response headers
	 * @since 8.0.0
	 */
	public function __construct(mixed $data = [], int $statusCode = Http::STATUS_OK, array $headers = []) {
		parent::__construct($statusCode, $headers);

		$this->data = $data;
	}

	/**
	 * Replaces the response data.
	 *
	 * @psalm-suppress InvalidTemplateParam
	 * @param T $data The new response data
	 * @return $this
	 * @since 8.0.0
	 */
	public function setData($data) {
		$this->data = $data;

		return $this;
	}

	/**
	 * @return T The response data before formatting
	 * @since 8.0.0
	 */
	public function getData() {
		return $this->data;
	}
}
