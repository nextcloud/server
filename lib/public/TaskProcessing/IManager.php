<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCP\TaskProcessing;

use OCP\AppFramework\Attribute\Consumable;
use OCP\Files\File;
use OCP\Files\GenericFileException;
use OCP\Files\NotPermittedException;
use OCP\Lock\LockedException;
use OCP\TaskProcessing\Exception\Exception;
use OCP\TaskProcessing\Exception\NotFoundException;
use OCP\TaskProcessing\Exception\PreConditionNotMetException;
use OCP\TaskProcessing\Exception\UnauthorizedException;
use OCP\TaskProcessing\Exception\ValidationException;

/**
 * API surface for apps interacting with and making use of LanguageModel providers
 * without known which providers are installed
 * @since 30.0.0
 */
#[Consumable(since: '30.0.0')]
interface IManager {

	/**
	 * @since 30.0.0
	 */
	public function hasProviders(): bool;

	/**
	 * @return IProvider[]
	 * @since 30.0.0
	 */
	public function getProviders(): array;

	/**
	 * @param string $taskTypeId
	 * @return IProvider
	 * @throws Exception
	 * @since 30.0.0
	 */
	public function getPreferredProvider(string $taskTypeId);

	/**
	 * @param bool $showDisabled if false, disabled task types will be filtered out
	 * @param ?string $userId to check if the user is a guest. Will be obtained from session if left to default
	 * @return array<string, array{name: string, description: string, inputShape: ShapeDescriptor[], inputShapeEnumValues: ShapeEnumValue[][], inputShapeDefaults: array<array-key, numeric|string>, isInternal: bool, optionalInputShape: ShapeDescriptor[], optionalInputShapeEnumValues: ShapeEnumValue[][], optionalInputShapeDefaults: array<array-key, numeric|string>, outputShape: ShapeDescriptor[], outputShapeEnumValues: ShapeEnumValue[][], optionalOutputShape: ShapeDescriptor[], optionalOutputShapeEnumValues: ShapeEnumValue[][]}>
	 * @since 30.0.0
	 * @since 31.0.0 Added the `showDisabled` argument.
	 * @since 31.0.7 Added the `userId` argument
	 * @since 33.0.0 Added `isInternal` to return value
	 */
	public function getAvailableTaskTypes(bool $showDisabled = false, ?string $userId = null): array;

	/**
	 * @param bool $showDisabled if false, disabled task types will be filtered out
	 * @param ?string $userId to check if the user is a guest. Will be obtained from session if left to default
	 * @return list<string>
	 * @since 32.0.0
	 */
	public function getAvailableTaskTypeIds(bool $showDisabled = false, ?string $userId = null): array;

	/**
	 * @param Task $task The task to run
	 * @param bool $deferred Try to run the task in this process once the response was sent to the client.
	 *                       Only for short tasks with a synchronous provider. The task is left to the
	 *                       worker or background job when that is not possible.
	 * @throws PreConditionNotMetException If no or not the requested provider was registered but this method was still called
	 * @throws ValidationException the given task input didn't pass validation against the task type's input shape and/or the providers optional input shape specs, or the specified webhook didn't pass validation
	 * @throws Exception storing the task in the database failed
	 * @throws UnauthorizedException the user scheduling the task does not have access to the files used in the input
	 * @since 30.0.0
	 * @since 36.0.0 Added the `deferred` argument
	 */
	public function scheduleTask(Task $task, bool $deferred = false): void;

	/**
	 * Run the task and return the finished task
	 *
	 * @param Task $task The task to run
	 * @return Task The result task
	 * @throws PreConditionNotMetException If no or not the requested provider was registered but this method was still called
	 * @throws ValidationException the given task input didn't pass validation against the task type's input shape and/or the providers optional input shape specs, or the specified webhook didn't pass validation
	 * @throws Exception storing the task in the database failed
	 * @throws UnauthorizedException the user scheduling the task does not have access to the files used in the input
	 * @since 30.0.0
	 */
	public function runTask(Task $task): Task;

	/**
	 * Process task with a synchronous provider
	 *
	 * Prepare task input data and run the process method of the provider
	 * This should only be used by OC\TaskProcessing\SynchronousBackgroundJob::run() and OCP\TaskProcessing\IManager::runTask()
	 *
	 * @param Task $task
	 * @param ISynchronousProvider $provider
	 * @return bool True if the task has run successfully
	 * @throws Exception
	 * @since 30.0.0
	 */
	public function processTask(Task $task, ISynchronousProvider $provider): bool;

