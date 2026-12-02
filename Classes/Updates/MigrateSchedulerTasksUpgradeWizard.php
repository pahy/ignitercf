<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Updates;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Install\Attribute\UpgradeWizard;
use TYPO3\CMS\Install\Updates\UpgradeWizardInterface;

/**
 * IgniterCF 2.0 removed its own Scheduler task classes in favour of the console commands.
 * This wizard turns existing task records into "Execute console commands" tasks.
 */
#[UpgradeWizard('ignitercfMigrateSchedulerTasks')]
final class MigrateSchedulerTasksUpgradeWizard implements UpgradeWizardInterface
{
    private const TABLE = 'tx_scheduler_task';

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    public function getTitle(): string
    {
        return 'IgniterCF: Convert Scheduler tasks to console commands';
    }

    public function getDescription(): string
    {
        return 'Converts the removed IgniterCF Scheduler tasks into "Execute console commands" tasks '
            . '(ignitercf:purge:all, ignitercf:purge:zone, ignitercf:purge:page, ignitercf:logs:purge, '
            . 'ignitercf:chart:generate, ignitercf:test:connection). Schedule, group and parameters are kept.';
    }

    public function updateNecessary(): bool
    {
        return $this->findMigratableTasks() !== [];
    }

    public function executeUpdate(): bool
    {
        $migrator = new SchedulerTaskMigrator();
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $success = true;
        foreach ($this->findMigratableTasks() as $uid => $serialized) {
            $converted = $migrator->migrate($serialized);
            if ($converted === null) {
                $success = false;
                continue;
            }
            $connection->update(self::TABLE, ['serialized_task_object' => $converted], ['uid' => $uid]);
        }

        return $success;
    }

    public function getPrerequisites(): array
    {
        return [];
    }

    /** @return array<int, string> uid => serialized task */
    private function findMigratableTasks(): array
    {
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        if (!$connection->createSchemaManager()->tablesExist([self::TABLE])) {
            return [];
        }

        // The task table is small, and a LIKE on serialized objects (they contain NUL bytes) is not portable
        $queryBuilder = $connection->createQueryBuilder();
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder
            ->select('uid', 'serialized_task_object')
            ->from(self::TABLE)
            ->executeQuery()
            ->fetchAllAssociative();

        $tasks = [];
        foreach ($rows as $row) {
            if (SchedulerTaskMigrator::isMigratable((string)$row['serialized_task_object'])) {
                $tasks[(int)$row['uid']] = (string)$row['serialized_task_object'];
            }
        }

        return $tasks;
    }
}
