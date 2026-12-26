<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCP\AppFramework;

use Closure;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/**
 * Base class for Nextcloud app controllers.
 *
 * Provides subclasses with access to the app ID and current request,
 * and supports registering responders to format controller return values.
 *
 * @since 6.0.0
 */
abstract class Controller {
	/**
	 * @var string
	 * @since 7.0.0
	 */
	protected $appName;

	/**
	 * @var IRequest
	 * @since 6.0.0
	 */
	protected $request;

	/**
	 * @var array<string, Closure>
	 * @since 7.0.0
	 */
	private $responders;

	/**
	 * @param string $appName The app ID
	 * @param IRequest $request The current request
	 * @since 6.0.0
	 * @since 7.0.0 Replaced $app with $appName
	 */
	public function __construct($appName, IRequest $request) {
		$this->appName = $appName;
		$this->request = $request;

		$this->responders = [
			'json' => function ($data) {
				if ($data instanceof DataResponse) {
					$response = new JSONResponse(
						$data->getData(),
						$data->getStatus()
					);
					$dataHeaders = $data->getHeaders();
					$headers = $response->getHeaders();
					// Prefer an explicit Content-Type set on the DataResponse.
					if (isset($dataHeaders['Content-Type'])) {
						unset($headers['Content-Type']);
					}
					$response->setHeaders(array_merge($dataHeaders, $headers));

					if ($data->getETag() !== null) {
						$response->setETag($data->getETag());
					}
					if ($data->getLastModified() !== null) {
						$response->setLastModified($data->getLastModified());
					}
					if ($data->isThrottled()) {
						$response->throttle($data->getThrottleMetadata());
					}

					return $response;
				}

				return new JSONResponse($data);
			}
		];
	}

	/**
	 * Returns the first format in the Accept header for which a responder
	 * is registered.
	 *
	 * Media type parameters and quality weights are not parsed.
	 *
	 * @param string $acceptHeader
	 * @param string $default Format to return if no entry matches
	 * @return string
	 * @since 7.0.0
	 * @since 9.1.0 Added $default
	 * @deprecated 33.0.0 Use {@see IRequest::getFormat()} instead. If the result
	 *                    is not null, check it with {@see isResponderRegistered()}.
	 */
	public function getResponderByHTTPHeader($acceptHeader, $default = 'json') {
		$headers = explode(',', $acceptHeader);

		foreach ($headers as $header) {
			$header = strtolower(trim($header));

			$responder = str_replace('application/', '', $header);

			if (array_key_exists($responder, $this->responders)) {
				return $responder;
			}
		}

		return $default;
	}

	/**
	 * Registers a responder for the specified format, replacing any existing
	 * responder for that format.
	 *
	 * @param string $format The response format
	 * @param Closure $responder A callback that receives the controller's
	 *                           return value and returns a {@see Response}
	 * @since 7.0.0
	 */
	protected function registerResponder($format, Closure $responder) {
		$this->responders[$format] = $responder;
	}

	/**
	 * Builds a response using the responder registered for the specified format.
	 *
	 * @param mixed $response A {@see DataResponse} instance or raw controller return value
	 * @param string $format The response format
	 * @return Response
	 * @throws \DomainException If no responder is registered for the format
	 * @since 7.0.0
	 */
	public function buildResponse($response, $format = 'json') {
		if (array_key_exists($format, $this->responders)) {
			$responder = $this->responders[$format];

			return $responder($response);
		}
		throw new \DomainException('No responder registered for format '
			. $format . '!');
	}

	/**
	 * Checks whether a responder is registered for the specified format.
	 *
	 * @param string $responder The response format, e.g. 'json'
	 * @since 33.0.0
	 */
	public function isResponderRegistered(string $responder): bool {
		return isset($this->responders[$responder]);
	}
}
