<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Service;

use GuzzleHttp\Exception\BadResponseException;
use OCA\DAV\Exception\InvalidSyncTokenException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use Sabre\DAV\Xml\Response\MultiStatus;
use Sabre\DAV\Xml\Service as SabreXmlService;
use Sabre\Xml\ParseException;

/**
 * Abstract sync service to sync CalDAV and CardDAV data from federated instances.
 */
abstract class ASyncService {
	/** Maximum number of resources requested in one multiget REPORT */
	protected const int MULTIGET_BATCH_SIZE = 100;

	private ?IClient $client = null;

	public function __construct(
		protected IClientService $clientService,
		protected IConfig $config,
	) {
	}

	private function getClient(): IClient {
		if ($this->client === null) {
			$this->client = $this->clientService->newClient();
		}

		return $this->client;
	}

	protected function prepareUri(string $host, string $path): string {
		/*
		 * The trailing slash is important for merging the uris together.
		 *
		 * $host is stored in oc_trusted_servers.url and usually without a trailing slash.
		 *
		 * Example for a report request
		 *
		 * $host = 'https://server.internal/cloud'
		 * $path = 'remote.php/dav/addressbooks/system/system/system'
		 *
		 * Without the trailing slash, the webroot is missing:
		 * https://server.internal/remote.php/dav/addressbooks/system/system/system
		 *
		 * Example for a download request
		 *
		 * $host = 'https://server.internal/cloud'
		 * $path = '/cloud/remote.php/dav/addressbooks/system/system/system/Database:alice.vcf'
		 *
		 * The response from the remote usually contains the webroot already and must be normalized to:
		 * https://server.internal/cloud/remote.php/dav/addressbooks/system/system/system/Database:alice.vcf
		 */
		$host = rtrim($host, '/') . '/';

		$uri = \GuzzleHttp\Psr7\UriResolver::resolve(
			\GuzzleHttp\Psr7\Utils::uriFor($host),
			\GuzzleHttp\Psr7\Utils::uriFor($path)
		);

		return (string)$uri;
	}

	/**
	 * @return array{response: array<string, array<array-key, mixed>>, token: ?string, truncated: bool}
	 * @throws InvalidSyncTokenException If the remote server rejected the sync token
	 */
	protected function requestSyncReport(
		string $absoluteUrl,
		string $userName,
		string $sharedSecret,
		?string $syncToken,
	): array {
		$client = $this->getClient();

		$options = [
			'auth' => [$userName, $sharedSecret],
			'body' => $this->buildSyncCollectionRequestBody($syncToken),
			'headers' => ['Content-Type' => 'application/xml'],
			'timeout' => $this->config->getSystemValueInt(
				'carddav_sync_request_timeout',
				IClient::DEFAULT_REQUEST_TIMEOUT,
			),
			'verify' => !$this->config->getSystemValue(
				'sharing.federation.allowSelfSignedCertificates',
				false,
			),
		];

		try {
			$response = $client->request(
				'REPORT',
				$absoluteUrl,
				$options,
			);
		} catch (BadResponseException $e) {
			if ($syncToken !== null && $this->isInvalidSyncTokenResponse($e)) {
				throw new InvalidSyncTokenException("Sync token $syncToken was rejected by $absoluteUrl", $e->getCode(), $e);
			}
			throw $e;
		}

		$body = $response->getBody();
		assert(is_string($body));

		return $this->parseMultiStatus($body, $absoluteUrl);
	}

	/**
	 * Fetch the data of several resources of a collection with one multiget REPORT.
	 *
	 * @param list<string> $hrefs Resource hrefs as returned by the sync report
	 * @param string $reportName Report element in clark notation, e.g. {urn:ietf:params:xml:ns:carddav}addressbook-multiget
	 * @param string $dataProperty Data property in clark notation, e.g. {urn:ietf:params:xml:ns:carddav}address-data
	 *
	 * @return array<string, string> Resource data keyed by href, resources the remote did not return are omitted
	 */
	protected function requestMultiGet(
		string $absoluteUrl,
		string $userName,
		string $sharedSecret,
		array $hrefs,
		string $reportName,
		string $dataProperty,
	): array {
		$client = $this->getClient();

		$options = [
			'auth' => [$userName, $sharedSecret],
			'body' => $this->buildMultiGetRequestBody($hrefs, $reportName, $dataProperty),
			'headers' => ['Content-Type' => 'application/xml'],
			'timeout' => $this->config->getSystemValueInt(
				'carddav_sync_request_timeout',
				IClient::DEFAULT_REQUEST_TIMEOUT,
			),
			'verify' => !$this->config->getSystemValue(
				'sharing.federation.allowSelfSignedCertificates',
				false,
			),
		];

		$response = $client->request(
			'REPORT',
			$absoluteUrl,
			$options,
		);

		$body = $response->getBody();
		assert(is_string($body));

		/** @var MultiStatus $multiStatus */
		$multiStatus = (new SabreXmlService())->expect('{DAV:}multistatus', $body);

		$result = [];
		foreach ($multiStatus->getResponses() as $resourceResponse) {
			$data = $resourceResponse->getResponseProperties()[200][$dataProperty] ?? null;
			if (is_string($data)) {
				$result[$resourceResponse->getHref()] = $data;
			}
		}

		return $result;
	}

