<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCP\AppFramework\Http;

use OCP\AppFramework\Http;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Constants;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Base class for HTTP responses returned by controllers.
 *
 * Provides support for setting the HTTP status code, headers and cookies.
 * Use this class directly to return a response without a body, or extend
 * it to implement specialized response types.
 *
 * @since 6.0.0
 * @template-covariant S of Http::STATUS_*
 * @template-covariant H of array<string, mixed>
 */
class Response {
	/** @var H Explicitly set headers, excluding generated defaults */
	private $headers;

	/** @var array Cookies keyed by name */
	private $cookies = [];

	/** @var S HTTP status */
	private $status;

	/** @var \DateTime|null */
	private $lastModified;

	/** @var string|null */
	private $ETag;

	/** @var EmptyContentSecurityPolicy|null */
	private $contentSecurityPolicy = null;

	/** @var EmptyFeaturePolicy|null */
	private $featurePolicy;

	/** @var bool */
	private $throttled = false;

	private bool $flushEarly = false;

	/** @var array */
	private $throttleMetadata = [];

	/**
	 * @param S $status The HTTP status code
	 * @param H $headers Additional response headers
	 * @since 17.0.0
	 */
	public function __construct(int $status = Http::STATUS_OK, array $headers = []) {
		$this->setStatus($status);
		$this->setHeaders($headers);
	}

	/**
	 * Sets the Cache-Control and Expires headers for the response.
	 *
	 * @param int $cacheSeconds How long the response stays fresh, in seconds.
	 *                          A non-positive value disables storage and removes Expires.
	 * @param bool $public Allow shared caches to store the response
	 * @param bool $immutable Indicate that the response will not change while fresh
	 * @return $this
	 * @since 6.0.0
	 * @since 7.0.0 Added return value
	 */
	public function cacheFor(int $cacheSeconds, bool $public = false, bool $immutable = false) {
		if ($cacheSeconds > 0) {
			$cacheStore = $public ? 'public' : 'private';
			$this->addHeader('Cache-Control', sprintf('%s, max-age=%s, %s', $cacheStore, $cacheSeconds, ($immutable ? 'immutable' : 'must-revalidate')));

			$expires = new \DateTime();
			$time = \OCP\Server::get(ITimeFactory::class);
			$expires->setTimestamp($time->getTime());
			$expires->add(new \DateInterval('PT' . $cacheSeconds . 'S'));
			$this->addHeader('Expires', $expires->format(Constants::DATE_RFC7231));
		} else {
			$this->addHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
			unset($this->headers['Expires']);
		}

		return $this;
	}

	/**
	 * Adds a cookie or replaces one with the same name.
	 *
	 * @param string $name The cookie name
	 * @param string $value The cookie value
	 * @param \DateTime|null $expireDate Expiration date, or null for a session cookie
	 * @param string $sameSite The SameSite attribute: Lax, Strict or None
	 * @return $this
	 * @since 8.0.0
	 */
	public function addCookie($name, $value, ?\DateTime $expireDate = null, $sameSite = 'Lax') {
		$this->cookies[$name] = ['value' => $value, 'expireDate' => $expireDate, 'sameSite' => $sameSite];

		return $this;
	}

	/**
	 * Replaces all cookies on the response.
	 *
	 * @param array $cookies Cookies keyed by name, e.g.
	 *                       `['foo' => ['value' => 'bar', 'expireDate' => null, 'sameSite' => 'Lax']]`
	 * @return $this
	 * @since 8.0.0
	 */
	public function setCookies(array $cookies) {
		$this->cookies = $cookies;

		return $this;
	}

	/**
	 * Instructs the client to remove the specified cookie.
	 *
	 * This does not invalidate any associated server-side state.
	 *
	 * @param string $name The cookie name
	 * @return $this
	 * @since 8.0.0
	 */
	public function invalidateCookie($name) {
		// PHP's setcookie() also sets Max-Age=0 for past expiration dates.
		$this->addCookie($name, 'expired', new \DateTime('1971-01-01 00:00'));

		return $this;
	}

	/**
	 * Instructs the client to remove the specified cookies.
	 *
	 * @param array $cookieNames Names of the cookies to remove
	 * @return $this
	 * @since 8.0.0
	 */
	public function invalidateCookies(array $cookieNames) {
		foreach ($cookieNames as $cookieName) {
			$this->invalidateCookie($cookieName);
		}

		return $this;
	}

	/**
	 * @return array Response cookies keyed by name
	 * @since 8.0.0
	 */
	public function getCookies() {
		return $this->cookies;
	}

