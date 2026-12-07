<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OCA\FederatedFileSharing\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OC\Federation\CloudFederationNotification;
use OC\Federation\CloudFederationProviderManager;
use OC\OCM\OCMDiscoveryService;
use OC\OCM\OCMSignatoryManager;
use OCA\FederatedFileSharing\AddressHandler;
use OCA\FederatedFileSharing\BackgroundJob\RetryJob;
use OCA\FederatedFileSharing\Notifications;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationNotification;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Federation\ICloudFederationShare;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\OCM\Exceptions\OCMProviderException;
use OCP\OCM\IOCMDiscoveryService;
use OCP\OCM\IOCMProvider;
use OCP\OCS\IDiscoveryService;
use OCP\Security\Signature\ISignatureManager;
use OCP\Security\Signature\Model\Signatory;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class NotificationsTest extends \Test\TestCase {
	private AddressHandler&MockObject $addressHandler;
	private IClientService&MockObject $httpClientService;
	private IDiscoveryService&MockObject $discoveryService;
	private IJobList&MockObject $jobList;
	private ICloudFederationProviderManager $cloudFederationProviderManager;
	private ICloudFederationFactory&MockObject $cloudFederationFactory;
	private IEventDispatcher&MockObject $eventDispatcher;
	private LoggerInterface&MockObject $logger;
	private IOCMDiscoveryService&MockObject $ocmDiscoveryService;
	private ISignatureManager&MockObject $signatureManager;
	private OCMSignatoryManager&MockObject $signatoryManager;
	private IAppConfig&MockObject $appConfig;

	protected function setUp(): void {
		parent::setUp();

		$this->jobList = $this->createMock(IJobList::class);
		$this->discoveryService = $this->createMock(IDiscoveryService::class);
		$this->httpClientService = $this->createMock(IClientService::class);
		$this->addressHandler = $this->createMock(AddressHandler::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->cloudFederationProviderManager = $this->createMock(ICloudFederationProviderManager::class);
		$this->cloudFederationFactory = $this->createMock(ICloudFederationFactory::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->ocmDiscoveryService = $this->createMock(IOCMDiscoveryService::class);
		$this->signatureManager = $this->createMock(ISignatureManager::class);
		$this->signatoryManager = $this->createMock(OCMSignatoryManager::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
	}

	/**
	 * @return Notifications|MockObject
	 */
	private function getInstance(array $mockedMethods = []) {
		if (empty($mockedMethods)) {
			return new Notifications(
				$this->addressHandler,
				$this->httpClientService,
				$this->discoveryService,
				$this->jobList,
				$this->cloudFederationProviderManager,
				$this->cloudFederationFactory,
				$this->eventDispatcher,
				$this->logger,
				$this->ocmDiscoveryService,
				$this->signatureManager,
				$this->signatoryManager,
				$this->appConfig,
			);
		}

		return $this->getMockBuilder(Notifications::class)
			->setConstructorArgs(
				[
					$this->addressHandler,
					$this->httpClientService,
					$this->discoveryService,
					$this->jobList,
					$this->cloudFederationProviderManager,
					$this->cloudFederationFactory,
					$this->eventDispatcher,
					$this->logger,
					$this->ocmDiscoveryService,
					$this->signatureManager,
					$this->signatoryManager,
					$this->appConfig,
				]
			)
			->onlyMethods($mockedMethods)
			->getMock();
	}

	public function testSendRemoteSharePermissions(): void {
		$permissions = Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE | Constants::PERMISSION_SHARE;
		$this->addressHandler->method('splitUserRemote')->willReturn(['recipient', 'https://remote.example']);
		$this->addressHandler->method('generateRemoteURL')->willReturn('https://local.example');
		$this->addressHandler->method('urlContainProtocol')->willReturn(true);
		$share = $this->createMock(ICloudFederationShare::class);
		$this->cloudFederationFactory->expects($this->once())
			->method('getCloudFederationShare')
			->with(
				'recipient@https://remote.example',
				'document.odt',
				'',
				'123',
				'owner@local.example',
				'Owner',
				'owner@local.example',
				'Owner',
				'share-secret',
				IShare::TYPE_REMOTE,
				'file',
				$permissions,
			)
			->willReturn($share);
		$this->cloudFederationProviderManager->expects($this->once())
			->method('sendShare')->with($share)->willReturn([]);
		$this->httpClientService->expects($this->never())->method('newClient');

		$this->assertTrue($this->getInstance()->sendRemoteShare(
			'share-secret', 'recipient@remote.example', 'document.odt', '123',
			'Owner', 'owner@local.example', 'Owner', 'owner@local.example',
			IShare::TYPE_REMOTE, $permissions,
		));
	}

	public static function legacyPermissionsProvider(): array {
		return [
			'new share' => ['share', ['token' => 'share-secret']],
			'permission update' => ['permissions', ['token' => 'share-secret', 'permissions' => Constants::PERMISSION_READ]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('legacyPermissionsProvider')]
	public function testLegacyPermissions(string $action, array $expectedFields): void {
		$this->addressHandler->method('urlContainProtocol')->willReturn(true);
		$fields = ['token' => 'share-secret', 'permissions' => Constants::PERMISSION_READ];
		$result = ['success' => true, 'result' => ''];
		$instance = $this->getInstance(['tryOCMEndPoint', 'tryLegacyEndPoint']);
		$instance->expects($this->once())->method('tryOCMEndPoint')
			->with('https://remote.example', $fields, $action)->willReturn(false);
		$instance->expects($this->once())->method('tryLegacyEndPoint')
			->with('https://remote.example', '', $expectedFields)->willReturn($result);

		$this->assertSame($result, $this->invokePrivate($instance, 'tryHttpPostToShareEndpoint', ['https://remote.example', '', $fields, $action]));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'dataTestSendUpdateToRemote')]
	public function testSendUpdateToRemote(int $try, array $httpRequestResult, bool $expected): void {
		$remote = 'http://remote';
		$id = 42;
		$timestamp = 63576;
		$token = 'token';
		$action = 'unshare';
		$instance = $this->getInstance(['tryHttpPostToShareEndpoint', 'getTimestamp']);

		$instance->expects($this->any())->method('getTimestamp')->willReturn($timestamp);

		$instance->expects($this->once())->method('tryHttpPostToShareEndpoint')
			->with($remote, '/' . $id . '/unshare', ['token' => $token, 'data1Key' => 'data1Value', 'remoteId' => $id], $action)
			->willReturn($httpRequestResult);

		// only add background job on first try
		if ($try === 0 && $expected === false) {
			$this->jobList->expects($this->once())->method('add')
				->with(
					RetryJob::class,
					[
						'remote' => $remote,
						'remoteId' => $id,
						'action' => 'unshare',
						'data' => json_encode(['data1Key' => 'data1Value']),
						'token' => $token,
						'try' => $try,
						'lastRun' => $timestamp
					]
				);
		} else {
			$this->jobList->expects($this->never())->method('add');
		}

		$this->assertSame($expected,
			$instance->sendUpdateToRemote($remote, $id, $token, $action, ['data1Key' => 'data1Value'], $try)
		);
	}

	public static function dataTestSendUpdateToRemote(): array {
		return [
			// test if background job is added correctly
			[0, ['success' => true, 'result' => json_encode(['ocs' => ['meta' => ['statuscode' => 200]]])], true],
			[1, ['success' => true, 'result' => json_encode(['ocs' => ['meta' => ['statuscode' => 200]]])], true],
			[0, ['success' => false, 'result' => json_encode(['ocs' => ['meta' => ['statuscode' => 200]]])], false],
			[1, ['success' => false, 'result' => json_encode(['ocs' => ['meta' => ['statuscode' => 200]]])], false],
			// test all combinations of 'statuscode' and 'success'
			[0, ['success' => true, 'result' => json_encode(['ocs' => ['meta' => ['statuscode' => 200]]])], true],
			[0, ['success' => true, 'result' => json_encode(['ocs' => ['meta' => ['statuscode' => 100]]])], true],
			[0, ['success' => true, 'result' => json_encode(['ocs' => ['meta' => ['statuscode' => 400]]])], false],
			[0, ['success' => false, 'result' => json_encode(['ocs' => ['meta' => ['statuscode' => 200]]])], false],
			[0, ['success' => false, 'result' => json_encode(['ocs' => ['meta' => ['statuscode' => 100]]])], false],
			[0, ['success' => false, 'result' => json_encode(['ocs' => ['meta' => ['statuscode' => 400]]])], false],
		];
	}

	private function prepareSignedRemote(): void {
		$this->addressHandler->method('urlContainProtocol')->willReturn(true);
		$ocmProvider = $this->createMock(IOCMProvider::class);
		$ocmProvider->method('isEnabled')->willReturn(true);
		$this->ocmDiscoveryService->method('discover')->willReturn($ocmProvider);
		$this->signatureManager->method('extractIdentityFromUri')->willReturn('local.example');
		$signatory = new Signatory(true);
		$signatory->setKeyId('https://local.example/ocm#signature');
		$this->signatoryManager->method('getLocalSignatory')->willReturn($signatory);
	}

	private static function legacyResult(bool $success): array {
		return [
			'success' => $success,
			'result' => $success ? '{"ocs":{"meta":{"statuscode":200}}}' : '',
		];
	}

	/**
	 * Mocks the requests of a withdrawal and records which ones are sent
	 *
	 * @param array<string, int|null> $statuses status per OCM form, null for no response
	 * @param list<string> $sent
	 */
	private function prepareDelivery(array &$statuses, bool &$ocsWorks, array &$sent): void {
		$this->cloudFederationFactory->method('getCloudFederationNotification')
			->willReturnCallback(static fn (): CloudFederationNotification => new CloudFederationNotification());
		$this->cloudFederationProviderManager->method('sendCloudNotification')
			->willReturnCallback(function (string $url, ICloudFederationNotification $notification) use (&$statuses, &$sent): IResponse {
				$form = isset($notification->getMessage()['senderDomain']) ? 'standard' : 'legacy';
				$sent[] = $form;
				if ($statuses[$form] === null) {
					throw new OCMProviderException('timeout');
				}
				$response = $this->createMock(IResponse::class);
				$response->method('getStatusCode')->willReturn($statuses[$form]);
				return $response;
			});
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(function () use (&$ocsWorks, &$sent): IResponse {
			$sent[] = 'ocs';
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')->willReturn($ocsWorks ? '{"ocs":{"meta":{"statuscode":200}}}' : '');
			return $response;
		});
		$this->httpClientService->method('newClient')->willReturn($client);
	}

	/**
	 * Queued action, attempt, status of the legacy and the standard notification
	 * (null: no response), whether the OCS request works. Then the expected
	 * result, requests and action of an added retry job
	 */
	public static function dataWithdrawalDelivery(): array {
		$cases = [];
		foreach ([200, 201, 204] as $status) {
			$cases["legacy $status"] = ['withdraw', 0, $status, null, false, true, ['legacy'], null];
		}
		foreach ([400, 501] as $refusal) {
			$both = ['legacy', 'standard'];
			$cases["legacy $refusal, standard 201"] = ['withdraw', 0, $refusal, 201, false, true, $both, null];
			foreach ([400, 401, 403, 404] as $status) {
				$cases["legacy $refusal, standard $status is final"] = ['withdraw', 0, $refusal, $status, true, null, $both, null];
			}
			$cases["legacy $refusal, standard 501, OCS works"] = ['withdraw', 0, $refusal, 501, true, true, ['legacy', 'standard', 'ocs'], null];
			$cases["legacy $refusal, standard 501, OCS fails"] = ['withdraw', 0, $refusal, 501, false, false, ['legacy', 'standard', 'ocs'], 'withdraw'];
			foreach ([408, 429, 500, 503, null] as $status) {
				$name = $status ?? 'no response';
				$cases["legacy $refusal, standard $name"] = ['withdraw', 0, $refusal, $status, true, null, $both, 'withdraw_standard'];
				$cases["legacy $refusal, standard $name, later attempt"] = ['withdraw', 3, $refusal, $status, true, null, $both, 'withdraw_standard'];
			}
		}
		foreach ([401, 403, 404, 408, 429, 500, 502, 503, null] as $status) {
			$name = $status ?? 'no response';
			$cases["legacy $name, OCS works"] = ['withdraw', 0, $status, null, true, true, ['legacy', 'ocs'], null];
			$cases["legacy $name, OCS fails"] = ['withdraw', 0, $status, null, false, false, ['legacy', 'ocs'], 'withdraw'];
			$cases["legacy $name, OCS fails, later attempt"] = ['withdraw', 3, $status, null, false, false, ['legacy', 'ocs'], null];
		}
		foreach ([200, 201, 204] as $status) {
			$cases["standard only, $status"] = ['withdraw_standard', 3, null, $status, false, true, ['standard'], null];
		}
		foreach ([400, 403, 501] as $status) {
			$cases["standard only, $status is final"] = ['withdraw_standard', 3, null, $status, true, null, ['standard'], null];
		}
		foreach ([408, 429, 500, 503, null] as $status) {
			$name = $status ?? 'no response';
			$cases["standard only, $name"] = ['withdraw_standard', 3, null, $status, true, false, ['standard'], null];
		}
		return $cases;
	}

	#[DataProvider('dataWithdrawalDelivery')]
	public function testWithdrawalDelivery(string $action, int $try, ?int $legacy, ?int $standard, bool $ocsWorks, ?bool $expected, array $requests, ?string $queued): void {
		$this->prepareSignedRemote();
		$statuses = ['legacy' => $legacy, 'standard' => $standard];
		$sent = [];
		$this->prepareDelivery($statuses, $ocsWorks, $sent);
		$this->jobList->expects($this->exactly($queued === null ? 0 : 1))
			->method('add')
			->with(RetryJob::class, $this->callback(static fn (array $argument): bool => $argument['action'] === $queued && $argument['try'] === $try));

		$this->assertSame($expected, $this->getInstance()->sendUpdateToRemote('https://remote.example', '12', 'secret', $action, [], $try));
		$this->assertSame($requests, $sent);
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testRefusedLegacyNotificationWithoutStandardSupportUsesOcs(bool $signingDisabled): void {
		$this->addressHandler->method('urlContainProtocol')->willReturn(true);
		$this->appConfig->method('getValueBool')->willReturn($signingDisabled);
		$ocmProvider = $this->createMock(IOCMProvider::class);
		$ocmProvider->method('isEnabled')->willReturn(false);
		$this->ocmDiscoveryService->method('discover')->willReturn($ocmProvider);
		$statuses = ['legacy' => 400, 'standard' => 201];
		$ocsWorks = true;
		$sent = [];
		$this->prepareDelivery($statuses, $ocsWorks, $sent);

		$this->assertTrue($this->getInstance()->sendUpdateToRemote('https://remote.example', '12', 'secret', 'withdraw'));
		$this->assertSame(['legacy', 'ocs'], $sent);
	}

	/**
	 * What changed between the first attempt and the queued retry, and the
	 * number of jobs left afterwards
	 */
	#[TestWith(['signing disabled', 1])]
	#[TestWith(['discovery fails', 1])]
	#[TestWith(['still unavailable', 1])]
	#[TestWith(['accepted', 0])]
	#[TestWith(['rejected', 0])]
	#[TestWith(['not implemented', 0])]
	public function testQueuedRetryAfterUnknownOutcomeOnlySendsTheStandardNotification(string $change, int $remainingJobs): void {
		$signingDisabled = false;
		$reachable = true;
		$this->addressHandler->method('urlContainProtocol')->willReturn(true);
		$this->appConfig->method('getValueBool')->willReturnCallback(function () use (&$signingDisabled): bool {
			return $signingDisabled;
		});
		$ocmProvider = $this->createMock(IOCMProvider::class);
		$ocmProvider->method('isEnabled')->willReturn(true);
		$this->ocmDiscoveryService->method('discover')->willReturnCallback(function () use (&$reachable, $ocmProvider): IOCMProvider {
			return $reachable ? $ocmProvider : throw new OCMProviderException('unreachable');
		});
		$this->signatureManager->method('extractIdentityFromUri')->willReturn('local.example');
		$signatory = new Signatory(true);
		$signatory->setKeyId('https://local.example/ocm#signature');
		$this->signatoryManager->method('getLocalSignatory')->willReturn($signatory);
		$statuses = ['legacy' => 400, 'standard' => 503];
		$ocsWorks = true;
		$sent = [];
		$this->prepareDelivery($statuses, $ocsWorks, $sent);

		$jobs = [];
		$this->jobList->method('add')->willReturnCallback(function (string $class, array $argument) use (&$jobs): void {
			$jobs[json_encode($argument)] = $argument;
		});
		$this->jobList->method('remove')->willReturnCallback(function (RetryJob $job, array $argument) use (&$jobs): void {
			unset($jobs[json_encode($argument)]);
		});
		$notifications = $this->getInstance();
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(PHP_INT_MAX);

		$notifications->sendRemoteUnShare('https://remote.example', '12', 'secret', true);
		$signingDisabled = $change === 'signing disabled';
		$reachable = $change !== 'discovery fails';
		$statuses['standard'] = ['accepted' => 201, 'rejected' => 400, 'not implemented' => 501][$change] ?? 503;
		foreach ([1, 2] as $execution) {
			foreach ($jobs as $argument) {
				$job = new RetryJob($notifications, $this->createMock(IManager::class), $time);
				$job->setArgument($argument);
				$job->start($this->jobList);
			}
		}

		$this->assertCount($remainingJobs, $jobs);
		$this->assertSame($remainingJobs === 0 ? [] : ['withdraw_standard'], array_column($jobs, 'action'));
		$this->assertSame(['legacy', 'standard'], array_slice($sent, 0, 2));
		$this->assertSame([], array_diff(array_slice($sent, 2), ['standard']));
	}

	#[TestWith([true, 0])]
	#[TestWith([null, 0])]
	#[TestWith([false, 1])]
	public function testRetryJobStopsUnlessTheUpdateFailed(?bool $result, int $jobs): void {
		$notifications = $this->createMock(Notifications::class);
		$notifications->expects($this->once())->method('sendUpdateToRemote')->willReturn($result);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(10000);
		$job = new RetryJob($notifications, $this->createMock(IManager::class), $time);
		$job->setArgument(['remote' => 'https://remote.example', 'remoteId' => '12', 'token' => 'secret', 'action' => 'withdraw', 'data' => '[]', 'try' => 0, 'lastRun' => 0]);
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->exactly($jobs))->method('add');

		$job->start($jobList);
	}

	/**
	 * Withdraw through the real provider manager and discovery service
	 *
	 * @param list<int|null> $statuses status per POST, null for a lost connection
	 * @return list<array{string, string}> URL and body of each POST
	 */
	private function postWithdrawal(array $statuses, ?bool $expected): array {
		return $this->postUpdate('withdraw', [], $statuses, $expected);
	}

	/**
	 * @param list<int|null> $statuses status per POST, null for a lost connection
	 * @return list<array{string, string}> URL and body of each POST
	 */
	private function postUpdate(string $action, array $data, array $statuses, ?bool $expected): array {
		$this->prepareSignedRemote();
		$this->cloudFederationFactory->method('getCloudFederationNotification')
			->willReturnCallback(static fn (): CloudFederationNotification => new CloudFederationNotification());
		$posted = [];
		$client = $this->createMock(IClient::class);
		$client->method('post')
			->willReturnCallback(function (string $url, array $options) use (&$posted, &$statuses): IResponse {
				$posted[] = [$url, $options['body']];
				$status = array_shift($statuses);
				if ($status === null) {
					throw new ConnectException('Operation timed out', new Request('POST', $url), null, ['errno' => 28]);
				}
				if ($status >= 400) {
					throw new RequestException('refused', new Request('POST', $url), new Response($status));
				}
				$response = $this->createMock(IResponse::class);
				$response->method('getStatusCode')->willReturn($status);
				return $response;
			});
		$client->method('getResponseFromThrowable')
			->willReturnCallback(function (\Throwable $e): IResponse {
				if (!$e instanceof RequestException) {
					throw $e;
				}
				$response = $this->createMock(IResponse::class);
				$response->method('getStatusCode')->willReturn($e->getResponse()->getStatusCode());
				return $response;
			});
		$this->httpClientService->method('newClient')->willReturn($client);

		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(json_encode([
			'enabled' => true,
			'apiVersion' => '1.1',
			'endPoint' => 'https://remote.example/ocm',
			'resourceTypes' => [['name' => 'file', 'shareTypes' => ['user'], 'protocols' => ['webdav' => '/dav']]],
		]));
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')
			->willReturnCallback(static fn (string $app, string $key): bool => $key === OCMSignatoryManager::APPCONFIG_SIGN_DISABLED);
		$ocmDiscoveryService = new OCMDiscoveryService(
			$cacheFactory,
			$this->httpClientService,
			$this->eventDispatcher,
			$this->createMock(IConfig::class),
			$appConfig,
			$this->createMock(IURLGenerator::class),
			$this->signatureManager,
			$this->signatoryManager,
			$this->createMock(ICloudIdManager::class),
			$this->logger,
		);
		$this->cloudFederationProviderManager = new CloudFederationProviderManager(
			$this->createMock(IConfig::class),
			$this->createMock(IAppManager::class),
			$appConfig,
			$this->httpClientService,
			$this->createMock(ICloudIdManager::class),
			$ocmDiscoveryService,
			$this->signatureManager,
			$this->signatoryManager,
			$this->logger,
		);

		$this->assertSame($expected, $this->getInstance()->sendUpdateToRemote('https://remote.example', '12', 'secret', $action, $data));

		return $posted;
	}

	private const LEGACY_BODY = '{"notificationType":"SHARE_UNSHARED","resourceType":"file","providerId":"12","notification":{"sharedSecret":"secret","message":"file is no longer shared with you"}}';
	private const STANDARD_BODY = '{"notificationType":"SHARE_UNSHARED","resourceType":"file","notification":{"message":"file is no longer shared with you","file":{"providerId":"12"}},"senderDomain":"local.example"}';

	public function testAcceptedWithdrawalPostsOnlyTheLegacyBody(): void {
		$this->jobList->expects($this->never())->method('add');

		$this->assertSame(
			[['https://remote.example/ocm/notifications', self::LEGACY_BODY]],
			$this->postWithdrawal([201], true),
		);
	}

	public function testStandardBodyFollowsARefusalAndIsNotReplacedAfterATimeout(): void {
		$this->jobList->expects($this->once())
			->method('add')
			->with(RetryJob::class, $this->callback(static fn (array $argument): bool => $argument['action'] === 'withdraw_standard'));

		$this->assertSame([
			['https://remote.example/ocm/notifications', self::LEGACY_BODY],
			['https://remote.example/ocm/notifications', self::STANDARD_BODY],
		], $this->postWithdrawal([400, null], null));
	}

	/**
	 * Released servers find the share by providerId and sharedSecret, and a
	 * senderDomain would announce the standard form
	 */
	public function testLegacyWithdrawalHasTheShareIdAndSecret(): void {
		$body = json_decode($this->postWithdrawal([201], true)[0][1], true);

		$this->assertSame('SHARE_UNSHARED', $body['notificationType']);
		$this->assertSame('file', $body['resourceType']);
		$this->assertSame('12', $body['providerId']);
		$this->assertSame('secret', $body['notification']['sharedSecret']);
		$this->assertArrayNotHasKey('senderDomain', $body);
		$this->assertArrayNotHasKey('file', $body['notification']);
	}

	/**
	 * OCM requires the sender as host with an optional port, the ID of the share
	 * in notification.file and only objects next to notification.message
	 */
	public function testStandardWithdrawalHasTheOcmStructure(): void {
		$body = json_decode($this->postWithdrawal([400, 201], true)[1][1]);

		$this->assertSame('SHARE_UNSHARED', $body->notificationType);
		$this->assertSame('file', $body->resourceType);
		$this->assertMatchesRegularExpression('/^[^\/@?#]+$/', $body->senderDomain);
		$this->assertSame('12', $body->notification->file->providerId);
		foreach (get_object_vars($body->notification) as $name => $value) {
			if ($name === 'message') {
				$this->assertIsString($value);
			} else {
				$this->assertIsObject($value, "notification.$name");
			}
		}
		// no credential, neither under its legacy name nor as a value
		$this->assertObjectNotHasProperty('sharedSecret', $body->notification);
		$this->assertStringNotContainsString('secret', json_encode($body));
		$this->assertObjectNotHasProperty('providerId', $body);
	}

	public function testWithdrawalIsRetriedWhenTheOcsRequestThrows(): void {
		$statuses = ['legacy' => 503];
		$ocsWorks = false;
		$sent = [];
		$this->addressHandler->method('urlContainProtocol')->willReturn(true);
		$this->prepareDelivery($statuses, $ocsWorks, $sent);
		$this->jobList->expects($this->once())
			->method('add')
			->with(RetryJob::class, $this->callback(static fn (array $argument): bool => $argument['action'] === 'withdraw'));
		$instance = $this->getInstance(['tryLegacyEndPoint']);
		$instance->method('tryLegacyEndPoint')->willThrowException(new \Exception('server error', 500));

		$this->assertFalse($instance->sendUpdateToRemote('https://remote.example', '12', 'secret', 'withdraw'));
	}

	public function testUnshareByOtherThanIssuerStaysLegacy(): void {
		$this->cloudFederationProviderManager->expects($this->never())->method('sendCloudNotification');
		$instance = $this->getInstance(['tryHttpPostToShareEndpoint']);
		$instance->expects($this->once())
			->method('tryHttpPostToShareEndpoint')
			->with('https://remote.example', '/12/unshare', ['token' => 'secret', 'remoteId' => '12'], 'unshare')
			->willReturn(self::legacyResult(true));

		$instance->sendRemoteUnShare('https://remote.example', '12', 'secret');
	}

	#[TestWith([Constants::PERMISSION_READ, '["read"]'])]
	#[TestWith([Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, '["read","update"]'])]
	#[TestWith([Constants::PERMISSION_ALL, '["read","update","share"]'])]
	public function testPermissionChangeNamesEachPermission(int $permissions, string $names): void {
		$this->jobList->expects($this->never())->method('add');

		$this->assertSame([[
			'https://remote.example/ocm/notifications',
			'{"notificationType":"SHARE_CHANGE_PERMISSION","resourceType":"file","notification":{"message":"permissions of the share changed","file":{"providerId":"12","permissions":' . $names . '}},"senderDomain":"local.example"}',
		]], $this->postUpdate('permission_change', ['permissions' => $permissions], [201], true));
	}

	/**
	 * Status of the only notification, then the result and the number of added jobs
	 */
	#[TestWith([204, true, 0])]
	#[TestWith([400, null, 0])]
	#[TestWith([501, null, 0])]
	#[TestWith([408, false, 1])]
	#[TestWith([429, false, 1])]
	#[TestWith([503, false, 1])]
	#[TestWith([null, false, 1])]
	public function testPermissionChangeDelivery(?int $status, ?bool $expected, int $jobs): void {
		$this->jobList->expects($this->exactly($jobs))
			->method('add')
			->with(RetryJob::class, $this->callback(static fn (array $argument): bool => $argument['action'] === 'permission_change'));

		$this->assertCount(1, $this->postUpdate('permission_change', ['permissions' => Constants::PERMISSION_READ], [$status], $expected));
	}

	/**
	 * The job was added when only reading was granted
	 */
	#[TestWith(['token', false, 1])]
	#[TestWith(['token', true, 0])]
	#[TestWith(['other token', false, 0])]
	#[TestWith([null, false, 0])]
	public function testQueuedPermissionChangeSendsTheCurrentPermissions(?string $currentToken, bool $expired, int $requests): void {
		$shareManager = $this->createMock(IManager::class);
		$lookup = $shareManager->expects($this->once())->method('getShareById')->with('ocFederatedSharing:12', null, false);
		if ($currentToken === null) {
			$lookup->willThrowException(new ShareNotFound());
		} else {
			$share = $this->createMock(IShare::class);
			$share->method('getToken')->willReturn($currentToken);
			$share->method('isExpired')->willReturn($expired);
			$share->method('getPermissions')->willReturn(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE);
			$lookup->willReturn($share);
		}
		$notifications = $this->createMock(Notifications::class);
		$notifications->expects($this->exactly($requests))
			->method('sendUpdateToRemote')
			->with('https://remote.example', '12', 'token', 'permission_change', ['permissions' => Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE], 1)
			->willReturn(true);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(10000);
		$job = new RetryJob($notifications, $shareManager, $time);
		$job->setArgument(['remote' => 'https://remote.example', 'remoteId' => '12', 'token' => 'token', 'action' => 'permission_change', 'data' => '{"permissions":1}', 'try' => 0, 'lastRun' => 0]);
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->never())->method('add');

		$job->start($jobList);
	}
}
