<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_External\Tests;

use OCA\Files_External\ConfigLexicon;
use OCP\Config\Lexicon\Preset;
use OCP\Config\Lexicon\Strictness;
use OCP\Config\ValueType;

class ConfigLexiconTest extends \Test\TestCase {
	public function testUserCertificateScanIsDeclaredAsString(): void {
		$lexicon = new ConfigLexicon();
		$this->assertSame(Strictness::NOTICE, $lexicon->getStrictness());

		$entries = [];
		foreach ($lexicon->getAppConfigs() as $entry) {
			$entries[$entry->getKey()] = $entry;
		}
		$this->assertArrayHasKey(ConfigLexicon::USER_CERTIFICATE_SCAN, $entries);

		$entry = $entries[ConfigLexicon::USER_CERTIFICATE_SCAN];
		$this->assertSame(ValueType::STRING, $entry->getValueType());
		$this->assertSame('', $entry->getDefault(Preset::SMALL));
		$this->assertSame([], $lexicon->getUserConfigs());
	}
}
