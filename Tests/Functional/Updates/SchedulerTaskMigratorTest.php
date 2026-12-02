<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Functional\Updates;

use Pahy\Ignitercf\Task\GenerateChartDataTask;
use Pahy\Ignitercf\Task\PurgeAllTask;
use Pahy\Ignitercf\Task\PurgePageTask;
use Pahy\Ignitercf\Task\PurgeZoneTask;
use Pahy\Ignitercf\Updates\MigrateSchedulerTasksUpgradeWizard;
use Pahy\Ignitercf\Updates\SchedulerTaskMigrator;
use TYPO3\CMS\Core\Database\ConnectionPool;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Scheduler\Execution;
use TYPO3\CMS\Scheduler\Task\AbstractTask;
use TYPO3\CMS\Scheduler\Task\ExecuteSchedulableCommandTask;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

require_once __DIR__ . '/OldTasks.php';

final class SchedulerTaskMigratorTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [__DIR__ . '/../../..'];

    protected array $coreExtensionsToLoad = ['install', 'scheduler'];

    private SchedulerTaskMigrator $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = new SchedulerTaskMigrator();
    }

    #[Test]
    public function keepsScheduleGroupDescriptionAndUid(): void
    {
        $old = GeneralUtility::makeInstance(PurgeAllTask::class);
        $old->setTaskUid(16);
        $old->setDescription('nightly');
        $old->setTaskGroup(3);
        $old->setDisabled(true);
        $execution = new Execution();
        $execution->setStart(1700000000);
        $execution->setMultiple(true);
        $execution->setCronCmd('30 4 * * *');
        $old->setExecution($execution);

        $new = $this->migrated($old);

        self::assertSame('ignitercf:purge:all', $new->getCommandIdentifier());
        self::assertSame(16, $new->getTaskUid());
        self::assertSame('nightly', $new->getDescription());
        self::assertSame(3, $new->getTaskGroup());
        self::assertTrue($new->isDisabled());
        self::assertSame('30 4 * * *', $new->getExecution()->getCronCmd());
        self::assertTrue($new->getExecution()->getMultiple());
    }

    #[Test]
    public function carriesSiteOverToZoneCommand(): void
    {
        $old = GeneralUtility::makeInstance(PurgeZoneTask::class);
        $old->siteIdentifier = 'hbh';

        $new = $this->migrated($old);

        self::assertSame('ignitercf:purge:zone', $new->getCommandIdentifier());
        self::assertSame(['site' => true], $new->getOptions());
        self::assertSame(['site' => 'hbh'], $new->getOptionValues());
    }

    #[Test]
    public function carriesPageAndLanguageOverAndSkipsUnsetLanguage(): void
    {
        $old = GeneralUtility::makeInstance(PurgePageTask::class);
        $old->pageUid = 42;
        $old->languageUid = 1;
        $new = $this->migrated($old);
        self::assertSame(['page' => '42', 'language' => '1'], $new->getOptionValues());

        $old->languageUid = -1;
        $new = $this->migrated($old);
        self::assertSame(['page' => '42'], $new->getOptionValues());
    }

    #[Test]
    public function carriesChartDaysOver(): void
    {
        $old = GeneralUtility::makeInstance(GenerateChartDataTask::class);
        $old->days = 14;

        $new = $this->migrated($old);

        self::assertSame('ignitercf:chart:generate', $new->getCommandIdentifier());
        self::assertSame(['days' => '14'], $new->getOptionValues());
    }

    #[Test]
    public function ignoresForeignTasks(): void
    {
        $foreign = $this->store(GeneralUtility::makeInstance(ExecuteSchedulableCommandTask::class));

        self::assertFalse(SchedulerTaskMigrator::isMigratable($foreign));
        self::assertNull($this->subject->migrate($foreign));
    }

    #[Test]
    public function wizardConvertsStoredTasksAndLeavesOthersAlone(): void
    {
        $old = GeneralUtility::makeInstance(PurgeZoneTask::class);
        $old->setTaskUid(5);
        $old->siteIdentifier = 'main';
        $foreign = $this->store(GeneralUtility::makeInstance(ExecuteSchedulableCommandTask::class));
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tx_scheduler_task');
        $connection->insert('tx_scheduler_task', ['uid' => 5, 'serialized_task_object' => $this->store($old)]);
        $connection->insert('tx_scheduler_task', ['uid' => 6, 'serialized_task_object' => $foreign]);

        $wizard = $this->get(MigrateSchedulerTasksUpgradeWizard::class);
        self::assertTrue($wizard->updateNecessary());
        self::assertTrue($wizard->executeUpdate());
        self::assertFalse($wizard->updateNecessary());

        $migrated = unserialize((string)$connection->select(['serialized_task_object'], 'tx_scheduler_task', ['uid' => 5])->fetchOne());
        self::assertInstanceOf(ExecuteSchedulableCommandTask::class, $migrated);
        self::assertSame('ignitercf:purge:zone', $migrated->getCommandIdentifier());
        self::assertSame($foreign, $connection->select(['serialized_task_object'], 'tx_scheduler_task', ['uid' => 6])->fetchOne());
    }

    /** Serializes a task like Scheduler::saveTask() does */
    private function store(AbstractTask $task): string
    {
        $task->unsetScheduler();

        return serialize($task);
    }

    private function migrated(AbstractTask $old): ExecuteSchedulableCommandTask
    {
        $serialized = $this->subject->migrate($this->store($old));
        self::assertNotNull($serialized);
        $new = unserialize($serialized);
        self::assertInstanceOf(ExecuteSchedulableCommandTask::class, $new);

        return $new;
    }
}
