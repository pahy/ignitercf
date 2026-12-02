<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Functional\Service;

use Pahy\Ignitercf\Service\ScheduledVisibilityService;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class ScheduledVisibilityServiceTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [__DIR__ . '/../../..'];

    protected array $coreExtensionsToLoad = ['backend', 'frontend', 'extbase', 'fluid', 'install'];

    #[Test]
    public function findsPagesWhoseStartOrEndTimeLiesInTheWindow(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/scheduled.csv');

        $pageIds = $this->get(ScheduledVisibilityService::class)->findPageIds(1000, 2000);
        sort($pageIds);

        // 2: start inside, 3: end on the upper boundary (included), 8: start of its translation (7),
        // 9: page of a content element whose end time is inside the window.
        // Not: 4 (start on the lower boundary), 5 (hidden), 6 (deleted), 10 (content starts before the window)
        self::assertSame([2, 3, 8, 9], $pageIds);
    }

    #[Test]
    public function emptyWindowFindsNothing(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/scheduled.csv');

        self::assertSame([], $this->get(ScheduledVisibilityService::class)->findPageIds(3000, 4000));
    }
}
