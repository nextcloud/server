<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Command;

use OCA\Files\Command\TransferOwnership;
use OCA\Files\Exception\TransferOwnershipException;
use OCA\Files\Service\OwnershipTransferService;
use OCP\Console\ExitCode;
use OCP\Console\IInput;
use OCP\Console\IOutput;
use OCP\Files\Mount\IMountManager;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class TransferOwnershipTest extends TestCase {
	private OwnershipTransferService&MockObject $transferService;
	private IInput&MockObject $input;
	private IOutput&MockObject $output;
	private IUser&MockObject $destinationUser;
	private TransferOwnership $command;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$sourceUser = $this->createMock(IUser::class);
		$this->destinationUser = $this->createMock(IUser::class);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnMap([
			['source', $sourceUser],
			['destination', $this->destinationUser],
		]);
		$this->transferService = $this->createMock(OwnershipTransferService::class);
		$this->input = $this->createMock(IInput::class);
		$this->output = $this->createMock(IOutput::class);
		$this->command = new TransferOwnership(
			$userManager,
			$this->transferService,
			$this->createMock(IConfig::class),
			$this->createMock(IMountManager::class),
		);
	}

	public function testDestinationPathCannotBeCombinedWithMove(): void {
		$this->transferService->expects($this->never())->method('transfer');

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', move: true, destinationPath: 'archive');

		$this->assertSame(ExitCode::Failure, $result);
	}

	public function testInvalidDestinationPathFails(): void {
		$this->transferService->method('isLocalDestination')
			->willThrowException(new TransferOwnershipException('Destination path is not a folder: archive', 1));
		$this->output->expects($this->once())->method('writeln')
			->with('<error>Destination path is not a folder: archive</error>');
		$this->transferService->expects($this->never())->method('transfer');

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', destinationPath: 'archive');

		$this->assertSame(ExitCode::Failure, $result);
	}

	public function testDestinationOutsideHomeIsNotTransferredWithoutConfirmation(): void {
		$this->transferService->method('isLocalDestination')
			->with($this->destinationUser, 'team/archive')
			->willReturn(false);
		$this->input->expects($this->once())->method('confirm')->willReturn(false);
		$this->transferService->expects($this->never())->method('transfer');

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', destinationPath: 'team/archive');

		$this->assertSame(ExitCode::Failure, $result);
	}

	public function testDestinationOutsideHomeIsTransferredAfterConfirmation(): void {
		$this->transferService->method('isLocalDestination')->willReturn(false);
		$this->input->expects($this->once())->method('confirm')->willReturn(true);
		$this->transferService->expects($this->once())->method('transfer')
			->with($this->anything(), $this->destinationUser, '', $this->output, false, false, false, false, 'team/archive', null, false);

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', destinationPath: 'team/archive');

		$this->assertSame(ExitCode::Success, $result);
	}

	public function testForcedDestinationOutsideHomeDoesNotAskForConfirmation(): void {
		$this->transferService->method('isLocalDestination')->willReturn(false);
		$this->input->expects($this->never())->method('confirm');
		$this->transferService->expects($this->once())->method('transfer');

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', destinationPath: 'team/archive', forceDestinationPath: true);

		$this->assertSame(ExitCode::Success, $result);
	}

	public function testIncomingSharesPathOutsideHomeIsPassedToTransfer(): void {
		$this->transferService->method('isLocalDestination')->willReturn(false);
		$this->input->expects($this->once())->method('confirm')->willReturn(true);
		$this->transferService->expects($this->once())->method('transfer')
			->with($this->anything(), $this->destinationUser, '', $this->output, false, false, false, false, 'team/archive', 'received', false);

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', destinationPath: 'team/archive', destinationPathShares: 'received');

		$this->assertSame(ExitCode::Success, $result);
	}

	public function testIncomingSharesPathRequiresDestinationPath(): void {
		$this->transferService->expects($this->never())->method('transfer');

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', destinationPathShares: 'received');

		$this->assertSame(ExitCode::Failure, $result);
	}

	public function testIncomingSharesPathRequiresDestinationOutsideHome(): void {
		$this->transferService->method('isLocalDestination')->willReturn(true);
		$this->transferService->expects($this->never())->method('transfer');

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', destinationPath: 'archive', destinationPathShares: 'received');

		$this->assertSame(ExitCode::Failure, $result);
	}

	public function testHomeDestinationDoesNotAskForConfirmation(): void {
		$this->transferService->method('isLocalDestination')->willReturn(true);
		$this->input->expects($this->never())->method('confirm');
		$this->transferService->expects($this->once())->method('transfer')
			->with($this->anything(), $this->destinationUser, '', $this->output, false, false, false, false, 'archive', null, false);

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', destinationPath: 'archive');

		$this->assertSame(ExitCode::Success, $result);
	}

	public function testMissingFoldersAreNotCreatedWithoutConfirmation(): void {
		$this->transferService->method('isLocalDestination')->willReturn(true);
		$this->transferService->method('getMissingFolders')
			->with($this->destinationUser, 'archive/2026', null)
			->willReturn(['archive/2026']);
		$this->input->expects($this->once())->method('confirm')->willReturn(false);
		$this->transferService->expects($this->never())->method('transfer');

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', destinationPath: 'archive/2026');

		$this->assertSame(ExitCode::Failure, $result);
	}

	public function testMissingFoldersAreCreatedAfterConfirmation(): void {
		$this->transferService->method('isLocalDestination')->willReturn(false);
		$this->transferService->method('getMissingFolders')
			->with($this->destinationUser, 'team/archive', 'received')
			->willReturn(['team/archive', 'received']);
		$this->input->expects($this->exactly(2))->method('confirm')->willReturn(true);
		$this->transferService->expects($this->once())->method('transfer')
			->with($this->anything(), $this->destinationUser, '', $this->output, false, false, false, false, 'team/archive', 'received', true);

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', destinationPath: 'team/archive', destinationPathShares: 'received');

		$this->assertSame(ExitCode::Success, $result);
	}

	public function testForcedMissingFoldersAreCreatedWithoutConfirmation(): void {
		$this->transferService->method('isLocalDestination')->willReturn(false);
		$this->transferService->method('getMissingFolders')->willReturn(['received']);
		$this->input->expects($this->never())->method('confirm');
		$this->transferService->expects($this->once())->method('transfer')
			->with($this->anything(), $this->destinationUser, '', $this->output, false, false, false, false, 'team/archive', 'received', true);

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', destinationPath: 'team/archive', destinationPathShares: 'received', forceDestinationPath: true);

		$this->assertSame(ExitCode::Success, $result);
	}

	public function testInvalidIncomingSharesPathFailsBeforeConfirmation(): void {
		$this->transferService->method('isLocalDestination')->willReturn(false);
		$this->transferService->method('getMissingFolders')
			->willThrowException(new TransferOwnershipException('Incoming shares path must be in the home folder of the destination user: team', 1));
		$this->input->expects($this->never())->method('confirm');
		$this->transferService->expects($this->never())->method('transfer');

		$result = ($this->command)($this->output, $this->input, 'source', 'destination', destinationPath: 'team/archive', destinationPathShares: 'team');

		$this->assertSame(ExitCode::Failure, $result);
	}

	public function testTransferWithoutDestinationPath(): void {
		$this->transferService->expects($this->never())->method('isLocalDestination');
		$this->transferService->expects($this->once())->method('transfer')
			->with($this->anything(), $this->destinationUser, '', $this->output, false, false, false, false, null, null, false);

		$result = ($this->command)($this->output, $this->input, 'source', 'destination');

		$this->assertSame(ExitCode::Success, $result);
	}
}