	/**
	 * Check whether a collection supports a REPORT by reading its supported-report-set.
	 *
	 * @param string $reportName Report element in clark notation, e.g. {urn:ietf:params:xml:ns:carddav}addressbook-multiget
	 */
	protected function requestReportSupport(
		string $absoluteUrl,
		string $userName,
		string $sharedSecret,
		string $reportName,
	): bool {
		$client = $this->getClient();

		$options = [
			'auth' => [$userName, $sharedSecret],
			'body' => '<?xml version="1.0" encoding="UTF-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:supported-report-set/></d:prop></d:propfind>',
			'headers' => ['Content-Type' => 'application/xml', 'Depth' => '0'],
			'timeout' => $this->config->getSystemValueInt(
				'carddav_sync_request_timeout',
				IClient::DEFAULT_REQUEST_TIMEOUT,
			),
			'verify' => !$this->config->getSystemValue(
				'sharing.federation.allowSelfSignedCertificates',
				false,
			),
		];

		$response = $client->request(
			'PROPFIND',
			$absoluteUrl,
			$options,
		);

		$body = $response->getBody();
		assert(is_string($body));

		/** @var MultiStatus $multiStatus */
		$multiStatus = (new SabreXmlService())->expect('{DAV:}multistatus', $body);

		foreach ($multiStatus->getResponses() as $resourceResponse) {
			$supportedReports = $resourceResponse->getResponseProperties()[200]['{DAV:}supported-report-set'] ?? [];
			if (!is_array($supportedReports)) {
				continue;
			}
			foreach ($supportedReports as $supportedReport) {
				foreach ($supportedReport['value'] ?? [] as $report) {
					foreach ($report['value'] ?? [] as $reportType) {
						if (($reportType['name'] ?? null) === $reportName) {
							return true;
						}
					}
				}
			}
		}

		return false;
	}

	/**
	 * RFC 6578 3.2: An expired or unknown sync token is answered with
	 * 403 Forbidden and the DAV:valid-sync-token precondition.
	 */
	private function isInvalidSyncTokenResponse(BadResponseException $e): bool {
		$response = $e->getResponse();
		return $response->getStatusCode() === 403
			&& str_contains((string)$response->getBody(), 'valid-sync-token');
	}

	protected function requestGet(
		string $absoluteUrl,
		string $userName,
		string $sharedSecret,
	): string {
		$client = $this->getClient();

		$options = [
			'auth' => [$userName, $sharedSecret],
			'timeout' => $this->config->getSystemValueInt(
				'carddav_sync_request_timeout',
				IClient::DEFAULT_REQUEST_TIMEOUT,
			),
			'verify' => !$this->config->getSystemValue(
				'sharing.federation.allowSelfSignedCertificates',
				false,
			),
		];

		$response = $client->get(
			$absoluteUrl,
			$options,
		);

		return (string)$response->getBody();
	}

	private function buildSyncCollectionRequestBody(?string $syncToken): string {
		$dom = new \DOMDocument('1.0', 'UTF-8');
		$dom->formatOutput = true;
		$root = $dom->createElementNS('DAV:', 'd:sync-collection');
		$sync = $dom->createElement('d:sync-token', $syncToken ?? '');
		$prop = $dom->createElement('d:prop');
		$cont = $dom->createElement('d:getcontenttype');
		$etag = $dom->createElement('d:getetag');

		$prop->appendChild($cont);
		$prop->appendChild($etag);
		$root->appendChild($sync);
		$root->appendChild($prop);
		$dom->appendChild($root);
		return $dom->saveXML();
	}

