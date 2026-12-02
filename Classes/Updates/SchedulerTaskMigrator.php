<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Updates;

use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Scheduler\Execution;
use TYPO3\CMS\Scheduler\Task\ExecuteSchedulableCommandTask;

/**
 * Converts a serialized IgniterCF Scheduler task (classes removed in 2.0) into a serialized
 * "Execute console commands" task that keeps schedule, group, description and parameters.
 */
final class SchedulerTaskMigrator
{
    /** Old task class => [command, mapping of old property => command option] */
    private const TASKS = [
        'Pahy\\Ignitercf\\Task\\PurgeAllTask' => ['ignitercf:purge:all', []],
        'Pahy\\Ignitercf\\Task\\PurgeZoneTask' => ['ignitercf:purge:zone', ['siteIdentifier' => 'site']],
        'Pahy\\Ignitercf\\Task\\PurgePageTask' => ['ignitercf:purge:page', ['pageUid' => 'page', 'languageUid' => 'language']],
        'Pahy\\Ignitercf\\Task\\PurgeOldLogsTask' => ['ignitercf:logs:purge', []],
        'Pahy\\Ignitercf\\Task\\GenerateChartDataTask' => ['ignitercf:chart:generate', ['days' => 'days']],
        'Pahy\\Ignitercf\\Task\\TestConnectionTask' => ['ignitercf:test:connection', []],
    ];

    public static function isMigratable(string $serializedTask): bool
    {
        foreach (array_keys(self::TASKS) as $class) {
            if (str_starts_with($serializedTask, 'O:' . strlen($class) . ':"' . $class . '"')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string|null serialized replacement task, null if this is not one of the old tasks
     */
    public function migrate(string $serializedTask): ?string
    {
        if (!self::isMigratable($serializedTask)) {
            return null;
        }

        $old = unserialize($serializedTask, ['allowed_classes' => [Execution::class]]);
        if (!is_object($old)) {
            return null;
        }
        $properties = (array)$old;
        $class = $properties['__PHP_Incomplete_Class_Name'] ?? null;
        if (!is_string($class) || !isset(self::TASKS[$class])) {
            return null;
        }
        [$command, $optionMap] = self::TASKS[$class];

        $options = [];
        $optionValues = [];
        foreach ($optionMap as $property => $option) {
            $value = $properties[$property] ?? null;
            // Language -1 and empty values mean "not set" in the old tasks
            if ($value === null || $value === '' || ($property === 'languageUid' && (int)$value < 0)) {
                continue;
            }
            $options[$option] = true;
            $optionValues[$option] = (string)$value;
        }

        $task = GeneralUtility::makeInstance(ExecuteSchedulableCommandTask::class);
        $task->setCommandIdentifier($command);
        $task->setOptions($options);
        $task->setOptionValues($optionValues);
        $task->setArguments([]);

        $uid = $this->property($properties, 'taskUid');
        if ($uid !== null) {
            $task->setTaskUid((int)$uid);
        }
        $execution = $this->property($properties, 'execution');
        if ($execution instanceof Execution) {
            $task->setExecution($execution);
        }
        $task->setDescription((string)($this->property($properties, 'description') ?? ''));
        $task->setTaskGroup((int)($this->property($properties, 'taskGroup') ?? 0));
        if ($this->property($properties, 'disabled')) {
            $task->setDisabled(true);
        }

        // Like Scheduler::saveTask(): the scheduler/logger references must not end up in the database
        $task->unsetScheduler();

        return serialize($task);
    }

    /** Protected properties are stored as "\0*\0name" in the serialized form */
    private function property(array $properties, string $name): mixed
    {
        return $properties["\0*\0" . $name] ?? $properties[$name] ?? null;
    }
}
