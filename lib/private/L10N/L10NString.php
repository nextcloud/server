<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\L10N;

use OCP\Server;
use Psr\Log\LoggerInterface;

class L10NString implements \JsonSerializable {
	/**
	 * @param string|string[] $text
	 * @param ?string $source untranslated text to fall back to when $text is a
	 *                        plural identifier and its translation is broken
	 */
	public function __construct(
		protected L10N $l10n,
		protected string|array $text,
		protected array $parameters,
		protected int $count = 1,
		protected ?string $source = null,
	) {
	}

	/**
	 * @return non-empty-string
	 */
	public function __toString(): string {
		$translations = $this->l10n->getTranslations();

		if (!array_key_exists($this->text, $translations)) {
			return $this->format($this->text);
		}

		try {
			return $this->format($translations[$this->text]);
		} catch (\ValueError|\ArgumentCountError $e) {
			Server::get(LoggerInterface::class)->warning('Invalid translation of "{text}" for language {lang}, using the untranslated text', [
				'app' => 'l10n',
				'text' => $this->text,
				'lang' => $this->l10n->getLanguageCode(),
				'exception' => $e,
			]);
			return $this->format($this->source ?? $this->text);
		}
	}

	/**
	 * @param string|string[] $identity
	 * @return non-empty-string
	 */
	private function format(string|array $identity): string {
		$identityTranslator = $this->l10n->getIdentityTranslator();

		// Use the indexed version as per \Symfony\Contracts\Translation\TranslatorInterface
		if (is_array($identity)) {
			$pipeCheck = implode('', $identity);
			if (str_contains($pipeCheck, '|')) {
				return 'Can not use pipe character in translations';
			}

			$identity = implode('|', $identity);
		} elseif (str_contains($identity, '|')) {
			return 'Can not use pipe character in translations';
		}

		$beforeIdentity = $identity;
		$identity = str_replace('%n', '%count%', $identity);

		$parameters = [];
		if ($beforeIdentity !== $identity) {
			$parameters = ['%count%' => $this->count];
		}

		// $count as %count% as per \Symfony\Contracts\Translation\TranslatorInterface
		$text = $identityTranslator->trans($identity, $parameters);

		$text = vsprintf($text, $this->parameters);
		if ($text === '') {
			throw new \RuntimeException('The translated text is empty: ' . $this->text);
		}

		return $text;
	}

	#[\Override]
	public function jsonSerialize(): string {
		return $this->__toString();
	}
}