	/**
	 * @param list<string> $hrefs
	 */
	private function buildMultiGetRequestBody(array $hrefs, string $reportName, string $dataProperty): string {
		[$reportNamespace, $reportElement] = SabreXmlService::parseClarkNotation($reportName);
		[$dataNamespace, $dataElement] = SabreXmlService::parseClarkNotation($dataProperty);

		$dom = new \DOMDocument('1.0', 'UTF-8');
		$dom->formatOutput = true;
		$root = $dom->createElementNS($reportNamespace, 'r:' . $reportElement);
		$prop = $dom->createElementNS('DAV:', 'd:prop');
		$prop->appendChild($dom->createElementNS('DAV:', 'd:getetag'));
		$prop->appendChild($dom->createElementNS($dataNamespace, 'p:' . $dataElement));
		$root->appendChild($prop);
		foreach ($hrefs as $href) {
			$hrefElement = $dom->createElementNS('DAV:', 'd:href');
			$hrefElement->appendChild($dom->createTextNode($href));
			$root->appendChild($hrefElement);
		}
		$dom->appendChild($root);
		return $dom->saveXML();
	}

	/**
	 * @return array{response: array<string, array<array-key, mixed>>, token: ?string, truncated: bool}
	 * @throws ParseException
	 */
	private function parseMultiStatus(string $body, string $resourceUrl): array {
		/** @var MultiStatus $multiStatus */
		$multiStatus = (new SabreXmlService())->expect('{DAV:}multistatus', $body);

		$result = [];
		$truncated = false;

		foreach ($multiStatus->getResponses() as $response) {
			$href = $response->getHref();
			if ($response->getHttpStatus() === '507' && $this->isResponseForRequestUri($href, $resourceUrl)) {
				$truncated = true;
			} else {
				$result[$response->getHref()] = $response->getResponseProperties();
			}
		}

		return ['response' => $result, 'token' => $multiStatus->getSyncToken(), 'truncated' => $truncated];
	}

	/**
	 * Determines whether the provided response URI corresponds to the given request URI.
	 */
	private function isResponseForRequestUri(string $responseUri, string $requestUri): bool {
		/*
		 * Example response uri:
		 *
		 * /remote.php/dav/addressbooks/system/system/system/
		 * /cloud/remote.php/dav/addressbooks/system/system/system/ (when installed in a subdirectory)
		 *
		 * Example request uri:
		 *
		 * https://foo.bar/remote.php/dav/addressbooks/system/system/system
		 *
		 * References:
		 * https://github.com/nextcloud/3rdparty/blob/e0a509739b13820f0a62ff9cad5d0fede00e76ee/sabre/dav/lib/DAV/Sync/Plugin.php#L172-L174
		 * https://github.com/nextcloud/server/blob/b40acb34a39592070d8455eb91c5364c07928c50/apps/federation/lib/SyncFederationAddressBooks.php#L41
		 */
		return str_ends_with(
			rtrim($requestUri, '/'),
			rtrim($responseUri, '/'),
		);
	}

	/**
	 * Push data to the remote server via HTTP PUT.
	 * Used for creating or updating CalDAV/CardDAV objects.
	 *
	 * @param string $url The absolute URL to PUT to
	 * @param string $username The username for authentication
	 * @param string $token The authentication token/password
	 * @param string $data The data to upload
	 * @param string $contentType The Content-Type header (e.g., 'text/calendar' or 'text/vcard')
	 *
	 * @return string The ETag returned by the server
	 */
	protected function requestPut(
		string $url,
		string $username,
		string $token,
		string $data,
		string $contentType = 'text/calendar; charset=utf-8',
	): string {
		$client = $this->getClient();

		$options = [
			'auth' => [$username, $token],
			'body' => $data,
			'headers' => [
				'Content-Type' => $contentType,
			],
			'verify' => !$this->config->getSystemValue(
				'sharing.federation.allowSelfSignedCertificates',
				false,
			),
		];

		$response = $client->put($url, $options);

		// Extract and return the ETag from the response
		$etag = $response->getHeader('ETag');
		return $etag;
	}

	/**
	 * Delete a resource from the remote server via HTTP DELETE.
	 * Used for deleting CalDAV/CardDAV objects.
	 *
	 * @param string $url The absolute URL to DELETE
	 * @param string $username The username for authentication
	 * @param string $token The authentication token/password
	 */
	protected function requestDelete(
		string $url,
		string $username,
		string $token,
	): void {
		$client = $this->getClient();

		$options = [
			'auth' => [$username, $token],
			'verify' => !$this->config->getSystemValue(
				'sharing.federation.allowSelfSignedCertificates',
				false,
			),
		];

		$client->delete($url, $options);
	}
}
