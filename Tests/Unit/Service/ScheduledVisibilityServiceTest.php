<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Unit\Service;

use Pahy\Ignitercf\Service\ScheduledVisibilityService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ScheduledVisibilityServiceTest extends TestCase
{
    private const NOW = 1_800_000_000;

    #[Test]
    public function usesTheEndOfThePreviousRun(): void
    {
        self::assertSame(
            self::NOW - 300,
            ScheduledVisibilityService::resolveWindowStart(self::NOW - 300, null, self::NOW)
        );
    }

    #[Test]
    public function fallsBackToOneHourOnTheFirstRun(): void
    {
        self::assertSame(self::NOW - 3600, ScheduledVisibilityService::resolveWindowStart(null, null, self::NOW));
    }

    #[Test]
    public function ignoresALastRunInTheFuture(): void
    {
        self::assertSame(
            self::NOW - 3600,
            ScheduledVisibilityService::resolveWindowStart(self::NOW + 999, null, self::NOW)
        );
    }

    #[Test]
    public function explicitOptionWins(): void
    {
        self::assertSame(
            self::NOW - 86400,
            ScheduledVisibilityService::resolveWindowStart(self::NOW - 300, '-1 day', self::NOW)
        );
    }

    #[Test]
    public function rejectsUnparsableOption(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ScheduledVisibilityService::resolveWindowStart(null, 'not a date', self::NOW);
    }
}
