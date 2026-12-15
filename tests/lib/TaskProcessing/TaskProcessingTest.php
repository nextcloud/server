<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\TaskProcessing;

use OC\AppFramework\Bootstrap\Coordinator;
use OC\AppFramework\Bootstrap\RegistrationContext;
use OC\AppFramework\Bootstrap\ServiceRegistration;
use OC\Core\Migrations\Version36000Date20261209140000;
use OC\TaskProcessing\CleanUpTasksOfDeletedUsersBackgroundJob;
use OC\TaskProcessing\Db\Task as DbTask;
use OC\TaskProcessing\Db\TaskMapper;
use OC\TaskProcessing\FailStuckTasksBackgroundJob;
use OC\TaskProcessing\Listeners\UserDeletedTaskCleanupListener;
use OC\TaskProcessing\Manager;
use OC\TaskProcessing\RemoveOldTasksBackgroundJob;
use OC\TaskProcessing\SynchronousBackgroundJob;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\Config\ICachedMountInfo;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Migration\IOutput;
use OCP\Security\IRemoteHostValidator;
use OCP\Server;
use OCP\TaskProcessing\EShapeType;
use OCP\TaskProcessing\Events\GetTaskProcessingProvidersEvent;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\TaskProcessing\Exception\NotFoundException;
use OCP\TaskProcessing\Exception\PreConditionNotMetException;
use OCP\TaskProcessing\Exception\ProcessingException;
use OCP\TaskProcessing\Exception\UnauthorizedException;
use OCP\TaskProcessing\Exception\UserFacingProcessingException;
use OCP\TaskProcessing\Exception\ValidationException;
use OCP\TaskProcessing\FileShaped;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\ISynchronousProvider;
use OCP\TaskProcessing\ITaskType;
use OCP\TaskProcessing\ITriggerableProvider;
use OCP\TaskProcessing\ShapeDescriptor;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToImage;
use OCP\TaskProcessing\TaskTypes\TextToText;
use OCP\TaskProcessing\TaskTypes\TextToTextSummary;
use OCP\TextProcessing\SummaryTaskType;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\Constraint\IsInstanceOf;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Test\BackgroundJob\DummyJobList;

class AudioToImage implements ITaskType {
	public const ID = 'test:audiotoimage';

	#[\Override]
	public function getId(): string {
		return self::ID;
	}

	#[\Override]
	public function getName(): string {
		return self::class;
	}

	#[\Override]
	public function getDescription(): string {
		return self::class;
	}

	#[\Override]
	public function getInputShape(): array {
		return [
			'audio' => new ShapeDescriptor('Audio', 'The audio', EShapeType::Audio),
		];
	}

	#[\Override]
	public function getOutputShape(): array {
		return [
			'spectrogram' => new ShapeDescriptor('Spectrogram', 'The audio spectrogram', EShapeType::Image),
		];
	}
}

class AsyncProvider implements IProvider {
	#[\Override]
	public function getId(): string {
		return 'test:sync:success';
	}

	#[\Override]
	public function getName(): string {
		return self::class;
	}

	#[\Override]
	public function getTaskTypeId(): string {
		return AudioToImage::ID;
	}

	#[\Override]
	public function getExpectedRuntime(): int {
		return 10;
	}

	#[\Override]
	public function getOptionalInputShape(): array {
		return [
			'optionalKey' => new ShapeDescriptor('optional Key', 'AN optional key', EShapeType::Text),
		];
	}

	#[\Override]
	public function getOptionalOutputShape(): array {
		return [
			'optionalKey' => new ShapeDescriptor('optional Key', 'AN optional key', EShapeType::Text),
		];
	}

	#[\Override]
	public function getInputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getInputShapeDefaults(): array {
		return [];
	}

	#[\Override]
	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getOptionalInputShapeDefaults(): array {
		return [];
	}

	#[\Override]
	public function getOutputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}
}

class SuccessfulSyncProvider implements IProvider, ISynchronousProvider {
	public const ID = 'test:sync:success';

	#[\Override]
	public function getId(): string {
		return self::ID;
	}

	#[\Override]
	public function getName(): string {
		return self::class;
	}

	#[\Override]
	public function getTaskTypeId(): string {
		return TextToText::ID;
	}

	#[\Override]
	public function getExpectedRuntime(): int {
		return 10;
	}

	#[\Override]
	public function getOptionalInputShape(): array {
		return [
			'optionalKey' => new ShapeDescriptor('optional Key', 'AN optional key', EShapeType::Text),
		];
	}

	#[\Override]
	public function getOptionalOutputShape(): array {
		return [
			'optionalKey' => new ShapeDescriptor('optional Key', 'AN optional key', EShapeType::Text),
		];
	}

	#[\Override]
	public function process(?string $userId, array $input, callable $reportProgress): array {
		return ['output' => $input['input']];
	}

	#[\Override]
	public function getInputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getInputShapeDefaults(): array {
		return [];
	}

	#[\Override]
	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getOptionalInputShapeDefaults(): array {
		return [];
	}

	#[\Override]
	public function getOutputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}
}

class FailingSyncProvider implements IProvider, ISynchronousProvider {
	public const ERROR_MESSAGE = 'Failure';
	#[\Override]
	public function getId(): string {
		return 'test:sync:fail';
	}

	#[\Override]
	public function getName(): string {
		return self::class;
	}

	#[\Override]
	public function getTaskTypeId(): string {
		return TextToText::ID;
	}

	#[\Override]
	public function getExpectedRuntime(): int {
		return 10;
	}

	#[\Override]
	public function getOptionalInputShape(): array {
		return [
			'optionalKey' => new ShapeDescriptor('optional Key', 'AN optional key', EShapeType::Text),
		];
	}

	#[\Override]
	public function getOptionalOutputShape(): array {
		return [
			'optionalKey' => new ShapeDescriptor('optional Key', 'AN optional key', EShapeType::Text),
		];
	}

	#[\Override]
	public function process(?string $userId, array $input, callable $reportProgress): array {
		throw new ProcessingException(self::ERROR_MESSAGE);
	}

	#[\Override]
	public function getInputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getInputShapeDefaults(): array {
		return [];
	}

	#[\Override]
	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getOptionalInputShapeDefaults(): array {
		return [];
	}

	#[\Override]
	public function getOutputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}
}

class FailingSyncProviderWithUserFacingError implements IProvider, ISynchronousProvider {
	public const ERROR_MESSAGE = 'Failure';
	public const USER_FACING_ERROR_MESSAGE = 'User-facing Failure';
	#[\Override]
	public function getId(): string {
		return 'test:sync:fail:user-facing';
	}

	#[\Override]
	public function getName(): string {
		return self::class;
	}

	#[\Override]
	public function getTaskTypeId(): string {
		return TextToText::ID;
	}

	#[\Override]
	public function getExpectedRuntime(): int {
		return 10;
	}

	#[\Override]
	public function getOptionalInputShape(): array {
		return [
			'optionalKey' => new ShapeDescriptor('optional Key', 'AN optional key', EShapeType::Text),
		];
	}

	#[\Override]
	public function getOptionalOutputShape(): array {
		return [
			'optionalKey' => new ShapeDescriptor('optional Key', 'AN optional key', EShapeType::Text),
		];
	}

	#[\Override]
	public function process(?string $userId, array $input, callable $reportProgress): array {
		throw new UserFacingProcessingException(self::ERROR_MESSAGE, userFacingMessage: self::USER_FACING_ERROR_MESSAGE);
	}

	#[\Override]
	public function getInputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getInputShapeDefaults(): array {
		return [];
	}

	#[\Override]
	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getOptionalInputShapeDefaults(): array {
		return [];
	}

	#[\Override]
	public function getOutputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}
}

class BrokenSyncProvider implements IProvider, ISynchronousProvider {
	#[\Override]
	public function getId(): string {
		return 'test:sync:broken-output';
	}

	#[\Override]
	public function getName(): string {
		return self::class;
	}

	#[\Override]
	public function getTaskTypeId(): string {
		return TextToText::ID;
	}

	#[\Override]
	public function getExpectedRuntime(): int {
		return 10;
	}

	#[\Override]
	public function getOptionalInputShape(): array {
		return [
			'optionalKey' => new ShapeDescriptor('optional Key', 'AN optional key', EShapeType::Text),
		];
	}

	#[\Override]
	public function getOptionalOutputShape(): array {
		return [
			'optionalKey' => new ShapeDescriptor('optional Key', 'AN optional key', EShapeType::Text),
		];
	}

	#[\Override]
	public function process(?string $userId, array $input, callable $reportProgress): array {
		return [];
	}

	#[\Override]
	public function getInputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getInputShapeDefaults(): array {
		return [];
	}

	#[\Override]
	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getOptionalInputShapeDefaults(): array {
		return [];
	}

	#[\Override]
	public function getOutputShapeEnumValues(): array {
		return [];
	}

	#[\Override]
	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}
}

class SuccessfulTextProcessingSummaryProvider implements \OCP\TextProcessing\IProvider {
	public bool $ran = false;

	#[\Override]
	public function getName(): string {
		return 'TEST Vanilla LLM Provider';
	}

	#[\Override]
	public function process(string $prompt): string {
		$this->ran = true;
		return $prompt . ' Summarize';
	}

	#[\Override]
	public function getTaskType(): string {
		return SummaryTaskType::class;
	}
}

class FailingTextProcessingSummaryProvider implements \OCP\TextProcessing\IProvider {
	public bool $ran = false;

	#[\Override]
	public function getName(): string {
		return 'TEST Vanilla LLM Provider';
	}

	#[\Override]
	public function process(string $prompt): string {
		$this->ran = true;
		throw new \Exception('ERROR');
	}

	#[\Override]
	public function getTaskType(): string {
		return SummaryTaskType::class;
	}
}

class SuccessfulTextToImageProvider implements \OCP\TextToImage\IProvider {
	public bool $ran = false;

	#[\Override]
	public function getId(): string {
		return 'test:successful';
	}

	#[\Override]
	public function getName(): string {
		return 'TEST Provider';
	}

	#[\Override]
	public function generate(string $prompt, array $resources): void {
		$this->ran = true;
		foreach ($resources as $resource) {
			fwrite($resource, 'test');
		}
	}

	#[\Override]
	public function getExpectedRuntime(): int {
		return 1;
	}
}

class FailingTextToImageProvider implements \OCP\TextToImage\IProvider {
	public bool $ran = false;

	#[\Override]
	public function getId(): string {
		return 'test:failing';
	}

	#[\Override]
	public function getName(): string {
		return 'TEST Provider';
	}

	#[\Override]
	public function generate(string $prompt, array $resources): void {
		$this->ran = true;
		throw new \RuntimeException('ERROR');
	}

	#[\Override]
	public function getExpectedRuntime(): int {
		return 1;
	}
}

class ExternalProvider implements IProvider {
	public const ID = 'event:external:provider';
	public const TASK_TYPE_ID = 'event:external:tasktype';

	#[\Override]
	public function getId(): string {
		return self::ID;
	}
	#[\Override]
	public function getName(): string {
		return 'External Provider via Event';
	}
	#[\Override]
	public function getTaskTypeId(): string {
		return self::TASK_TYPE_ID;
	}
	#[\Override]
	public function getExpectedRuntime(): int {
		return 5;
	}
	#[\Override]
	public function getOptionalInputShape(): array {
		return [];
	}
	#[\Override]
	public function getOptionalOutputShape(): array {
		return [];
	}
	#[\Override]
	public function getInputShapeEnumValues(): array {
		return [];
	}
	#[\Override]
	public function getInputShapeDefaults(): array {
		return [];
	}
	#[\Override]
	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}
	#[\Override]
	public function getOptionalInputShapeDefaults(): array {
		return [];
	}
	#[\Override]
	public function getOutputShapeEnumValues(): array {
		return [];
	}
	#[\Override]
	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}
}

class ExternalTriggerableProvider implements ITriggerableProvider {
	public const ID = 'event:external:provider:triggerable';
	public const TASK_TYPE_ID = TextToText::ID;

	#[\Override]
	public function getId(): string {
		return self::ID;
	}
	#[\Override]
	public function getName(): string {
		return 'External Triggerable Provider via Event';
	}

