<?php

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Test\Authentication\Login;

use OC\Authentication\Login\TwoFactorCommand;
use OC\Authentication\TwoFactorAuth\Manager;
use OCP\IURLGenerator;

class TwoFactorCommandTest extends ALoginTestCommand {
	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->cmd = $this->createInstanceWithMocks(TwoFactorCommand::class);
	}

	public function testNotTwoFactorAuthenticated(): void {
		$data = $this->getLoggedInLoginData();
		$this->getAutoMock(Manager::class)->expects($this->once())
			->method('isTwoFactorAuthenticated')
			->willReturn(false);
		$this->getAutoMock(Manager::class)->expects($this->never())
			->method('prepareTwoFactorLogin');

		$result = $this->cmd->process($data);

		$this->assertTrue($result->isSuccess());
	}

	public function testSkippedForVerifiedWebAuthnLogin(): void {
		$data = $this->getLoggedInLoginData();
		$data->setWebAuthnUserVerified(true);
		$this->getAutoMock(Manager::class)->expects($this->never())
			->method('prepareTwoFactorLogin');

		$result = $this->cmd->process($data);

		$this->assertTrue($result->isSuccess());
		$this->assertNull($result->getRedirectUrl());
	}

	public function testNotSkippedForWebAuthnLoginWithoutUserVerification(): void {
		$data = $this->getLoggedInLoginData();
		$data->setWebAuthnUserVerified(false);
		$this->getAutoMock(Manager::class)->expects($this->once())
			->method('isTwoFactorAuthenticated')
			->willReturn(true);
		$this->getAutoMock(Manager::class)->expects($this->once())
			->method('prepareTwoFactorLogin');
		$this->getAutoMock(Manager::class)->expects($this->once())
			->method('getChallengeRoute')
			->willReturn(['core.TwoFactorChallenge.selectChallenge', []]);
		$this->getAutoMock(IURLGenerator::class)->expects($this->once())
			->method('linkToRoute')
			->willReturn('two/factor/url');

		$result = $this->cmd->process($data);

		$this->assertEquals('two/factor/url', $result->getRedirectUrl());
	}

	public function testProcessWithRedirectUrl(): void {
		$data = $this->getLoggedInLoginDataWithRedirectUrl();
		$this->getAutoMock(Manager::class)->expects($this->once())
			->method('isTwoFactorAuthenticated')
			->willReturn(true);
		$this->getAutoMock(Manager::class)->expects($this->once())
			->method('prepareTwoFactorLogin')
			->with(
				$this->user,
				$data->isRememberLogin()
			);
		$this->getAutoMock(Manager::class)->expects($this->once())
			->method('getChallengeRoute')
			->with($this->user)
			->willReturn(['core.TwoFactorChallenge.showChallenge', ['challengeProviderId' => 'test']]);
		$this->getAutoMock(IURLGenerator::class)->expects($this->once())
			->method('linkToRoute')
			->with(
				'core.TwoFactorChallenge.showChallenge',
				[
					'challengeProviderId' => 'test',
					'redirect_url' => $this->redirectUrl,
				]
			)
			->willReturn('two/factor/url');

		$result = $this->cmd->process($data);

		$this->assertTrue($result->isSuccess());
		$this->assertEquals('two/factor/url', $result->getRedirectUrl());
	}
}