	/**
	 * Delete a task that has been scheduled before
	 *
	 * @param Task $task The task to delete
	 * @throws Exception if deleting the task in the database failed
	 * @since 30.0.0
	 */
	public function deleteTask(Task $task): void;

	/**
	 * @param int $id The id of the task
	 * @return Task
	 * @throws Exception If the query failed
	 * @throws NotFoundException If the task could not be found
	 * @since 30.0.0
	 */
	public function getTask(int $id): Task;

	/**
	 * @param int $id The id of the task
	 * @throws Exception If the query failed
	 * @throws NotFoundException If the task could not be found
	 * @since 30.0.0
	 */
	public function cancelTask(int $id): void;

	/**
	 * @param int $id The id of the task
	 * @param string|null $error
	 * @param array|null $result
	 * @param bool $isUsingFileIds
	 * @param string|null $userFacingError
	 * @throws Exception If the query failed
	 * @throws NotFoundException If the task could not be found
	 * @since 30.0.0
	 * @since 33.0.0 Added `userFacingError` parameter
	 */
	public function setTaskResult(int $id, ?string $error, ?array $result, bool $isUsingFileIds = false, ?string $userFacingError = null): void;

	/**
	 * Set the task intermediate output.
	 * If notify_push is available, the output will be pushed to the user and the task will be updated in the DB every 2 seconds at most.
	 *
	 * @param int $id The id of the task
	 * @param array $output The intermediate output
	 * @return bool `true` if the task should still be running; `false` if the task has been cancelled in the meantime
	 * @throws Exception If the query failed
	 * @throws NotFoundException If the task could not be found
	 * @since 35.0.0
	 */
	public function setTaskIntermediateOutput(int $id, array $output): bool;

	/**
	 * @param int $id
	 * @param float $progress
	 * @return bool `true` if the task should still be running; `false` if the task has been cancelled in the meantime
	 * @throws ValidationException
	 * @throws Exception
	 * @throws NotFoundException
	 * @since 30.0.0
	 */
	public function setTaskProgress(int $id, float $progress): bool;

	/**
	 * @param list<string> $taskTypeIds
	 * @param list<int> $taskIdsToIgnore
	 * @return Task
	 * @throws Exception If the query failed
	 * @throws NotFoundException If no task could not be found
	 * @since 30.0.0
	 */
	public function getNextScheduledTask(array $taskTypeIds = [], array $taskIdsToIgnore = []): Task;

	/**
	 * @param list<string> $taskTypeIds
	 * @param list<int> $taskIdsToIgnore
	 * @param int $numberOfTasks
	 * @return list<Task>
	 * @throws Exception If the query failed
	 * @since 33.0.0
	 */
	public function getNextScheduledTasks(array $taskTypeIds = [], array $taskIdsToIgnore = [], int $numberOfTasks = 1): array;

	/**
	 * Atomically claim the oldest scheduled task of the given task types and mark it RUNNING.
	 *
	 * Unlike {@see getNextScheduledTask} (which only fetches) this both selects and
	 * locks the task in one step, so concurrent workers never claim the same task.
	 * On databases supporting it this uses SELECT ... FOR UPDATE SKIP LOCKED; on
	 * SQLite it falls back to a bounded lock-and-retry. The task is only ever
	 * transitioned SCHEDULED -> RUNNING; it is never marked FAILED by claiming.
	 *
	 * @param list<string> $taskTypeIds When non-empty, only tasks of these task type IDs are considered.
	 * @return Task|null The claimed task (status RUNNING), or null if nothing could be claimed.
	 * @throws Exception If the query failed
	 * @since 35.0.0
	 */
	public function claimNextScheduledTask(array $taskTypeIds = []): ?Task;

	/**
	 * @param int $id The id of the task
	 * @param string|null $userId The user id that scheduled the task
	 * @return int
	 * @throws Exception If the query failed
	 * @throws NotFoundException If the task could not be found
	 * @throws PreConditionNotMetException If the task is not scheduled
	 * @since 35.0.0
	 */
	public function getTaskQueuePosition(int $id, ?string $userId): int;