	#[\Override]
	public function getTaskTypeId(): string {
		return self::TASK_TYPE_ID;
	}

	#[\Override]
	public function trigger(): void {
	}
	#[\Override]
	public function getExpectedRuntime(): int {
		return 5;
	}
	#[\Override]
	public function getOptionalInputShape(): array {
		return [];
	}
	#[\Override]
	public function getOptionalOutputShape(): array {
		return [];
	}
	#[\Override]
	public function getInputShapeEnumValues(): array {
		return [];
	}
	#[\Override]
	public function getInputShapeDefaults(): array {
		return [];
	}
	#[\Override]
	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}
	#[\Override]
	public function getOptionalInputShapeDefaults(): array {
		return [];
	}
	#[\Override]
	public function getOutputShapeEnumValues(): array {
		return [];
	}
	#[\Override]
	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}
}

class ConflictingExternalProvider implements IProvider {
	// Same ID as SuccessfulSyncProvider
	public const ID = 'test:sync:success';
	public const TASK_TYPE_ID = 'event:external:tasktype'; // Can be different task type

	#[\Override]
	public function getId(): string {
		return self::ID;
	}
	#[\Override]
	public function getName(): string {
		return 'Conflicting External Provider';
	}
	#[\Override]
	public function getTaskTypeId(): string {
		return self::TASK_TYPE_ID;
	}
	#[\Override]
	public function getExpectedRuntime(): int {
		return 50;
	}
	#[\Override]
	public function getOptionalInputShape(): array {
		return [];
	}
	#[\Override]
	public function getOptionalOutputShape(): array {
		return [];
	}
	#[\Override]
	public function getInputShapeEnumValues(): array {
		return [];
	}
	#[\Override]
	public function getInputShapeDefaults(): array {
		return [];
	}
	#[\Override]
	public function getOptionalInputShapeEnumValues(): array {
		return [];
	}
	#[\Override]
	public function getOptionalInputShapeDefaults(): array {
		return [];
	}
	#[\Override]
	public function getOutputShapeEnumValues(): array {
		return [];
	}
	#[\Override]
	public function getOptionalOutputShapeEnumValues(): array {
		return [];
	}
}

class ExternalTaskType implements ITaskType {
	public const ID = 'event:external:tasktype';

	#[\Override]
	public function getId(): string {
		return self::ID;
	}
	#[\Override]
	public function getName(): string {
		return 'External Task Type via Event';
	}
	#[\Override]
	public function getDescription(): string {
		return 'A task type added via event';
	}
	#[\Override]
	public function getInputShape(): array {
		return ['external_input' => new ShapeDescriptor('Ext In', '', EShapeType::Text)];
	}
	#[\Override]
	public function getOutputShape(): array {
		return ['external_output' => new ShapeDescriptor('Ext Out', '', EShapeType::Text)];
	}
}

class ConflictingExternalTaskType implements ITaskType {
	// Same ID as built-in TextToText
	public const ID = TextToText::ID;

	#[\Override]
	public function getId(): string {
		return self::ID;
	}
	#[\Override]
	public function getName(): string {
		return 'Conflicting External Task Type';
	}
	#[\Override]
	public function getDescription(): string {
		return 'Overrides built-in TextToText';
	}
	#[\Override]
	public function getInputShape(): array {
		return ['override_input' => new ShapeDescriptor('Override In', '', EShapeType::Number)];
	}
	#[\Override]
	public function getOutputShape(): array {
		return ['override_output' => new ShapeDescriptor('Override Out', '', EShapeType::Number)];
	}
}

#[\PHPUnit\Framework\Attributes\Group('DB')]
class TaskProcessingTest extends \Test\TestCase {
	private Coordinator&MockObject $coordinator;
	private ContainerInterface&MockObject $serverContainer;
	private IEventDispatcher&MockObject $eventDispatcher;
	private IJobList&MockObject $jobList;
	private IUserMountCache&MockObject $userMountCache;
	private RegistrationContext&MockObject $registrationContext;
	private IRemoteHostValidator&MockObject $remoteHostValidator;

	/** @var list<string> hosts the mocked IRemoteHostValidator rejects */
	private array $invalidRemoteHosts = [];
	/** Makes the mocked IRemoteHostValidator reject every host */
	private bool $rejectAllRemoteHosts = false;

	/** @var array<class-string, IProvider> */
	private array $providers;
	private IAppConfig $appConfig;
	private IConfig $config;
	private IRootFolder $rootFolder;
	private TaskMapper $taskMapper;
	private IManager $manager;
	private \OC\TextToImage\Manager $text2imageManager;

	public const TEST_USER = 'testuser';
	public const TEST_USER2 = 'testuser2';
	public const TEST_DELETED_USER = 'testdeleteduser';

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->providers = [
			SuccessfulSyncProvider::class => new SuccessfulSyncProvider(),
			FailingSyncProvider::class => new FailingSyncProvider(),
			FailingSyncProviderWithUserFacingError::class => new FailingSyncProviderWithUserFacingError(),
			BrokenSyncProvider::class => new BrokenSyncProvider(),
			AsyncProvider::class => new AsyncProvider(),
			AudioToImage::class => new AudioToImage(),
			SuccessfulTextProcessingSummaryProvider::class => new SuccessfulTextProcessingSummaryProvider(),
			FailingTextProcessingSummaryProvider::class => new FailingTextProcessingSummaryProvider(),
			SuccessfulTextToImageProvider::class => new SuccessfulTextToImageProvider(),
			FailingTextToImageProvider::class => new FailingTextToImageProvider(),
			ExternalProvider::class => new ExternalProvider(),
			ExternalTriggerableProvider::class => new ExternalTriggerableProvider(),
			ConflictingExternalProvider::class => new ConflictingExternalProvider(),
			ExternalTaskType::class => new ExternalTaskType(),
			ConflictingExternalTaskType::class => new ConflictingExternalTaskType(),
		];

		$userManager = Server::get(IUserManager::class);
		if (!$userManager->userExists(self::TEST_USER)) {
			$userManager->createUser(self::TEST_USER, 'test');
		}

		$this->serverContainer = $this->createMock(ContainerInterface::class);
		$this->serverContainer->expects($this->any())->method('get')->willReturnCallback(function ($class) {
			return $this->providers[$class];
		});

		$this->registrationContext = $this->createMock(RegistrationContext::class);
		$this->coordinator = $this->createMock(Coordinator::class);
		$this->coordinator->expects($this->any())->method('getRegistrationContext')->willReturn($this->registrationContext);

		$this->rootFolder = Server::get(IRootFolder::class);
		$this->taskMapper = Server::get(TaskMapper::class);

		$this->jobList = $this->createPartialMock(DummyJobList::class, ['add']);
		$this->jobList->expects($this->any())->method('add')->willReturnCallback(function (): void {
		});

		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->configureEventDispatcherMock();

		$this->text2imageManager = new \OC\TextToImage\Manager(
			$this->serverContainer,
			$this->coordinator,
			Server::get(LoggerInterface::class),
			$this->jobList,
			Server::get(\OC\TextToImage\Db\TaskMapper::class),
			Server::get(IConfig::class),
			Server::get(IAppDataFactory::class),
		);

