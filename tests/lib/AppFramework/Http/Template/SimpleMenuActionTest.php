<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\AppFramework\Http\Template;

use OCP\AppFramework\Http\Template\SimpleMenuAction;
use Test\TestCase;

class SimpleMenuActionTest extends TestCase {
	public function testGetDataWithoutIconSvg(): void {
		$action = new SimpleMenuAction('download', 'Download', 'icon-download', 'https://example.com', 0, '42');

		$this->assertSame([
			'id' => 'download',
			'label' => 'Download',
			'href' => 'https://example.com',
			'icon' => 'icon-download',
			'iconSvg' => null,
			'details' => '42',
		], $action->getData());
	}

	public function testGetDataWithIconSvg(): void {
		$svg = '<svg viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg>';
		$action = (new SimpleMenuAction('download', 'Download', '', 'https://example.com'))
			->setIconSvgInline($svg);

		$this->assertSame($svg, $action->getIconSvgInline());
		$this->assertSame('', $action->getData()['icon']);
		$this->assertSame($svg, $action->getData()['iconSvg']);
	}
}