	/**
	 * @param int $id The id of the task
	 * @param string|null $userId The user id that scheduled the task
	 * @return Task
	 * @throws Exception If the query failed
	 * @throws NotFoundException If the task could not be found
	 * @since 30.0.0
	 */
	public function getUserTask(int $id, ?string $userId): Task;

	/**
	 * @param string|null $userId The user id that scheduled the task
	 * @param string|null $taskTypeId The task type id to filter by
	 * @param string|null $customId
	 * @return list<Task>
	 * @throws Exception If the query failed
	 * @throws NotFoundException If the task could not be found
	 * @since 30.0.0
	 */
	public function getUserTasks(?string $userId, ?string $taskTypeId = null, ?string $customId = null): array;

	/**
	 * @param string|null $userId The user id that scheduled the task
	 * @param string|null $taskTypeId The task type id to filter by
	 * @param string|null $appId The app ID of the app that submitted the task
	 * @param string|null $customId The custom task ID
	 * @param int|null $status The task status
	 * @param int|null $scheduleAfter Minimum schedule time filter
	 * @param int|null $endedBefore Maximum ending time filter
	 * @param int|null $limit Maximum number of tasks to return (the most recent ones first)
	 * @param bool $includeIO Whether to load the input and output of the tasks. If false, the values are neutralized (input is [], output is null). The occ command additionally drops the keys from its display.
	 * @return list<Task>
	 * @throws Exception If the query failed
	 * @throws NotFoundException If the task could not be found
	 * @since 30.0.0
	 * @since 36.0.0 - parameters $limit and $includeIO were added
	 */
	public function getTasks(
		?string $userId, ?string $taskTypeId = null, ?string $appId = null, ?string $customId = null,
		?int $status = null, ?int $scheduleAfter = null, ?int $endedBefore = null, ?int $limit = null,
		bool $includeIO = true,
	): array;

	/**
	 * @param string|null $userId
	 * @param string $appId
	 * @param string|null $customId
	 * @return list<Task>
	 * @throws Exception If the query failed
	 * @throws \JsonException If parsing the task input and output failed
	 * @since 30.0.0
	 */
	public function getUserTasksByApp(?string $userId, string $appId, ?string $customId = null): array;

	/**
	 * Prepare the task's input data, so it can be processed by the provider
	 * ie. this replaces file ids with File objects
	 *
	 * @param Task $task
	 * @return array<array-key, list<numeric|string|File>|numeric|string|File>
	 * @throws NotPermittedException
	 * @throws GenericFileException
	 * @throws LockedException
	 * @throws ValidationException
	 * @throws UnauthorizedException
	 * @since 30.0.0
	 */
	public function prepareInputData(Task $task): array;

	/**
	 * Changes the task status to STATUS_RUNNING and, if successful, returns True.
	 *
	 * @param Task $task
	 * @return bool
	 * @since 30.0.0
	 */
	public function lockTask(Task $task): bool;

	/**
	 * @param Task $task
	 * @psalm-param Task::STATUS_* $status
	 * @param int $status
	 * @throws \JsonException
	 * @throws Exception
	 * @since 30.0.0
	 */
	public function setTaskStatus(Task $task, int $status): void;

	/**
	 * Get the count of tasks matching the given filters, without loading them
	 *
	 * @param ?int $status The task status to filter by, or null to count tasks in any status
	 * @param list<string> $taskTypeIds Optional list of task type IDs to filter by
	 * @param ?int $scheduleAfter Only count tasks that were scheduled after this timestamp
	 * @param ?int $minPickupDelay Only count tasks that took more than this many seconds to be picked up by a worker
	 * @return int The count of matching tasks
	 * @throws Exception If the query failed
	 * @since 34.0.0
	 * @since 36.0.0 - parameter $status became optional, parameters $scheduleAfter and $minPickupDelay were added
	 */
	public function countTasks(
		?int $status = null, array $taskTypeIds = [], ?int $scheduleAfter = null, ?int $minPickupDelay = null,
	): int;

	/**
	 * Extract all input and output file IDs from a task
	 *
	 * @param Task $task
	 * @return list<int>
	 * @throws NotFoundException
	 * @since 32.0.0
	 */
	public function extractFileIdsFromTask(Task $task): array;
}
