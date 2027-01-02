<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Settings\Tests\Search;

use OCA\Settings\Search\SectionSearch;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\ISearchQuery;
use OCP\Settings\IIconSection;
use OCP\Settings\IManager;
use OCP\Settings\ISettings;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class SectionSearchTest extends TestCase {
	private IManager&MockObject $settingsManager;
	private IGroupManager&MockObject $groupManager;
	private IUser&MockObject $user;
	private SectionSearch $provider;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->settingsManager = $this->createMock(IManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('alice');

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('imagePath')->willReturn('cog.svg');
		$urlGenerator->method('linkToRouteAbsolute')
			->willReturnCallback(static fn (string $route, array $parameters): string => $route . '/' . $parameters['section']);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		$this->provider = new SectionSearch($this->settingsManager, $this->groupManager, $urlGenerator, $l);
	}

	private function createSection(string $id, string $name, string $icon = ''): IIconSection {
		$section = $this->createMock(IIconSection::class);
		$section->method('getID')->willReturn($id);
		$section->method('getName')->willReturn($name);
		$section->method('getIcon')->willReturn($icon);
		return $section;
	}

	private function mockSections(): void {
		$this->settingsManager->method('getPersonalSections')->willReturn([
			10 => [
				$this->createSection('security', 'Security', 'lock.svg'),
				$this->createSection('sharing', 'Share options'),
			],
			20 => [
				$this->createSection('empty-share', 'Share nothing'),
			],
		]);
		$this->settingsManager->method('getAdminSections')->willReturn([
			5 => [
				$this->createSection('server', 'Basic settings'),
				$this->createSection('sharing', 'Sharing'),
			],
		]);
	}

	private function search(string $term): array {
		$query = $this->createMock(ISearchQuery::class);
		$query->method('getTerm')->willReturn($term);

		$result = json_decode(json_encode($this->provider->search($this->user, $query)), true);
		return array_map(
			static fn (array $entry): array => [$entry['title'], $entry['subline'], $entry['resourceUrl'], $entry['icon']],
			$result['entries'],
		);
	}

	public function testSearchAsUser(): void {
		$this->mockSections();
		$this->groupManager->method('isAdmin')->with('alice')->willReturn(false);

		$checkedSections = [];
		$this->settingsManager->method('getPersonalSettings')
			->willReturnCallback(function (string $section) use (&$checkedSections): array {
				$checkedSections[] = $section;
				return $section === 'empty-share' ? [] : [[$this->createMock(ISettings::class)]];
			});
		$this->settingsManager->expects($this->never())->method('getAllowedAdminSettings');

		$this->assertSame([
			['Share options', '', 'settings.PersonalSettings.index/sharing', 'cog.svg'],
		], $this->search('SHAR'));
		$this->assertSame(['sharing', 'empty-share'], $checkedSections);
	}

	public function testSearchAsAdmin(): void {
		$this->mockSections();
		$this->groupManager->method('isAdmin')->with('alice')->willReturn(true);

		$this->settingsManager->method('getPersonalSettings')
			->willReturn([[$this->createMock(ISettings::class)]]);
		$this->settingsManager->expects($this->once())
			->method('getAllowedAdminSettings')
			->with('server', $this->user)
			->willReturn([[$this->createMock(ISettings::class)]]);

		$this->assertSame([
			['Security', 'Personal', 'settings.PersonalSettings.index/security', 'lock.svg'],
		], $this->search('security'));
		$this->assertSame([
			['Basic settings', 'Administration', 'settings.AdminSettings.index/server', 'cog.svg'],
		], $this->search('basic'));
	}

	public function testSearchSkipsAdminSectionsWithoutSettings(): void {
		$this->mockSections();
		$this->groupManager->method('isAdmin')->willReturn(true);
		$this->settingsManager->method('getAllowedAdminSettings')->willReturn([]);

		$this->assertSame([], $this->search('basic'));
	}

	public function testSearchWithoutMatchDoesNotLoadSettings(): void {
		$this->mockSections();
		$this->groupManager->method('isAdmin')->willReturn(true);
		$this->settingsManager->expects($this->never())->method('getPersonalSettings');
		$this->settingsManager->expects($this->never())->method('getAllowedAdminSettings');

		$this->assertSame([], $this->search('report.pdf'));
	}
}