	/**
	 * Sets a response header or replaces the value stored under the same key.
	 *
	 * Header names are trimmed but matched case-sensitively.
	 *
	 * @param string $name The HTTP header name
	 * @param string|null $value The header value, or null to remove an explicitly
	 *                           set header. A framework-provided default may still
	 *                           appear in {@see getHeaders()}.
	 * @return $this
	 * @since 6.0.0
	 * @since 7.0.0 Added return value
	 */
	public function addHeader($name, $value) {
		// Trim whitespace so security header checks can match the name reliably.
		// FIXME: Match header names case-insensitively as required by HTTP.
		$name = trim($name);

		if ($this->status === Http::STATUS_NOT_MODIFIED
			&& stripos($name, 'x-') === 0) {
			/** @var IConfig $config */
			$config = \OCP\Server::get(IConfig::class);

			if ($config->getSystemValueBool('debug', false)) {
				\OCP\Server::get(LoggerInterface::class)->error('Setting custom header on a 304 is not supported (Header: {header})', [
					'header' => $name,
				]);
			}
		}

		if (is_null($value)) {
			unset($this->headers[$name]);
		} else {
			$this->headers[$name] = $value;
		}

		return $this;
	}

	/**
	 * Replaces all explicitly set headers. Use {@see addHeader()} to change one.
	 *
	 * @template NewH as array<string, mixed>
	 * @param NewH $headers Header values keyed by name
	 * @psalm-this-out static<S, NewH>
	 * @return static
	 * @since 8.0.0
	 */
	public function setHeaders(array $headers): static {
		/** @psalm-suppress InvalidPropertyAssignmentValue Expected due to @psalm-this-out */
		$this->headers = $headers;

		return $this;
	}

	/**
	 * Returns response headers, including those added automatically
	 * by the framework. Explicitly set headers take precedence when the
	 * keys match exactly.
	 *
	 * The framework derives Last-Modified and ETag from the corresponding
	 * response properties and includes X-User-Id for authenticated users.
	 *
	 * @return array{
	 *     X-Request-Id: string,
	 *     Cache-Control: string,
	 *     Content-Security-Policy: string,
	 *     Feature-Policy: string,
	 *     X-Robots-Tag: string,
	 *     Last-Modified?: string,
	 *     ETag?: string,
	 *     X-User-Id?: string,
	 *     ...H
	 * }
	 * @since 6.0.0
	 */
	public function getHeaders() {
		/** @var IRequest $request */
		/**
		 * @psalm-suppress UndefinedClass
		 */
		$request = Server::get(IRequest::class);
		$mergeWith = [
			'X-Request-Id' => $request->getId(),
			'Cache-Control' => 'no-cache, no-store, must-revalidate',
			'Content-Security-Policy' => $this->getContentSecurityPolicy()->buildPolicy(),
			'Feature-Policy' => $this->getFeaturePolicy()->buildPolicy(),
			'X-Robots-Tag' => 'noindex, nofollow',
		];

		if ($this->lastModified) {
			$mergeWith['Last-Modified'] = $this->lastModified->format(Constants::DATE_RFC7231);
		}

		if ($this->ETag) {
			$mergeWith['ETag'] = '"' . $this->ETag . '"';
		}

		$userSession = Server::get(IUserSession::class);
		if ($user = $userSession->getUser()) {
			$mergeWith['X-User-Id'] = $user->getUID();
		}

		return array_merge($mergeWith, $this->headers);
	}

	/**
	 * @return string The response body, empty by default
	 * @since 6.0.0
	 */
	public function render() {
		return '';
	}

	/**
	 * @template NewS as int
	 * @param NewS $status The HTTP status code
	 * @psalm-this-out static<NewS, H>
	 * @return static
	 * @since 6.0.0
	 * @since 7.0.0 Added return value
	 */
	public function setStatus($status): static {
		/** @psalm-suppress InvalidPropertyAssignmentValue Expected due to @psalm-this-out */
		$this->status = $status;

		return $this;
	}

	/**
	 * @return S The HTTP status code
	 * @since 6.0.0
	 */
	public function getStatus() {
		return $this->status;
	}

	/**
	 * @param EmptyContentSecurityPolicy $csp The response's content security policy
	 * @psalm-assert EmptyContentSecurityPolicy $this->contentSecurityPolicy
	 * @return $this
	 * @since 8.1.0
	 */
	public function setContentSecurityPolicy(EmptyContentSecurityPolicy $csp) {
		$this->contentSecurityPolicy = $csp;

		return $this;
	}