		$this->userMountCache = $this->createMock(IUserMountCache::class);
		$this->invalidRemoteHosts = [];
		$this->rejectAllRemoteHosts = false;
		$this->remoteHostValidator = $this->createMock(IRemoteHostValidator::class);
		$this->remoteHostValidator->expects($this->any())->method('isValid')
			->willReturnCallback(fn (string $host): bool => !$this->rejectAllRemoteHosts && !in_array($host, $this->invalidRemoteHosts, true));
		$this->config = Server::get(IConfig::class);
		$this->appConfig = Server::get(IAppConfig::class);
		$this->manager = new Manager(
			$this->appConfig,
			$this->coordinator,
			$this->serverContainer,
			Server::get(LoggerInterface::class),
			$this->taskMapper,
			$this->jobList,
			$this->eventDispatcher,
			Server::get(IAppDataFactory::class),
			Server::get(IRootFolder::class),
			$this->text2imageManager,
			$this->userMountCache,
			Server::get(IClientService::class),
			Server::get(IAppManager::class),
			$userManager,
			Server::get(IUserSession::class),
			Server::get(ICacheFactory::class),
			Server::get(IFactory::class),
			Server::get(ITimeFactory::class),
			$this->remoteHostValidator,
			Server::get(ISetupManager::class),
		);
	}

	private function getFile(string $name, string $content): File {
		$folder = $this->rootFolder->getUserFolder(self::TEST_USER);
		$file = $folder->newFile($name, $content);
		return $file;
	}

	public function testShouldNotHaveAnyProviders(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([]);
		self::assertCount(0, $this->manager->getAvailableTaskTypes());
		self::assertCount(0, $this->manager->getAvailableTaskTypeIds());
		self::assertFalse($this->manager->hasProviders());
		self::expectException(PreConditionNotMetException::class);
		$this->manager->scheduleTask(new Task(TextToText::ID, ['input' => 'Hello'], 'test', null));
	}

	public function testProviderShouldBeRegisteredAndTaskTypeDisabled(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		$taskProcessingTypeSettings = [
			TextToText::ID => false,
		];
		$this->appConfig->setValueString('core', 'ai.taskprocessing_type_preferences', json_encode($taskProcessingTypeSettings), lazy: true);
		self::assertCount(0, $this->manager->getAvailableTaskTypes());
		self::assertCount(1, $this->manager->getAvailableTaskTypes(true));
		self::assertCount(0, $this->manager->getAvailableTaskTypeIds());
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds(true));
		self::assertTrue($this->manager->hasProviders());
		self::expectException(PreConditionNotMetException::class);
		$this->manager->scheduleTask(new Task(TextToText::ID, ['input' => 'Hello'], 'test', null));
	}

	public function testGetAvailableTaskTypesForDeletedUser(): void {
		$this->appConfig->setValueString('core', 'ai.taskprocessing_type_preferences', '', lazy: true);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		self::assertCount(1, $this->manager->getAvailableTaskTypes(false, self::TEST_USER));
		self::assertCount(0, $this->manager->getAvailableTaskTypes(false, 'deleted-user'));
		self::assertCount(0, $this->manager->getAvailableTaskTypeIds(false, 'deleted-user'));
	}

	public function testScheduleTaskForDeletedUserThrows(): void {
		$this->appConfig->setValueString('core', 'ai.taskprocessing_type_preferences', '', lazy: true);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', 'deleted-user', null);
		self::expectException(PreConditionNotMetException::class);
		self::expectExceptionMessage('Access to this resource is forbidden for guests.');
		$this->manager->scheduleTask($task);
	}

	public function testProviderShouldBeRegisteredAndTaskFailValidation(): void {
		$this->appConfig->setValueString('core', 'ai.taskprocessing_type_preferences', '', lazy: true);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', BrokenSyncProvider::class)
		]);
		self::assertCount(1, $this->manager->getAvailableTaskTypes());
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());
		self::assertTrue($this->manager->hasProviders());
		$task = new Task(TextToText::ID, ['wrongInputKey' => 'Hello'], 'test', null);
		self::assertNull($task->getId());
		self::expectException(ValidationException::class);
		$this->manager->scheduleTask($task);
	}

	public static function invalidWebhookDataProvider(): array {
		return [
			'uri without method' => ['https://example.com/hook', null],
			'method without uri' => [null, 'HTTP:POST'],
			'empty uri with method' => ['', 'HTTP:POST'],
			'uri with empty method' => ['https://example.com/hook', ''],
			'unknown method prefix' => ['https://example.com/hook', 'FTP:GET'],
			'unknown http verb' => ['https://example.com/hook', 'HTTP:PATCH'],
			'lowercase http verb' => ['https://example.com/hook', 'HTTP:post'],
			'unsupported uri scheme' => ['file:///etc/passwd', 'HTTP:GET'],
			'relative uri for http method' => ['/some/path', 'HTTP:POST'],
			'malformed uri' => ['https://', 'HTTP:POST'],
			'appapi method without exapp id' => ['/some/path', 'AppAPI:POST'],
			'appapi method with too many parts' => ['/some/path', 'AppAPI:my_app:POST:extra'],
			'appapi method with invalid exapp id' => ['/some/path', 'AppAPI:My App:POST'],
			'appapi method with unknown http verb' => ['/some/path', 'AppAPI:my_app:PATCH'],
			'absolute uri for appapi method' => ['https://example.com/hook', 'AppAPI:my_app:POST'],
			'uri too long' => ['https://example.com/' . str_repeat('a', 4000), 'HTTP:POST'],
			'method too long' => ['/some/path', 'AppAPI:' . str_repeat('a', 64) . ':POST'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidWebhookDataProvider')]
	public function testProviderShouldBeRegisteredAndWebhookFailValidation(?string $webhookUri, ?string $webhookMethod): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$task->setWebhookUri($webhookUri);
		$task->setWebhookMethod($webhookMethod);
		self::expectException(ValidationException::class);
		$this->manager->scheduleTask($task);
	}

	public static function validWebhookDataProvider(): array {
		return [
			'no webhook' => [null, null],
			'empty webhook' => ['', ''],
			'http get' => ['http://example.com/hook', 'HTTP:GET'],
			'https post' => ['https://example.com/hook?foo=bar', 'HTTP:POST'],
			'https put' => ['https://example.com/hook', 'HTTP:PUT'],
			'https delete' => ['https://example.com/hook', 'HTTP:DELETE'],
			'appapi post' => ['/some/path', 'AppAPI:my_app:POST'],
			'appapi get' => ['/', 'AppAPI:my-app2:GET'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('validWebhookDataProvider')]
	public function testProviderShouldBeRegisteredAndWebhookPassValidation(?string $webhookUri, ?string $webhookMethod): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$task->setWebhookUri($webhookUri);
		$task->setWebhookMethod($webhookMethod);
		$this->manager->scheduleTask($task);
		self::assertNotNull($task->getId());
		self::assertEquals(Task::STATUS_SCHEDULED, $task->getStatus());
		// clean up so the scheduled task does not interfere with other tests
		$this->manager->deleteTask($task);
	}

	public static function localWebhookHostDataProvider(): array {
		return [
			'localhost' => ['http://localhost/hook', 'localhost'],
			'ipv4 loopback' => ['http://127.0.0.1:8080/hook', '127.0.0.1'],
			'ipv6 loopback' => ['http://[::1]/hook', '[::1]'],
			'private network' => ['https://192.168.1.1/hook', '192.168.1.1'],
			'local hostname' => ['https://server.local/hook', 'server.local'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('localWebhookHostDataProvider')]
	public function testProviderShouldBeRegisteredAndLocalWebhookHostFailValidation(string $webhookUri, string $host): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		$this->invalidRemoteHosts = [$host];
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$task->setWebhookUri($webhookUri);
		$task->setWebhookMethod('HTTP:POST');
		self::expectException(ValidationException::class);
		$this->manager->scheduleTask($task);
	}

	public function testProviderShouldBeRegisteredAndAppApiWebhookSkipsHostValidation(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		// AppAPI webhooks use an absolute path, so no remote host is involved
		$this->rejectAllRemoteHosts = true;
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$task->setWebhookUri('/some/path');
		$task->setWebhookMethod('AppAPI:my_app:POST');
		$this->manager->scheduleTask($task);
		self::assertEquals(Task::STATUS_SCHEDULED, $task->getStatus());
		// clean up so the scheduled task does not interfere with other tests
		$this->manager->deleteTask($task);
	}

	public function testProviderShouldBeRegisteredAndTaskWithFilesFailValidation(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingTaskTypes')->willReturn([
			new ServiceRegistration('test', AudioToImage::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', AsyncProvider::class)
		]);
		$user = $this->createMock(IUser::class);
		$user->expects($this->any())->method('getUID')->willReturn('uid');
		$mount = $this->createMock(ICachedMountInfo::class);
		$mount->expects($this->any())->method('getUser')->willReturn($user);
		$this->userMountCache->expects($this->any())->method('getMountsForFileId')->willReturn([$mount]);

		self::assertCount(1, $this->manager->getAvailableTaskTypes());
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());
		self::assertTrue($this->manager->hasProviders());

		$audioId = $this->getFile('audioInput', 'Hello')->getId();
		$task = new Task(AudioToImage::ID, ['audio' => $audioId], 'test', null);
		self::assertNull($task->getId());
		self::assertEquals(Task::STATUS_UNKNOWN, $task->getStatus());
		self::expectException(UnauthorizedException::class);
		$this->manager->scheduleTask($task);
	}

	public function testProviderShouldBeRegisteredAndFail(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', FailingSyncProvider::class)
		]);
		self::assertCount(1, $this->manager->getAvailableTaskTypes());
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());
		self::assertTrue($this->manager->hasProviders());
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		self::assertNull($task->getId());
		self::assertEquals(Task::STATUS_UNKNOWN, $task->getStatus());
		$this->manager->scheduleTask($task);
		self::assertNotNull($task->getId());
		self::assertEquals(Task::STATUS_SCHEDULED, $task->getStatus());

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskFailedEvent::class));

		$backgroundJob = new SynchronousBackgroundJob(
			Server::get(ITimeFactory::class),
			$this->manager,
			$this->jobList,
			Server::get(LoggerInterface::class),
		);
		$backgroundJob->start($this->jobList);

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_FAILED, $task->getStatus());
		self::assertEquals(FailingSyncProvider::ERROR_MESSAGE, $task->getErrorMessage());
	}

	public function testProviderShouldBeRegisteredAndFailWithUserFacingMessage(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', FailingSyncProviderWithUserFacingError::class)
		]);
		self::assertCount(1, $this->manager->getAvailableTaskTypes());
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());
		self::assertTrue($this->manager->hasProviders());
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		self::assertNull($task->getId());
		self::assertEquals(Task::STATUS_UNKNOWN, $task->getStatus());
		$this->manager->scheduleTask($task);
		self::assertNotNull($task->getId());
		self::assertEquals(Task::STATUS_SCHEDULED, $task->getStatus());

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskFailedEvent::class));

		$backgroundJob = new SynchronousBackgroundJob(
			Server::get(ITimeFactory::class),
			$this->manager,
			$this->jobList,
			Server::get(LoggerInterface::class),
		);
		$backgroundJob->start($this->jobList);

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_FAILED, $task->getStatus());
		self::assertEquals(FailingSyncProviderWithUserFacingError::ERROR_MESSAGE, $task->getErrorMessage());
		self::assertEquals(FailingSyncProviderWithUserFacingError::USER_FACING_ERROR_MESSAGE, $task->getUserFacingErrorMessage());
	}

	public function testProviderShouldBeRegisteredAndFailOutputValidation(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', BrokenSyncProvider::class)
		]);
		self::assertCount(1, $this->manager->getAvailableTaskTypes());
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());
		self::assertTrue($this->manager->hasProviders());
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		self::assertNull($task->getId());
		self::assertEquals(Task::STATUS_UNKNOWN, $task->getStatus());
		$this->manager->scheduleTask($task);
		self::assertNotNull($task->getId());
		self::assertEquals(Task::STATUS_SCHEDULED, $task->getStatus());

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskFailedEvent::class));

		$backgroundJob = new SynchronousBackgroundJob(
			Server::get(ITimeFactory::class),
			$this->manager,
			$this->jobList,
			Server::get(LoggerInterface::class),
		);
		$backgroundJob->start($this->jobList);

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_FAILED, $task->getStatus());
		self::assertEquals('The task was processed successfully but the provider\'s output doesn\'t pass validation against the task type\'s outputShape spec and/or the provider\'s own optionalOutputShape spec', $task->getErrorMessage());
	}

	public function testProviderShouldBeRegisteredAndRun(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		self::assertCount(1, $this->manager->getAvailableTaskTypes());
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());
		$taskTypeStruct = $this->manager->getAvailableTaskTypes()[array_keys($this->manager->getAvailableTaskTypes())[0]];
		self::assertTrue(isset($taskTypeStruct['inputShape']['input']));
		self::assertEquals(EShapeType::Text, $taskTypeStruct['inputShape']['input']->getShapeType());
		self::assertTrue(isset($taskTypeStruct['optionalInputShape']['optionalKey']));
		self::assertEquals(EShapeType::Text, $taskTypeStruct['optionalInputShape']['optionalKey']->getShapeType());
		self::assertTrue(isset($taskTypeStruct['outputShape']['output']));
		self::assertEquals(EShapeType::Text, $taskTypeStruct['outputShape']['output']->getShapeType());
		self::assertTrue(isset($taskTypeStruct['optionalOutputShape']['optionalKey']));
		self::assertEquals(EShapeType::Text, $taskTypeStruct['optionalOutputShape']['optionalKey']->getShapeType());

		self::assertTrue($this->manager->hasProviders());
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		self::assertNull($task->getId());
		self::assertEquals(Task::STATUS_UNKNOWN, $task->getStatus());
		$this->manager->scheduleTask($task);
		self::assertNotNull($task->getId());
		self::assertEquals(Task::STATUS_SCHEDULED, $task->getStatus());

		// Task object retrieved from db is up-to-date
		$task2 = $this->manager->getTask($task->getId());
		self::assertEquals($task->getId(), $task2->getId());
		self::assertEquals(['input' => 'Hello'], $task2->getInput());
		self::assertNull($task2->getOutput());
		self::assertEquals(Task::STATUS_SCHEDULED, $task2->getStatus());

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskSuccessfulEvent::class));

		$backgroundJob = new SynchronousBackgroundJob(
			Server::get(ITimeFactory::class),
			$this->manager,
			$this->jobList,
			Server::get(LoggerInterface::class),
		);
		$backgroundJob->start($this->jobList);

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_SUCCESSFUL, $task->getStatus(), 'Status is ' . $task->getStatus() . ' with error message: ' . $task->getErrorMessage());
		self::assertEquals(['output' => 'Hello'], $task->getOutput());
		self::assertEquals(1, $task->getProgress());
	}

	public function testGetTasksIncludeIO(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null, 'include-io-test');
		$this->manager->scheduleTask($task);

		try {
			$tasks = $this->manager->getTasks('', customId: 'include-io-test');
			self::assertCount(1, $tasks);
			self::assertEquals(['input' => 'Hello'], $tasks[0]->getInput());

			$tasks = $this->manager->getTasks('', customId: 'include-io-test', includeIO: false);
			self::assertCount(1, $tasks);
			self::assertEquals($task->getId(), $tasks[0]->getId());
			self::assertEquals([], $tasks[0]->getInput());
			self::assertNull($tasks[0]->getOutput());
		} finally {
			$this->manager->deleteTask($task);
		}
	}

	public function testTaskTypeExplicitlyEnabled(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);

		$taskProcessingTypeSettings = [
			TextToText::ID => true,
		];
		$this->appConfig->setValueString('core', 'ai.taskprocessing_type_preferences', json_encode($taskProcessingTypeSettings), lazy: true);

		self::assertCount(1, $this->manager->getAvailableTaskTypes());
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());

		self::assertTrue($this->manager->hasProviders());
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		self::assertNull($task->getId());
		self::assertEquals(Task::STATUS_UNKNOWN, $task->getStatus());
		$this->manager->scheduleTask($task);
		self::assertNotNull($task->getId());
		self::assertEquals(Task::STATUS_SCHEDULED, $task->getStatus());

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskSuccessfulEvent::class));

		$backgroundJob = new SynchronousBackgroundJob(
			Server::get(ITimeFactory::class),
			$this->manager,
			$this->jobList,
			Server::get(LoggerInterface::class),
		);
		$backgroundJob->start($this->jobList);

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_SUCCESSFUL, $task->getStatus(), 'Status is ' . $task->getStatus() . ' with error message: ' . $task->getErrorMessage());
		self::assertEquals(['output' => 'Hello'], $task->getOutput());
		self::assertEquals(1, $task->getProgress());
	}

	public function testAsyncProviderWithFilesShouldBeRegisteredAndRunReturningRawFileData(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingTaskTypes')->willReturn([
			new ServiceRegistration('test', AudioToImage::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', AsyncProvider::class)
		]);

		$user = $this->createMock(IUser::class);
		$user->expects($this->any())->method('getUID')->willReturn('testuser');
		$mount = $this->createMock(ICachedMountInfo::class);
		$mount->expects($this->any())->method('getUser')->willReturn($user);
		$this->userMountCache->expects($this->any())->method('getMountsForFileId')->willReturn([$mount]);

		self::assertCount(1, $this->manager->getAvailableTaskTypes());
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());

		self::assertTrue($this->manager->hasProviders());
		$audioId = $this->getFile('audioInput', 'Hello')->getId();
		$task = new Task(AudioToImage::ID, ['audio' => $audioId], 'test', 'testuser');
		self::assertNull($task->getId());
		self::assertEquals(Task::STATUS_UNKNOWN, $task->getStatus());
		$this->manager->scheduleTask($task);
		self::assertNotNull($task->getId());
		self::assertEquals(Task::STATUS_SCHEDULED, $task->getStatus());

		// Task object retrieved from db is up-to-date
		$task2 = $this->manager->getTask($task->getId());
		self::assertEquals($task->getId(), $task2->getId());
		self::assertEquals(['audio' => $audioId], $task2->getInput());
		self::assertNull($task2->getOutput());
		self::assertEquals(Task::STATUS_SCHEDULED, $task2->getStatus());

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskSuccessfulEvent::class));

		$this->manager->setTaskProgress($task2->getId(), 0.1);
		$input = $this->manager->prepareInputData($task2);
		self::assertTrue(isset($input['audio']));
		self::assertInstanceOf(File::class, $input['audio']);
		self::assertEquals($audioId, $input['audio']->getId());

		$this->manager->setTaskResult($task2->getId(), null, ['spectrogram' => 'World']);

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_SUCCESSFUL, $task->getStatus());
		self::assertEquals(1, $task->getProgress());
		self::assertTrue(isset($task->getOutput()['spectrogram']));
		$node = $this->rootFolder->getFirstNodeByIdInPath($task->getOutput()['spectrogram'], '/' . $this->rootFolder->getAppDataDirectoryName() . '/');
		self::assertNotNull($node);
		self::assertInstanceOf(File::class, $node);
		self::assertEquals('World', $node->getContent());
	}

	public function testAsyncProviderWithFilesShouldBeRegisteredAndRunReturningFileShapedData(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingTaskTypes')->willReturn([
			new ServiceRegistration('test', AudioToImage::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', AsyncProvider::class)
		]);

		$user = $this->createMock(IUser::class);
		$user->expects($this->any())->method('getUID')->willReturn('testuser');
		$mount = $this->createMock(ICachedMountInfo::class);
		$mount->expects($this->any())->method('getUser')->willReturn($user);
		$this->userMountCache->expects($this->any())->method('getMountsForFileId')->willReturn([$mount]);

		self::assertCount(1, $this->manager->getAvailableTaskTypes());
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());

		self::assertTrue($this->manager->hasProviders());
		$audioId = $this->getFile('audioInput', 'Hello')->getId();
		$task = new Task(AudioToImage::ID, ['audio' => $audioId], 'test', 'testuser');
		self::assertNull($task->getId());
		self::assertEquals(Task::STATUS_UNKNOWN, $task->getStatus());
		$this->manager->scheduleTask($task);
		self::assertNotNull($task->getId());
		self::assertEquals(Task::STATUS_SCHEDULED, $task->getStatus());

		// Task object retrieved from db is up-to-date
		$task2 = $this->manager->getTask($task->getId());
		self::assertEquals($task->getId(), $task2->getId());
		self::assertEquals(['audio' => $audioId], $task2->getInput());
		self::assertNull($task2->getOutput());
		self::assertEquals(Task::STATUS_SCHEDULED, $task2->getStatus());

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskSuccessfulEvent::class));

		$this->manager->setTaskProgress($task2->getId(), 0.1);
		$input = $this->manager->prepareInputData($task2);
		self::assertTrue(isset($input['audio']));
		self::assertInstanceOf(File::class, $input['audio']);
		self::assertEquals($audioId, $input['audio']->getId());

		// Provider returns the raw file contents wrapped in a FileShaped object, including a file extension
		$this->manager->setTaskResult($task2->getId(), null, ['spectrogram' => new FileShaped(EShapeType::Image, 'World', 'png')]);

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_SUCCESSFUL, $task->getStatus());
		self::assertEquals(1, $task->getProgress());
		self::assertTrue(isset($task->getOutput()['spectrogram']));
		$node = $this->rootFolder->getFirstNodeByIdInPath($task->getOutput()['spectrogram'], '/' . $this->rootFolder->getAppDataDirectoryName() . '/');
		self::assertNotNull($node);
		self::assertInstanceOf(File::class, $node);
		self::assertEquals('World', $node->getContent());
		// The extension carried by the FileShaped object is applied to the stored file name
		self::assertStringEndsWith('.png', $node->getName());
	}

	public function testAsyncProviderWithFilesShouldBeRegisteredAndRunReturningFileIds(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingTaskTypes')->willReturn([
			new ServiceRegistration('test', AudioToImage::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', AsyncProvider::class)
		]);
		$user = $this->createMock(IUser::class);
		$user->expects($this->any())->method('getUID')->willReturn('testuser');
		$mount = $this->createMock(ICachedMountInfo::class);
		$mount->expects($this->any())->method('getUser')->willReturn($user);
		$this->userMountCache->expects($this->any())->method('getMountsForFileId')->willReturn([$mount]);
		self::assertCount(1, $this->manager->getAvailableTaskTypes());
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());

		self::assertTrue($this->manager->hasProviders());
		$audioId = $this->getFile('audioInput', 'Hello')->getId();
		$task = new Task(AudioToImage::ID, ['audio' => $audioId], 'test', 'testuser');
		self::assertNull($task->getId());
		self::assertEquals(Task::STATUS_UNKNOWN, $task->getStatus());
		$this->manager->scheduleTask($task);
		self::assertNotNull($task->getId());
		self::assertEquals(Task::STATUS_SCHEDULED, $task->getStatus());

		// Task object retrieved from db is up-to-date
		$task2 = $this->manager->getTask($task->getId());
		self::assertEquals($task->getId(), $task2->getId());
		self::assertEquals(['audio' => $audioId], $task2->getInput());
		self::assertNull($task2->getOutput());
		self::assertEquals(Task::STATUS_SCHEDULED, $task2->getStatus());

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskSuccessfulEvent::class));

		$this->manager->setTaskProgress($task2->getId(), 0.1);
		$input = $this->manager->prepareInputData($task2);
		self::assertTrue(isset($input['audio']));
		self::assertInstanceOf(File::class, $input['audio']);
		self::assertEquals($audioId, $input['audio']->getId());

		$outputFileId = $this->getFile('audioOutput', 'World')->getId();

		$this->manager->setTaskResult($task2->getId(), null, ['spectrogram' => $outputFileId], true);

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_SUCCESSFUL, $task->getStatus());
		self::assertEquals(1, $task->getProgress());
		self::assertTrue(isset($task->getOutput()['spectrogram']));
		$node = $this->rootFolder->getFirstNodeById($task->getOutput()['spectrogram']);
		self::assertNotNull($node, 'fileId:' . $task->getOutput()['spectrogram']);
		self::assertInstanceOf(File::class, $node);
		self::assertEquals('World', $node->getContent());
	}

	public function testNonexistentTask(): void {
		$this->expectException(NotFoundException::class);
		$this->manager->getTask(2147483646);
	}

	/**
	 * Insert a task without going through a provider, to control its timestamps and status.
	 */
	private function insertTask(int $status, ?int $scheduledAt, ?int $startedAt): DbTask {
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$task->setStatus($status);
		$task->setScheduledAt($scheduledAt);
		$task->setStartedAt($startedAt);
		/** @var DbTask $entity */
		$entity = $this->taskMapper->insert(DbTask::fromPublicTask($task));
		return $entity;
	}

	public function testCountTasks(): void {
		// Far in the future, so that tasks of other tests are outside of the window
		$now = time() + 365 * 24 * 3600;
		$window = $now - 7200;
		$totalBefore = $this->manager->countTasks();
		$entities = [];

		try {
			// Scheduled within the window, picked up after 1 minute
			$entities[] = $this->insertTask(Task::STATUS_SUCCESSFUL, $now - 3600, $now - 3540);
			// Scheduled within the window, picked up after 10 minutes
			$entities[] = $this->insertTask(Task::STATUS_SUCCESSFUL, $now - 3600, $now - 3000);
			// Scheduled within the window, picked up after 10 minutes, but failed
			$entities[] = $this->insertTask(Task::STATUS_FAILED, $now - 3600, $now - 3000);
			// Scheduled within the window, never picked up
			$entities[] = $this->insertTask(Task::STATUS_CANCELLED, $now - 3600, null);
			// Scheduled before the window, picked up after 10 minutes
			$entities[] = $this->insertTask(Task::STATUS_SUCCESSFUL, $now - 90000, $now - 89400);

			self::assertEquals($totalBefore + 5, $this->manager->countTasks());
			self::assertEquals(4, $this->manager->countTasks(scheduleAfter: $window));
			self::assertEquals(1, $this->manager->countTasks(status: Task::STATUS_FAILED, scheduleAfter: $window));
			// Tasks that were never picked up are not counted as slow
			self::assertEquals(2, $this->manager->countTasks(scheduleAfter: $window, minPickupDelay: 60 * 4));
			self::assertEquals(1, $this->manager->countTasks(status: Task::STATUS_SUCCESSFUL, scheduleAfter: $window, minPickupDelay: 60 * 4));
			self::assertEquals(0, $this->manager->countTasks(scheduleAfter: $window, minPickupDelay: 60 * 20));
			self::assertEquals(4, $this->manager->countTasks(taskTypeIds: [TextToText::ID], scheduleAfter: $window));
			self::assertEquals(0, $this->manager->countTasks(taskTypeIds: [TextToImage::ID], scheduleAfter: $window));
		} finally {
			foreach ($entities as $entity) {
				$this->taskMapper->delete($entity);
			}
		}
	}

	public function testOldTasksShouldBeCleanedUp(): void {
		$currentTime = new \DateTime('now');
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->expects($this->any())->method('getDateTime')->willReturnCallback(fn () => $currentTime);
		$timeFactory->expects($this->any())->method('getTime')->willReturnCallback(fn () => $currentTime->getTimestamp());

		$this->taskMapper = new TaskMapper(
			Server::get(IDBConnection::class),
			$timeFactory,
		);

		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		self::assertCount(1, $this->manager->getAvailableTaskTypes());
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());
		self::assertTrue($this->manager->hasProviders());
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$this->manager->scheduleTask($task);

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskSuccessfulEvent::class));

		$backgroundJob = new SynchronousBackgroundJob(
			Server::get(ITimeFactory::class),
			$this->manager,
			$this->jobList,
			Server::get(LoggerInterface::class),
		);
		$backgroundJob->start($this->jobList);

		$task = $this->manager->getTask($task->getId());

		$currentTime = $currentTime->add(new \DateInterval('P1Y'));
		// run background job
		$bgJob = new RemoveOldTasksBackgroundJob(
			$timeFactory,
			$this->manager,
			$this->taskMapper,
			Server::get(LoggerInterface::class),
			Server::get(IAppDataFactory::class),
		);
		$bgJob->setArgument([]);
		$bgJob->start($this->jobList);

		$this->expectException(NotFoundException::class);
		$this->manager->getTask($task->getId());
	}

	public function testStaleTaskFilesSweepShouldKeepTheFilesOfProtectedTasks(): void {
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', AsyncProvider::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingTaskTypes')->willReturn([
			new ServiceRegistration('test', AudioToImage::class)
		]);

		$user = $this->createMock(IUser::class);
		$user->expects($this->any())->method('getUID')->willReturn(self::TEST_USER);
		$mount = $this->createMock(ICachedMountInfo::class);
		$mount->expects($this->any())->method('getUser')->willReturn($user);
		$this->userMountCache->expects($this->any())->method('getMountsForFileId')
			->willReturn([$mount]);

		$appData = Server::get(IAppDataFactory::class)->get('core');
		try {
			$taskFilesFolder = $appData->getFolder('TaskProcessing');
		} catch (\OCP\Files\NotFoundException) {
			$taskFilesFolder = $appData->newFolder('TaskProcessing');
		}

		$tasks = [];
		try {
			// A finished task whose files must be kept
			$protectedTask = new Task(AudioToImage::ID, ['audio' => $this->getFile('audioInputSweepProtected', 'Hello')->getId()], 'test', self::TEST_USER);
			$protectedTask->setAllowCleanup(false);
			$this->manager->scheduleTask($protectedTask);
			$this->manager->setTaskResult($protectedTask->getId(), null, ['spectrogram' => 'World']);
			$tasks[] = $this->manager->getTask($protectedTask->getId());

			// A finished task which the aging cleanup may remove with its files
			$task = new Task(AudioToImage::ID, ['audio' => $this->getFile('audioInputSweepCleanable', 'Hello')->getId()], 'test', self::TEST_USER);
			$this->manager->scheduleTask($task);
			$this->manager->setTaskResult($task->getId(), null, ['spectrogram' => 'World']);
			$tasks[] = $this->manager->getTask($task->getId());

			$protectedFileId = $tasks[0]->getOutput()['spectrogram'];
			$cleanableFileId = $tasks[1]->getOutput()['spectrogram'];
			$appDataPath = '/' . $this->rootFolder->getAppDataDirectoryName() . '/core/TaskProcessing/';
			self::assertNotNull($this->rootFolder->getFirstNodeByIdInPath($protectedFileId, $appDataPath));
			self::assertNotNull($this->rootFolder->getFirstNodeByIdInPath($cleanableFileId, $appDataPath));

			// A file which no task row references anymore
			$orphanFile = $taskFilesFolder->newFile('stale-orphan-file-check', 'Hello');

			// The negative age makes every file count as stale
			$this->manager->clearStaleTaskProcessingFiles($taskFilesFolder, -1);

			self::assertNotNull($this->rootFolder->getFirstNodeByIdInPath($protectedFileId, $appDataPath), 'The file of the protected task should be kept');
			self::assertNull($this->rootFolder->getFirstNodeByIdInPath($cleanableFileId, $appDataPath), 'The file of the unprotected task should be deleted');
			self::assertNull($this->rootFolder->getFirstNodeByIdInPath($orphanFile->getId(), $appDataPath), 'The orphan file should be deleted');
			self::assertNotNull($this->taskMapper->find($tasks[0]->getId()));
		} finally {
			foreach ($tasks as $task) {
				$this->taskMapper->delete(DbTask::fromPublicTask($task));
			}
			if (isset($protectedFileId)) {
				$this->rootFolder->getFirstNodeByIdInPath($protectedFileId, $appDataPath)?->delete();
			}
		}
	}

	public function testStaleTaskFilesSweepShouldKeepTheFilesOfProtectedTasksWithUnavailableType(): void {
		$appData = Server::get(IAppDataFactory::class)->get('core');
		try {
			$taskFilesFolder = $appData->getFolder('TaskProcessing');
		} catch (\OCP\Files\NotFoundException) {
			$taskFilesFolder = $appData->newFolder('TaskProcessing');
		}
		$storedFile = $taskFilesFolder->newFile('unavailable-type-file-check', 'Hello');

		// A task of a type which is not available anymore, e.g. because its provider app was removed
		$task = new Task('gone:unavailabletype', ['audio' => $storedFile->getId()], 'test', self::TEST_USER);
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$task->setOutput(['spectrogram' => $storedFile->getId()]);
		$task->setAllowCleanup(false);
		/** @var DbTask $entity */
		$entity = $this->taskMapper->insert(DbTask::fromPublicTask($task));
		try {
			// The negative age makes every file count as stale
			$this->manager->clearStaleTaskProcessingFiles($taskFilesFolder, -1);

			self::assertNotNull(
				$this->rootFolder->getFirstNodeByIdInPath($storedFile->getId(), '/' . $this->rootFolder->getAppDataDirectoryName() . '/core/TaskProcessing/'),
				'The file of the protected task with unavailable type should be kept'
			);
		} finally {
			$this->taskMapper->delete($entity);
			$storedFile->delete();
		}
	}

	public function testShouldTransparentlyHandleTextProcessingProviders(): void {
		$this->registrationContext->expects($this->any())->method('getTextProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulTextProcessingSummaryProvider::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
		]);
		$taskTypes = $this->manager->getAvailableTaskTypes();
		self::assertCount(1, $taskTypes);
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());
		self::assertTrue(isset($taskTypes[TextToTextSummary::ID]));
		self::assertTrue($this->manager->hasProviders());
		$task = new Task(TextToTextSummary::ID, ['input' => 'Hello'], 'test', null);
		$this->manager->scheduleTask($task);

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskSuccessfulEvent::class));

		$backgroundJob = new SynchronousBackgroundJob(
			Server::get(ITimeFactory::class),
			$this->manager,
			$this->jobList,
			Server::get(LoggerInterface::class),
		);
		$backgroundJob->start($this->jobList);

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_SUCCESSFUL, $task->getStatus());
		self::assertIsArray($task->getOutput());
		self::assertTrue(isset($task->getOutput()['output']));
		self::assertEquals('Hello Summarize', $task->getOutput()['output']);
		self::assertTrue($this->providers[SuccessfulTextProcessingSummaryProvider::class]->ran);
	}

	public function testShouldTransparentlyHandleFailingTextProcessingProviders(): void {
		$this->registrationContext->expects($this->any())->method('getTextProcessingProviders')->willReturn([
			new ServiceRegistration('test', FailingTextProcessingSummaryProvider::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
		]);
		$taskTypes = $this->manager->getAvailableTaskTypes();
		self::assertCount(1, $taskTypes);
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());
		self::assertTrue(isset($taskTypes[TextToTextSummary::ID]));
		self::assertTrue($this->manager->hasProviders());
		$task = new Task(TextToTextSummary::ID, ['input' => 'Hello'], 'test', null);
		$this->manager->scheduleTask($task);

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskFailedEvent::class));

		$backgroundJob = new SynchronousBackgroundJob(
			Server::get(ITimeFactory::class),
			$this->manager,
			$this->jobList,
			Server::get(LoggerInterface::class),
		);
		$backgroundJob->start($this->jobList);

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_FAILED, $task->getStatus());
		self::assertTrue($task->getOutput() === null);
		self::assertEquals('ERROR', $task->getErrorMessage());
		self::assertTrue($this->providers[FailingTextProcessingSummaryProvider::class]->ran);
	}

	public function testShouldTransparentlyHandleText2ImageProviders(): void {
		$this->registrationContext->expects($this->any())->method('getTextToImageProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulTextToImageProvider::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
		]);
		$taskTypes = $this->manager->getAvailableTaskTypes();
		self::assertCount(1, $taskTypes);
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());
		self::assertTrue(isset($taskTypes[TextToImage::ID]));
		self::assertTrue($this->manager->hasProviders());
		$task = new Task(TextToImage::ID, ['input' => 'Hello', 'numberOfImages' => 3], 'test', null);
		$this->manager->scheduleTask($task);

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskSuccessfulEvent::class));

		$backgroundJob = new SynchronousBackgroundJob(
			Server::get(ITimeFactory::class),
			$this->manager,
			$this->jobList,
			Server::get(LoggerInterface::class),
		);
		$backgroundJob->start($this->jobList);

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_SUCCESSFUL, $task->getStatus());
		self::assertIsArray($task->getOutput());
		self::assertTrue(isset($task->getOutput()['images']));
		self::assertIsArray($task->getOutput()['images']);
		self::assertCount(3, $task->getOutput()['images']);
		self::assertTrue($this->providers[SuccessfulTextToImageProvider::class]->ran);
		$node = $this->rootFolder->getFirstNodeByIdInPath($task->getOutput()['images'][0], '/' . $this->rootFolder->getAppDataDirectoryName() . '/');
		self::assertNotNull($node);
		self::assertInstanceOf(File::class, $node);
		self::assertEquals('test', $node->getContent());
	}

	public function testShouldTransparentlyHandleFailingText2ImageProviders(): void {
		$this->registrationContext->expects($this->any())->method('getTextToImageProviders')->willReturn([
			new ServiceRegistration('test', FailingTextToImageProvider::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
		]);
		$taskTypes = $this->manager->getAvailableTaskTypes();
		self::assertCount(1, $taskTypes);
		self::assertCount(1, $this->manager->getAvailableTaskTypeIds());
		self::assertTrue(isset($taskTypes[TextToImage::ID]));
		self::assertTrue($this->manager->hasProviders());
		$task = new Task(TextToImage::ID, ['input' => 'Hello', 'numberOfImages' => 3], 'test', null);
		$this->manager->scheduleTask($task);

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskFailedEvent::class));

		$backgroundJob = new SynchronousBackgroundJob(
			Server::get(ITimeFactory::class),
			$this->manager,
			$this->jobList,
			Server::get(LoggerInterface::class),
		);
		$backgroundJob->start($this->jobList);

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_FAILED, $task->getStatus());
		self::assertTrue($task->getOutput() === null);
		self::assertEquals('ERROR', $task->getErrorMessage());
		self::assertTrue($this->providers[FailingTextToImageProvider::class]->ran);
	}

	public function testMergeProvidersLocalAndEvent() {
		// Arrange: Local provider registered, DIFFERENT external provider via event
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTextProcessingProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getTextToImageProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getSpeechToTextProviders')->willReturn([]);

		$externalProvider = new ExternalProvider(); // ID = 'event:external:provider'
		$this->configureEventDispatcherMock(providersToAdd: [$externalProvider]);
		$this->manager = $this->createManagerInstance();

		// Act
		$providers = $this->manager->getProviders();

		// Assert: Both providers should be present
		self::assertArrayHasKey(SuccessfulSyncProvider::ID, $providers);
		self::assertInstanceOf(SuccessfulSyncProvider::class, $providers[SuccessfulSyncProvider::ID]);
		self::assertArrayHasKey(ExternalProvider::ID, $providers);
		self::assertInstanceOf(ExternalProvider::class, $providers[ExternalProvider::ID]);
		self::assertCount(2, $providers);
	}

	public function testGetProvidersIncludesExternalViaEvent() {
		// Arrange: No local providers, one external provider via event
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getTextProcessingProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getTextToImageProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getSpeechToTextProviders')->willReturn([]);

		$externalProvider = new ExternalProvider();
		$this->configureEventDispatcherMock(providersToAdd: [$externalProvider]);
		$this->manager = $this->createManagerInstance(); // Create manager with configured mocks

		// Act
		$providers = $this->manager->getProviders(); // Returns ID-indexed array

		// Assert
		self::assertArrayHasKey(ExternalProvider::ID, $providers);
		self::assertInstanceOf(ExternalProvider::class, $providers[ExternalProvider::ID]);
		self::assertCount(1, $providers);
		self::assertTrue($this->manager->hasProviders());
	}

	public function testGetAvailableTaskTypesIncludesExternalViaEvent() {
		// Arrange: No local types/providers, one external type and provider via event
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingTaskTypes')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getTextProcessingProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getTextToImageProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getSpeechToTextProviders')->willReturn([]);

		$externalProvider = new ExternalProvider(); // Provides ExternalTaskType
		$externalTaskType = new ExternalTaskType();
		$this->configureEventDispatcherMock(
			providersToAdd: [$externalProvider],
			taskTypesToAdd: [$externalTaskType]
		);
		$this->manager = $this->createManagerInstance();

		// Act
		$availableTypes = $this->manager->getAvailableTaskTypes();

		// Assert
		self::assertArrayHasKey(ExternalTaskType::ID, $availableTypes);
		self::assertContains(ExternalTaskType::ID, $this->manager->getAvailableTaskTypeIds());
		self::assertEquals(ExternalTaskType::ID, $externalProvider->getTaskTypeId(), 'Test Sanity: Provider must handle the Task Type');
		self::assertEquals('External Task Type via Event', $availableTypes[ExternalTaskType::ID]['name']);
		// Check if shapes match the external type/provider
		self::assertArrayHasKey('external_input', $availableTypes[ExternalTaskType::ID]['inputShape']);
		self::assertArrayHasKey('external_output', $availableTypes[ExternalTaskType::ID]['outputShape']);
		self::assertEmpty($availableTypes[ExternalTaskType::ID]['optionalInputShape']); // From ExternalProvider
	}

	public function testLocalProviderWinsConflictWithEvent() {
		// Arrange: Local provider registered, conflicting external provider via event
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTextProcessingProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getTextToImageProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getSpeechToTextProviders')->willReturn([]);

		$conflictingExternalProvider = new ConflictingExternalProvider(); // ID = 'test:sync:success'
		$this->configureEventDispatcherMock(providersToAdd: [$conflictingExternalProvider]);
		$this->manager = $this->createManagerInstance();

		// Act
		$providers = $this->manager->getProviders();

		// Assert: Only the local provider should be present for the conflicting ID
		self::assertArrayHasKey(SuccessfulSyncProvider::ID, $providers);
		self::assertInstanceOf(SuccessfulSyncProvider::class, $providers[SuccessfulSyncProvider::ID]);
		self::assertCount(1, $providers); // Ensure no extra provider was added
	}

	public function testTriggerableProviderWithNoOtherRunningTasks() {
		// Arrange: Local provider registered, conflicting external provider via event
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getTextProcessingProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getTextToImageProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getSpeechToTextProviders')->willReturn([]);

		$externalProvider = $this->createPartialMock(ExternalTriggerableProvider::class, ['trigger']);
		$externalProvider->expects($this->once())->method('trigger');
		$this->configureEventDispatcherMock(providersToAdd: [$externalProvider]);
		$this->manager = $this->createManagerInstance();

		// Act
		$task = new Task($externalProvider->getTaskTypeId(), ['input' => ''], 'tests', null);
		$this->manager->scheduleTask($task);
	}

	public function testTriggerableProviderWithOtherRunningTasks() {
		// Arrange: Local provider registered, conflicting external provider via event
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getTextProcessingProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getTextToImageProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getSpeechToTextProviders')->willReturn([]);

		$externalProvider = $this->createPartialMock(ExternalTriggerableProvider::class, ['trigger']);
		$externalProvider->expects($this->once())->method('trigger');
		$this->configureEventDispatcherMock(providersToAdd: [$externalProvider]);
		$this->manager = $this->createManagerInstance();

		$task = new Task($externalProvider->getTaskTypeId(), ['input' => ''], 'tests', null);
		$this->manager->scheduleTask($task);
		$this->manager->lockTask($task);

		// Act
		$task = new Task($externalProvider->getTaskTypeId(), ['input' => ''], 'tests', null);
		$this->manager->scheduleTask($task);
	}

	public function testMergeTaskTypesLocalAndEvent() {
		// Arrange: Local type registered, DIFFERENT external type via event
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', AsyncProvider::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingTaskTypes')->willReturn([
			new ServiceRegistration('test', AudioToImage::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTextProcessingProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getTextToImageProviders')->willReturn([]);
		$this->registrationContext->expects($this->any())->method('getSpeechToTextProviders')->willReturn([]);

		$externalTaskType = new ExternalTaskType(); // ID = 'event:external:tasktype'
		$externalProvider = new ExternalProvider(); // Handles 'event:external:tasktype'
		$this->configureEventDispatcherMock(
			providersToAdd: [$externalProvider],
			taskTypesToAdd: [$externalTaskType]
		);
		$this->manager = $this->createManagerInstance();

		// Act
		$availableTypes = $this->manager->getAvailableTaskTypes();
		$availableTypeIds = $this->manager->getAvailableTaskTypeIds();

		// Assert: Both task types should be available
		self::assertContains(AudioToImage::ID, $availableTypeIds);
		self::assertArrayHasKey(AudioToImage::ID, $availableTypes);
		self::assertEquals(AudioToImage::class, $availableTypes[AudioToImage::ID]['name']);

		self::assertContains(ExternalTaskType::ID, $availableTypeIds);
		self::assertArrayHasKey(ExternalTaskType::ID, $availableTypes);
		self::assertEquals('External Task Type via Event', $availableTypes[ExternalTaskType::ID]['name']);

		self::assertCount(2, $availableTypes);
	}

	private function createManagerInstance(): Manager {
		// Clear potentially cached config values if needed
		$this->appConfig->deleteKey('core', 'ai.taskprocessing_type_preferences');

		// Re-create Text2ImageManager if its state matters or mocks change
		$text2imageManager = new \OC\TextToImage\Manager(
			$this->serverContainer,
			$this->coordinator,
			Server::get(LoggerInterface::class),
			$this->jobList,
			Server::get(\OC\TextToImage\Db\TaskMapper::class),
			$this->config, // Use the shared config mock
			Server::get(IAppDataFactory::class),
		);

		return new Manager(
			$this->appConfig,
			$this->coordinator,
			$this->serverContainer,
			Server::get(LoggerInterface::class),
			$this->taskMapper,
			$this->jobList,
			$this->eventDispatcher, // Use the potentially reconfigured mock
			Server::get(IAppDataFactory::class),
			$this->rootFolder,
			$text2imageManager,
			$this->userMountCache,
			Server::get(IClientService::class),
			Server::get(IAppManager::class),
			Server::get(IUserManager::class),
			Server::get(IUserSession::class),
			Server::get(ICacheFactory::class),
			Server::get(IFactory::class),
			Server::get(ITimeFactory::class),
			$this->remoteHostValidator,
			Server::get(ISetupManager::class),
		);
	}

	private function configureEventDispatcherMock(
		array $providersToAdd = [],
		array $taskTypesToAdd = [],
		?int $expectedCalls = null,
	): void {
		$dispatchExpectation = $expectedCalls === null ? $this->any() : $this->exactly($expectedCalls);

		$this->eventDispatcher->expects($dispatchExpectation)
			->method('dispatchTyped')
			->willReturnCallback(function (object $event) use ($providersToAdd, $taskTypesToAdd): void {
				if ($event instanceof GetTaskProcessingProvidersEvent) {
					foreach ($providersToAdd as $providerInstance) {
						$event->addProvider($providerInstance);
					}
					foreach ($taskTypesToAdd as $taskTypeInstance) {
						$event->addTaskType($taskTypeInstance);
					}
				}
			});
	}

	/**
	 * Register a single synchronous provider for TextToText so tasks can be scheduled.
	 *
	 * The integration suite shares one database across tests and does not truncate
	 * between them, so we clear the tasks table first to make the oldest-scheduled
	 * ordering of the claim deterministic for these focused tests.
	 */
	private function registerTextToTextProvider(): void {
		$db = Server::get(IDBConnection::class);
		$db->getQueryBuilder()->delete('taskprocessing_tasks')->executeStatement();

		$this->appConfig->setValueString('core', 'ai.taskprocessing_type_preferences', '', lazy: true);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', SuccessfulSyncProvider::class)
		]);
		self::assertTrue($this->manager->hasProviders());
	}

	public function testClaimReturnsNullWhenNoScheduledTask(): void {
		$this->registerTextToTextProvider();

		// No task scheduled => nothing to claim.
		self::assertNull($this->manager->claimNextScheduledTask([TextToText::ID]));
		self::assertNull($this->manager->claimNextScheduledTask());
	}

	public function testClaimReturnsTaskAndSetsItRunning(): void {
		$this->registerTextToTextProvider();

		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$this->manager->scheduleTask($task);
		self::assertEquals(Task::STATUS_SCHEDULED, $task->getStatus());
		$scheduledId = $task->getId();

		$claimed = $this->manager->claimNextScheduledTask([TextToText::ID]);
		self::assertNotNull($claimed);
		self::assertEquals($scheduledId, $claimed->getId());
		// The returned task object reports RUNNING ...
		self::assertEquals(Task::STATUS_RUNNING, $claimed->getStatus());
		// ... and the change is persisted in the database.
		$persisted = $this->manager->getTask($scheduledId);
		self::assertEquals(Task::STATUS_RUNNING, $persisted->getStatus());
	}

	public function testClaimNeverReturnsTheSameTaskTwice(): void {
		// No-duplicate invariant. We cannot run two truly concurrent DB transactions
		// inside one PHPUnit process, but the structural guarantee is the same: once a
		// task is claimed it is RUNNING (no longer SCHEDULED), so a second claim can
		// never return it again. Under real concurrency, FOR UPDATE SKIP LOCKED enforces
		// the same property by skipping rows another transaction has locked; that path
		// is additionally validated live on nc-ai.
		$this->registerTextToTextProvider();

		$taskA = new Task(TextToText::ID, ['input' => 'A'], 'test', null);
		$this->manager->scheduleTask($taskA);
		$taskB = new Task(TextToText::ID, ['input' => 'B'], 'test', null);
		$this->manager->scheduleTask($taskB);

		$firstClaim = $this->manager->claimNextScheduledTask([TextToText::ID]);
		$secondClaim = $this->manager->claimNextScheduledTask([TextToText::ID]);

		self::assertNotNull($firstClaim);
		self::assertNotNull($secondClaim);
		// Two distinct tasks were handed out, never the same one twice.
		self::assertNotEquals($firstClaim->getId(), $secondClaim->getId());
		self::assertEqualsCanonicalizing(
			[$taskA->getId(), $taskB->getId()],
			[$firstClaim->getId(), $secondClaim->getId()],
		);

		// Both are now RUNNING and the queue is drained.
		self::assertEquals(Task::STATUS_RUNNING, $this->manager->getTask($taskA->getId())->getStatus());
		self::assertEquals(Task::STATUS_RUNNING, $this->manager->getTask($taskB->getId())->getStatus());
		self::assertNull($this->manager->claimNextScheduledTask([TextToText::ID]));
	}

	public function testClaimNeverMarksTaskFailed(): void {
		$this->registerTextToTextProvider();

		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$this->manager->scheduleTask($task);
		$id = $task->getId();

		$claimed = $this->manager->claimNextScheduledTask([TextToText::ID]);
		self::assertNotNull($claimed);

		// Claiming only ever transitions SCHEDULED -> RUNNING, never to FAILED/CANCELLED.
		self::assertNotEquals(Task::STATUS_FAILED, $claimed->getStatus());
		self::assertNotEquals(Task::STATUS_CANCELLED, $claimed->getStatus());
		$persisted = $this->manager->getTask($id);
		self::assertNotEquals(Task::STATUS_FAILED, $persisted->getStatus());
		self::assertNotEquals(Task::STATUS_CANCELLED, $persisted->getStatus());
		self::assertEquals(Task::STATUS_RUNNING, $persisted->getStatus());
		self::assertNull($persisted->getErrorMessage());
	}

	public function testClaimRespectsTaskTypeFilter(): void {
		$this->registerTextToTextProvider();

		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$this->manager->scheduleTask($task);

		// A type that does not match the only scheduled task must not be claimed.
		self::assertNull($this->manager->claimNextScheduledTask(['some:other:tasktype']));
		// The task is still SCHEDULED and claimable without a filter.
		self::assertEquals(Task::STATUS_SCHEDULED, $this->manager->getTask($task->getId())->getStatus());
		$claimed = $this->manager->claimNextScheduledTask();
		self::assertNotNull($claimed);
		self::assertEquals($task->getId(), $claimed->getId());
	}

	public function testClaimRecordsStartedAt(): void {
		$this->registerTextToTextProvider();

		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$this->manager->scheduleTask($task);
		// A scheduled task has not started yet.
		self::assertNull($this->manager->getTask($task->getId())->getStartedAt());

		$before = time();
		$claimed = $this->manager->claimNextScheduledTask([TextToText::ID]);
		$after = time();

		self::assertNotNull($claimed);
		// started_at is recorded at claim time on the returned task ...
		self::assertNotNull($claimed->getStartedAt());
		self::assertGreaterThanOrEqual($before, $claimed->getStartedAt());
		self::assertLessThanOrEqual($after, $claimed->getStartedAt());
		// ... and persisted in the database (since the worker receives the task already
		// RUNNING, the later setTaskStatus SCHEDULED -> RUNNING edge is skipped and would
		// otherwise never write started_at).
		$persisted = $this->manager->getTask($task->getId());
		self::assertNotNull($persisted->getStartedAt());
		self::assertGreaterThanOrEqual($before, $persisted->getStartedAt());
		self::assertLessThanOrEqual($after, $persisted->getStartedAt());
	}

	public function testLockTaskDoesNotResurrectFinishedTask(): void {
		// Regression guard for the lockTask claim path (used by the SQLite fallback and the
		// external-provider API claim). lockTask must only ever transition SCHEDULED -> RUNNING.
		// If another worker finished a task (SUCCESSFUL/FAILED) between the SELECT and this
		// UPDATE, lockTask must NOT flip it back to RUNNING -- otherwise a completed task is
		// resurrected and processed twice. (The previous `status != RUNNING` guard let a
		// SUCCESSFUL/FAILED row be re-locked.)
		$this->registerTextToTextProvider();

		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$this->manager->scheduleTask($task);
		$id = $task->getId();

		// Simulate another worker having already finished the task.
		$entity = $this->taskMapper->find($id);
		$entity->setStatus(Task::STATUS_SUCCESSFUL);
		$this->taskMapper->update($entity);

		// Attempting to claim the (now SUCCESSFUL) task must be a no-op.
		$affected = $this->taskMapper->lockTask($this->taskMapper->find($id));

		self::assertSame(0, $affected, 'lockTask must not claim a task that is no longer SCHEDULED');
		self::assertEquals(Task::STATUS_SUCCESSFUL, $this->manager->getTask($id)->getStatus());
	}

	/**
	 * Schedule and claim a TextToText task, then pretend its last update happened the given number of seconds ago.
	 */
	private function createRunningTaskLastUpdated(int $secondsAgo): Task {
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$this->manager->scheduleTask($task);
		self::assertNotNull($this->manager->claimNextScheduledTask([TextToText::ID]));
		$this->setLastUpdated($task, $secondsAgo);
		return $task;
	}

	private function setLastUpdated(Task $task, int $secondsAgo): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('taskprocessing_tasks')
			->set('last_updated', $qb->createNamedParameter(time() - $secondsAgo, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($task->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private function runFailStuckTasksBackgroundJob(): void {
		$bgJob = new FailStuckTasksBackgroundJob(
			Server::get(ITimeFactory::class),
			$this->manager,
			Server::get(LoggerInterface::class),
		);
		$bgJob->setArgument([]);
		$bgJob->start($this->jobList);
	}

	public function testStuckRunningTaskShouldBeFailed(): void {
		$this->registerTextToTextProvider();
		$task = $this->createRunningTaskLastUpdated(Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS + 60);

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskFailedEvent::class));

		$before = time();
		$this->runFailStuckTasksBackgroundJob();

		$task = $this->manager->getTask($task->getId());
		self::assertEquals(Task::STATUS_FAILED, $task->getStatus());
		self::assertNotNull($task->getErrorMessage());
		self::assertEquals('The task took too long and was aborted.', $task->getUserFacingErrorMessage());
		self::assertGreaterThanOrEqual($before, $task->getEndedAt());
	}

	public function testRecentlyUpdatedRunningTaskShouldNotBeFailed(): void {
		$this->registerTextToTextProvider();
		$task = $this->createRunningTaskLastUpdated(Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS - 60);

		$this->runFailStuckTasksBackgroundJob();

		self::assertEquals(Task::STATUS_RUNNING, $this->manager->getTask($task->getId())->getStatus());
	}

	public function testRunningTaskOfSlowProviderShouldNotBeFailedBeforeMultipleOfExpectedRuntime(): void {
		$this->providers[SuccessfulSyncProvider::class] = new class extends SuccessfulSyncProvider {
			#[\Override]
			public function getExpectedRuntime(): int {
				return Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS;
			}
		};
		$this->registerTextToTextProvider();
		$timeout = Manager::STUCK_TASK_EXPECTED_RUNTIME_FACTOR * Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS;
		$task = $this->createRunningTaskLastUpdated($timeout - 60);

		$this->runFailStuckTasksBackgroundJob();
		self::assertEquals(Task::STATUS_RUNNING, $this->manager->getTask($task->getId())->getStatus());

		$this->setLastUpdated($task, $timeout + 60);
		$this->runFailStuckTasksBackgroundJob();
		self::assertEquals(Task::STATUS_FAILED, $this->manager->getTask($task->getId())->getStatus());
	}

	public function testOldScheduledTaskShouldNotBeFailed(): void {
		$this->registerTextToTextProvider();
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$this->manager->scheduleTask($task);
		$this->setLastUpdated($task, Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS + 60);

		$this->runFailStuckTasksBackgroundJob();

		self::assertEquals(Task::STATUS_SCHEDULED, $this->manager->getTask($task->getId())->getStatus());
	}

	public function testFailRunningTaskShouldNotOverwriteTaskUpdatedInTheMeantime(): void {
		$this->registerTextToTextProvider();
		$task = $this->createRunningTaskLastUpdated(Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS + 60);
		$staleEntity = $this->taskMapper->find($task->getId());

		$this->manager->setTaskProgress($task->getId(), 0.5);

		self::assertFalse($this->taskMapper->failRunningTask($staleEntity, 'error', 'user facing error'));
		self::assertEquals(Task::STATUS_RUNNING, $this->manager->getTask($task->getId())->getStatus());
	}

	public function testTaskClaimedAfterLongQueueTimeShouldNotBeFailed(): void {
		$this->registerTextToTextProvider();
		$task = new Task(TextToText::ID, ['input' => 'Hello'], 'test', null);
		$this->manager->scheduleTask($task);
		$this->setLastUpdated($task, Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS + 60);
		self::assertNotNull($this->manager->claimNextScheduledTask([TextToText::ID]));

		$this->runFailStuckTasksBackgroundJob();

		self::assertEquals(Task::STATUS_RUNNING, $this->manager->getTask($task->getId())->getStatus());
	}

	public function testLateWorkerShouldNotReviveFailedStuckTask(): void {
		$this->registerTextToTextProvider();
		$task = $this->createRunningTaskLastUpdated(Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS + 60);
		$this->runFailStuckTasksBackgroundJob();

		self::assertFalse($this->manager->setTaskProgress($task->getId(), 0.5));
		self::assertEquals(Task::STATUS_FAILED, $this->manager->getTask($task->getId())->getStatus());

		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');
		$this->manager->setTaskResult($task->getId(), null, ['output' => 'Hello']);
		self::assertEquals(Task::STATUS_FAILED, $this->manager->getTask($task->getId())->getStatus());
	}

	public function testUnparseableStuckTaskShouldNotStopOtherStuckTasksFromBeingFailed(): void {
		$this->registerTextToTextProvider();
		$brokenTask = $this->createRunningTaskLastUpdated(Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS + 60);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('taskprocessing_tasks')
			->set('input', $qb->createNamedParameter('{'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($brokenTask->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$task = $this->createRunningTaskLastUpdated(Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS + 60);

		$this->eventDispatcher->expects($this->once())->method('dispatchTyped')->with(new IsInstanceOf(TaskFailedEvent::class));

		$this->runFailStuckTasksBackgroundJob();

		self::assertEquals(Task::STATUS_FAILED, $this->taskMapper->find($brokenTask->getId())->getStatus());
		self::assertEquals(Task::STATUS_FAILED, $this->manager->getTask($task->getId())->getStatus());
	}

	public function testFailStuckTasksShouldStopAtLimitAndLeaveTheRestForTheNextCall(): void {
		$this->registerTextToTextProvider();
		$tasks = [];
		for ($i = 0; $i < 3; $i++) {
			$tasks[] = $this->createRunningTaskLastUpdated(Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS + 60);
		}

		self::assertSame(2, $this->manager->failStuckTasks(2));
		self::assertEquals(Task::STATUS_FAILED, $this->manager->getTask($tasks[0]->getId())->getStatus());
		self::assertEquals(Task::STATUS_FAILED, $this->manager->getTask($tasks[1]->getId())->getStatus());
		self::assertEquals(Task::STATUS_RUNNING, $this->manager->getTask($tasks[2]->getId())->getStatus());

		self::assertSame(1, $this->manager->failStuckTasks(2));
		self::assertEquals(Task::STATUS_FAILED, $this->manager->getTask($tasks[2]->getId())->getStatus());
	}

	public function testFailStuckTasksShouldPagePastTasksThatAreNotStuckYet(): void {
		$this->providers[SuccessfulSyncProvider::class] = new class extends SuccessfulSyncProvider {
			#[\Override]
			public function getExpectedRuntime(): int {
				return Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS;
			}
		};
		$this->registerTextToTextProvider();
		$timeout = Manager::STUCK_TASK_EXPECTED_RUNTIME_FACTOR * Manager::STUCK_TASK_MIN_TIMEOUT_SECONDS;
		$notStuckTasks = [
			$this->createRunningTaskLastUpdated($timeout - 60),
			$this->createRunningTaskLastUpdated($timeout - 60),
		];
		$stuckTask = $this->createRunningTaskLastUpdated($timeout + 60);

		self::assertSame(1, $this->manager->failStuckTasks(2));

		self::assertEquals(Task::STATUS_FAILED, $this->manager->getTask($stuckTask->getId())->getStatus());
		foreach ($notStuckTasks as $task) {
			self::assertEquals(Task::STATUS_RUNNING, $this->manager->getTask($task->getId())->getStatus());
		}
	}

	public function testTasksOfDeletedUserShouldBeCleanedUp(): void {
		$userManager = Server::get(IUserManager::class);
		if (!$userManager->userExists(self::TEST_USER2)) {
			$userManager->createUser(self::TEST_USER2, 'test');
		}

		// Start from a clean slate for all three task tables
		$db = Server::get(IDBConnection::class);
		foreach (['taskprocessing_tasks', 'textprocessing_tasks', 'text2image_tasks'] as $table) {
			$db->getQueryBuilder()->delete($table)->executeStatement();
		}

		$this->appConfig->setValueString('core', 'ai.taskprocessing_type_preferences', '', lazy: true);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingTaskTypes')->willReturn([
			new ServiceRegistration('test', AudioToImage::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', AsyncProvider::class)
		]);

		$user = $this->createMock(IUser::class);
		$user->expects($this->any())->method('getUID')->willReturn(self::TEST_USER);
		$mount = $this->createMock(ICachedMountInfo::class);
		$mount->expects($this->any())->method('getUser')->willReturn($user);
		$user2 = $this->createMock(IUser::class);
		$user2->expects($this->any())->method('getUID')->willReturn(self::TEST_USER2);
		$mount2 = $this->createMock(ICachedMountInfo::class);
		$mount2->expects($this->any())->method('getUser')->willReturn($user2);
		$this->userMountCache->expects($this->any())->method('getMountsForFileId')
			->willReturn([$mount, $mount2]);

		// A finished task of the deleted user with an output file stored in appdata
		$audioId = $this->getFile('audioInput', 'Hello')->getId();
		$fileTask = new Task(AudioToImage::ID, ['audio' => $audioId], 'test', self::TEST_USER);
		$this->manager->scheduleTask($fileTask);
		$this->manager->setTaskResult($fileTask->getId(), null, ['spectrogram' => 'World']);
		$fileTask = $this->manager->getTask($fileTask->getId());
		$outputFileId = $fileTask->getOutput()['spectrogram'];
		$appDataPath = '/' . $this->rootFolder->getAppDataDirectoryName() . '/';
		$outputNode = $this->rootFolder->getFirstNodeByIdInPath($outputFileId, $appDataPath);
		self::assertInstanceOf(File::class, $outputNode);

		// A task exempt from the aging cleanup
		$exemptTask = new Task(AudioToImage::ID, ['audio' => $audioId], 'test', self::TEST_USER);
		$exemptTask->setAllowCleanup(false);
		$this->manager->scheduleTask($exemptTask);

		// A task that is still scheduled
		$scheduledTask = new Task(AudioToImage::ID, ['audio' => $audioId], 'test', self::TEST_USER);
		$this->manager->scheduleTask($scheduledTask);

		// A task of another user that must survive the cleanup
		$audioId2 = $this->rootFolder->getUserFolder(self::TEST_USER2)->newFile('audioInputOther', 'Hello')->getId();
		$otherTask = new Task(AudioToImage::ID, ['audio' => $audioId2], 'test', self::TEST_USER2);
		$this->manager->scheduleTask($otherTask);

		// Legacy text processing and text to image tasks of the deleted user
		$textProcessingTaskMapper = Server::get(\OC\TextProcessing\Db\TaskMapper::class);
		$textProcessingTaskMapper->insert(\OC\TextProcessing\Db\Task::fromParams([
			'type' => 'Test:Type',
			'input' => 'Hello',
			'status' => Task::STATUS_SUCCESSFUL,
			'userId' => self::TEST_USER,
			'appId' => 'test',
			'identifier' => 'test',
			'lastUpdated' => time(),
		]));
		$textProcessingTaskMapper->insert(\OC\TextProcessing\Db\Task::fromParams([
			'type' => 'Test:Type',
			'input' => 'Hello',
			'status' => Task::STATUS_SUCCESSFUL,
			'userId' => self::TEST_USER2,
			'appId' => 'test',
			'identifier' => 'test',
			'lastUpdated' => time(),
		]));
		$t2iTaskMapper = Server::get(\OC\TextToImage\Db\TaskMapper::class);
		$t2iTask = $t2iTaskMapper->insert(\OC\TextToImage\Db\Task::fromParams([
			'input' => 'A cat',
			'status' => Task::STATUS_SUCCESSFUL,
			'userId' => self::TEST_USER,
			'appId' => 'test',
			'numberOfImages' => 2,
			'completionExpectedAt' => new \DateTime(),
			'identifier' => 'test',
			'lastUpdated' => new \DateTime(),
		]));
		$t2iTask2 = $t2iTaskMapper->insert(\OC\TextToImage\Db\Task::fromParams([
			'input' => 'A dog',
			'status' => Task::STATUS_SUCCESSFUL,
			'userId' => self::TEST_USER2,
			'appId' => 'test',
			'numberOfImages' => 2,
			'completionExpectedAt' => new \DateTime(),
			'identifier' => 'test',
			'lastUpdated' => new \DateTime(),
		]));

		// A text to image result folder in appdata for the legacy task of the deleted user
		$appData = Server::get(IAppDataFactory::class)->get('core');
		try {
			$t2iFolder = $appData->getFolder('text2image');
		} catch (\OCP\Files\NotFoundException) {
			$t2iFolder = $appData->newFolder('text2image');
		}
		$t2iFolder->newFolder((string)$t2iTask->getId());
		try {
			$t2iFolder->getFolder((string)$t2iTask->getId());
		} catch (\OCP\Files\NotFoundException $e) {
			self::fail('Test setup: the text to image task folder should exist before the cleanup');
		}

		$listener = new UserDeletedTaskCleanupListener(
			$this->manager,
			$textProcessingTaskMapper,
			$this->text2imageManager,
			Server::get(LoggerInterface::class),
		);
		$deletedUser = $userManager->get(self::TEST_USER);
		self::assertNotNull($deletedUser);
		$listener->handle(new UserDeletedEvent($deletedUser));

		// All task processing tasks of the deleted user are gone, whatever their status
		self::assertSame([], $this->taskMapper->findByUserAndTaskType(self::TEST_USER));
		// The other user's task is kept
		self::assertCount(1, $this->taskMapper->findByUserAndTaskType(self::TEST_USER2));
		// The output file in appdata is gone
		self::assertNull($this->rootFolder->getFirstNodeByIdInPath($outputFileId, $appDataPath));

		// The legacy text processing rows of the deleted user are gone, the other user's are kept
		self::assertSame([], $textProcessingTaskMapper->findUserTasksByApp(self::TEST_USER, 'test'));
		self::assertCount(1, $textProcessingTaskMapper->findUserTasksByApp(self::TEST_USER2, 'test'));

		// The legacy text to image rows of the deleted user are gone, the other user's are kept
		self::assertSame([], $t2iTaskMapper->findUserTasksByApp(self::TEST_USER, 'test'));
		self::assertCount(1, $t2iTaskMapper->findUserTasksByApp(self::TEST_USER2, 'test'));
		// The result folder in appdata is gone
		try {
			$t2iFolder->getFolder((string)$t2iTask->getId());
			self::fail('The text to image task folder was not removed');
		} catch (\OCP\Files\NotFoundException $e) {
			// expected
		}
	}

	public function testMigrationShouldQueueCleanUpTasksOfDeletedUsersJob(): void {
		$jobList = Server::get(IJobList::class);
		$jobList->remove(CleanUpTasksOfDeletedUsersBackgroundJob::class);

		$migration = new Version36000Date20261209140000($jobList);
		$migration->postSchemaChange($this->createMock(IOutput::class), static fn () => null, []);

		self::assertTrue($jobList->has(CleanUpTasksOfDeletedUsersBackgroundJob::class, null));

		$jobList->remove(CleanUpTasksOfDeletedUsersBackgroundJob::class);
		self::assertFalse($jobList->has(CleanUpTasksOfDeletedUsersBackgroundJob::class, null));
	}

	public function testBackgroundJobShouldCleanUpTasksOfDeletedUsers(): void {
		$userManager = Server::get(IUserManager::class);
		if (!$userManager->userExists(self::TEST_USER2)) {
			$userManager->createUser(self::TEST_USER2, 'test');
		}
		if ($userManager->userExists(self::TEST_DELETED_USER)) {
			$userManager->get(self::TEST_DELETED_USER)->delete();
		}
		self::assertFalse($userManager->userExists(self::TEST_DELETED_USER));

		// Start from a clean slate for all three task tables
		$db = Server::get(IDBConnection::class);
		foreach (['taskprocessing_tasks', 'textprocessing_tasks', 'text2image_tasks'] as $table) {
			$db->getQueryBuilder()->delete($table)->executeStatement();
		}

		$this->appConfig->setValueString('core', 'ai.taskprocessing_type_preferences', '', lazy: true);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingTaskTypes')->willReturn([
			new ServiceRegistration('test', AudioToImage::class)
		]);
		$this->registrationContext->expects($this->any())->method('getTaskProcessingProviders')->willReturn([
			new ServiceRegistration('test', AsyncProvider::class)
		]);

		$user = $this->createMock(IUser::class);
		$user->expects($this->any())->method('getUID')->willReturn(self::TEST_USER);
		$mount = $this->createMock(ICachedMountInfo::class);
		$mount->expects($this->any())->method('getUser')->willReturn($user);
		$user2 = $this->createMock(IUser::class);
		$user2->expects($this->any())->method('getUID')->willReturn(self::TEST_USER2);
		$mount2 = $this->createMock(ICachedMountInfo::class);
		$mount2->expects($this->any())->method('getUser')->willReturn($user2);
		$this->userMountCache->expects($this->any())->method('getMountsForFileId')
			->willReturn([$mount, $mount2]);

		// A finished task with an output file stored in appdata, scheduled while
		// its owner still existed
		$audioId = $this->getFile('audioInputRepair', 'Hello')->getId();
		$fileTask = new Task(AudioToImage::ID, ['audio' => $audioId], 'test', self::TEST_USER);
		$this->manager->scheduleTask($fileTask);
		$this->manager->setTaskResult($fileTask->getId(), null, ['spectrogram' => 'World']);
		$fileTask = $this->manager->getTask($fileTask->getId());
		$outputFileId = $fileTask->getOutput()['spectrogram'];
		$appDataPath = '/' . $this->rootFolder->getAppDataDirectoryName() . '/';
		self::assertInstanceOf(File::class, $this->rootFolder->getFirstNodeByIdInPath($outputFileId, $appDataPath));

		// Simulate the deletion of the owner: the task row now belongs to a user
		// that no longer exists and is exempt from the aging cleanup
		$qb = $db->getQueryBuilder();
		$qb->update('taskprocessing_tasks')
			->set('user_id', $qb->createNamedParameter(self::TEST_DELETED_USER))
			->set('allow_cleanup', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::TEST_USER)))
			->executeStatement();
		self::assertCount(1, $this->taskMapper->findByUserAndTaskType(self::TEST_DELETED_USER));

		// A task of an existing user that must survive the cleanup
		$audioId2 = $this->rootFolder->getUserFolder(self::TEST_USER2)->newFile('audioInputRepairOther', 'Hello')->getId();
		$otherTask = new Task(AudioToImage::ID, ['audio' => $audioId2], 'test', self::TEST_USER2);
		$this->manager->scheduleTask($otherTask);

		// Legacy text processing and text to image rows of the deleted user
		$textProcessingTaskMapper = Server::get(\OC\TextProcessing\Db\TaskMapper::class);
		$textProcessingTaskMapper->insert(\OC\TextProcessing\Db\Task::fromParams([
			'type' => 'Test:Type',
			'input' => 'Hello',
			'status' => Task::STATUS_SUCCESSFUL,
			'userId' => self::TEST_DELETED_USER,
			'appId' => 'test',
			'identifier' => 'test',
			'lastUpdated' => time(),
		]));
		$textProcessingTaskMapper->insert(\OC\TextProcessing\Db\Task::fromParams([
			'type' => 'Test:Type',
			'input' => 'Hello',
			'status' => Task::STATUS_SUCCESSFUL,
			'userId' => self::TEST_USER2,
			'appId' => 'test',
			'identifier' => 'test',
			'lastUpdated' => time(),
		]));
		$t2iTaskMapper = Server::get(\OC\TextToImage\Db\TaskMapper::class);
		$t2iTask = $t2iTaskMapper->insert(\OC\TextToImage\Db\Task::fromParams([
			'input' => 'A cat',
			'status' => Task::STATUS_SUCCESSFUL,
			'userId' => self::TEST_DELETED_USER,
			'appId' => 'test',
			'numberOfImages' => 2,
			'completionExpectedAt' => new \DateTime(),
			'identifier' => 'test',
			'lastUpdated' => new \DateTime(),
		]));
		$t2iTask2 = $t2iTaskMapper->insert(\OC\TextToImage\Db\Task::fromParams([
			'input' => 'A dog',
			'status' => Task::STATUS_SUCCESSFUL,
			'userId' => self::TEST_USER2,
			'appId' => 'test',
			'numberOfImages' => 2,
			'completionExpectedAt' => new \DateTime(),
			'identifier' => 'test',
			'lastUpdated' => new \DateTime(),
		]));

		// A text to image result folder in appdata for the legacy task of the deleted user
		$appData = Server::get(IAppDataFactory::class)->get('core');
		try {
			$t2iFolder = $appData->getFolder('text2image');
		} catch (\OCP\Files\NotFoundException) {
			$t2iFolder = $appData->newFolder('text2image');
		}
		$t2iFolder->newFolder((string)$t2iTask->getId());

		// The migration queues the cleanup job and the job does the cleanup
		$jobList = Server::get(IJobList::class);
		$jobList->remove(CleanUpTasksOfDeletedUsersBackgroundJob::class);
		$migration = new Version36000Date20261209140000($jobList);
		$migration->postSchemaChange($this->createMock(IOutput::class), static fn () => null, []);
		self::assertTrue($jobList->has(CleanUpTasksOfDeletedUsersBackgroundJob::class, null));

		$job = new CleanUpTasksOfDeletedUsersBackgroundJob(
			Server::get(ITimeFactory::class),
			$db,
			$userManager,
			$this->manager,
			$textProcessingTaskMapper,
			$this->text2imageManager,
			$jobList,
			Server::get(LoggerInterface::class),
		);
		$job->start($jobList);

		// The task rows of the deleted user are gone, the other user's are kept
		self::assertSame([], $this->taskMapper->findByUserAndTaskType(self::TEST_DELETED_USER));
		self::assertCount(1, $this->taskMapper->findByUserAndTaskType(self::TEST_USER2));
		// The output file in appdata is gone
		self::assertNull($this->rootFolder->getFirstNodeByIdInPath($outputFileId, $appDataPath));

		// The legacy text processing rows of the deleted user are gone, the other user's are kept
		self::assertSame([], $textProcessingTaskMapper->findUserTasksByApp(self::TEST_DELETED_USER, 'test'));
		self::assertCount(1, $textProcessingTaskMapper->findUserTasksByApp(self::TEST_USER2, 'test'));

		// The legacy text to image rows of the deleted user are gone, the other user's are kept
		self::assertSame([], $t2iTaskMapper->findUserTasksByApp(self::TEST_DELETED_USER, 'test'));
		self::assertCount(1, $t2iTaskMapper->findUserTasksByApp(self::TEST_USER2, 'test'));
		// The result folder in appdata is gone
		try {
			$t2iFolder->getFolder((string)$t2iTask->getId());
			self::fail('The text to image task folder was not removed');
		} catch (\OCP\Files\NotFoundException $e) {
			// expected
		}
	}
}
