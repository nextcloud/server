<?php

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\AppFramework\Http;

use OCP\AppFramework\Http;
use OCP\Files\File;
use OCP\Files\SimpleFS\ISimpleFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\String\UnicodeString;

/**
 * Class FileDisplayResponse
 *
 * @since 11.0.0
 * @template-covariant S of Http::STATUS_*
 * @template-covariant H of array<string, mixed>
 * @template-extends Response<Http::STATUS_*, array<string, mixed>>
 */
class FileDisplayResponse extends Response implements ICallbackResponse {
	private File|ISimpleFile $file;

	/**
	 * FileDisplayResponse constructor.
	 *
	 * @param File|ISimpleFile $file
	 * @param S $statusCode
	 * @param H $headers
	 * @since 11.0.0
	 */
	public function __construct(File|ISimpleFile $file, int $statusCode = Http::STATUS_OK, array $headers = []) {
		parent::__construct($statusCode, $headers);

		$this->file = $file;
		$sanitized = str_replace(['/', '\\'], '-', $file->getName());
		// Symfony throws if the fallback is empty for a non-ASCII name or contains one of these characters
		$fallback = (new UnicodeString($sanitized))->ascii()->replaceMatches('#[^\x20-\x7e]|[%/\\\\]#', '_')->toString() ?: '_';
		$this->addHeader('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $sanitized, $fallback));

		$this->setETag($file->getEtag());
		$lastModified = new \DateTime();
		$lastModified->setTimestamp($file->getMTime());
		$this->setLastModified($lastModified);
	}

	/**
	 * @param IOutput $output
	 * @since 11.0.0
	 */
	#[\Override]
	public function callback(IOutput $output) {
		if ($output->getHttpResponseCode() !== Http::STATUS_NOT_MODIFIED) {
			$file = $this->file instanceof File
				? $this->file->fopen('rb')
				: $this->file->read();

			if ($file === false) {
				$output->setHttpResponseCode(Http::STATUS_NOT_FOUND);
				$output->setOutput('');
				return;
			}

			$output->setHeader('Content-Length: ' . $this->file->getSize());
			$output->setReadfile($file);
		}
	}
}