	/**
	 * Returns the response's content security policy, creating an empty one if needed.
	 *
	 * @return EmptyContentSecurityPolicy
	 * @since 8.1.0
	 */
	public function getContentSecurityPolicy() {
		if ($this->contentSecurityPolicy === null) {
			$this->setContentSecurityPolicy(new EmptyContentSecurityPolicy());
		}

		return $this->contentSecurityPolicy;
	}

	/**
	 * Returns the response's feature policy, creating an empty one if needed.
	 *
	 * @since 17.0.0
	 */
	public function getFeaturePolicy(): EmptyFeaturePolicy {
		if ($this->featurePolicy === null) {
			$this->setFeaturePolicy(new EmptyFeaturePolicy());
		}

		return $this->featurePolicy;
	}

	/**
	 * @psalm-assert EmptyFeaturePolicy $this->featurePolicy
	 * @since 17.0.0
	 */
	public function setFeaturePolicy(EmptyFeaturePolicy $featurePolicy): self {
		$this->featurePolicy = $featurePolicy;

		return $this;
	}

	/**
	 * @psalm-mutation-free
	 * @return string|null The entity tag, or null if not set
	 * @since 6.0.0
	 */
	public function getETag() {
		return $this->ETag;
	}

	/**
	 * @psalm-mutation-free
	 * @return \DateTime|null The last modification time, or null if not set
	 * @since 6.0.0
	 */
	public function getLastModified() {
		return $this->lastModified;
	}

	/**
	 * @param string|null $ETag The entity tag without surrounding quotes,
	 *                          or null to clear it
	 * @return $this
	 * @since 6.0.0
	 * @since 7.0.0 Added return value
	 */
	public function setETag($ETag) {
		$this->ETag = $ETag;

		return $this;
	}

	/**
	 * @param \DateTime|null $lastModified The last modification time,
	 *                                     or null to clear it
	 * @return $this
	 * @since 6.0.0
	 * @since 7.0.0 Added return value
	 */
	public function setLastModified($lastModified) {
		$this->lastModified = $lastModified;

		return $this;
	}

	/**
	 * Marks the response for throttling by the brute-force protection middleware.
	 *
	 * The optional metadata provides additional context about the failed attempt.
	 * For controller methods using {@see Attribute\BruteForceProtection},
	 * the `action` key restricts attempt registration to the matching action.
	 *
	 * Use {@see \OCP\Security\Bruteforce\IThrottler::UNIQUE_ATTEMPT_IDENTIFIER}
	 * to enable deduplication of repeated attempts. The identifier is hashed
	 * before storage. Other metadata may be stored as provided and should
	 * not contain sensitive information.
	 *
	 * @param array{action?: string, unique_attempt_identifier?: string|array, ...} $metadata
	 * @see \OCP\Security\Bruteforce\IThrottler::registerAttempt()
	 * @see \OCP\Security\Bruteforce\IThrottler::registerUniqueAttempt()
	 * @since 12.0.0
	 */
	public function throttle(array $metadata = []) {
		$this->throttled = true;
		$this->throttleMetadata = $metadata;
	}

	/**
	 * @return array Metadata supplied to {@see throttle()}, or an empty array
	 *               if none was supplied
	 * @since 13.0.0
	 */
	public function getThrottleMetadata() {
		return $this->throttleMetadata;
	}

	/**
	 * @return bool Whether the response has been marked for throttling
	 * @since 12.0.0
	 */
	public function isThrottled() {
		return $this->throttled;
	}

	/**
	 * Requests that the response be sent as soon as it is complete, before
	 * PHP finishes processing the request. Enable this only when the
	 * controller leaves work behind that the client does not have to wait for.
	 *
	 * Things to be aware of before enabling this:
	 *
	 * - The session is closed before the response goes out, so anything running
	 *   afterwards can no longer write to it.
	 * - The status code and the body are final at that point. Errors happening
	 *   afterwards can only be logged, never reported to the client.
	 * - Nothing may be written to the output afterwards. The Content-Length
	 *   header may already have been sent.
	 * - The worker of the web server stays occupied until the process really
	 *   ends, so this improves latency but not throughput.
	 * - Administrators can turn this off globally with the `flush_response_early`
	 *   system configuration option.
	 *
	 * @since 36.0.0
	 */
	public function setFlushEarly(bool $flushEarly): void {
		$this->flushEarly = $flushEarly;
	}

	/**
	 * Returns whether early flushing was requested for this response.
	 *
	 * @since 36.0.0
	 */
	public function getFlushEarly(): bool {
		return $this->flushEarly;
	}
}
