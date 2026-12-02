<?php

declare(strict_types=1);

// Stand-ins for the Scheduler task classes removed in 2.0. They only exist to produce serialized
// task records identical to the ones stored by earlier versions.

namespace Pahy\Ignitercf\Task;

use TYPO3\CMS\Scheduler\Task\AbstractTask;

class PurgeAllTask extends AbstractTask
{
    public function execute(): bool
    {
        return true;
    }
}

class PurgeZoneTask extends AbstractTask
{
    public string $siteIdentifier = '';

    public function execute(): bool
    {
        return true;
    }
}

class PurgePageTask extends AbstractTask
{
    public int $pageUid = 0;
    public int $languageUid = -1;

    public function execute(): bool
    {
        return true;
    }
}

class GenerateChartDataTask extends AbstractTask
{
    public int $days = 7;

    public function execute(): bool
    {
        return true;
    }
}
