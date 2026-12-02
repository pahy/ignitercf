<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Unit\Service;

use Pahy\Ignitercf\Service\ModuleUserSettings;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ModuleUserSettingsTest extends UnitTestCase
{
    private object $backendUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backendUser = new class () {
            public array $uc = [];
            public int $writes = 0;

            public function writeUC(): void
            {
                $this->writes++;
            }
        };
        $GLOBALS['BE_USER'] = $this->backendUser;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['BE_USER']);
        parent::tearDown();
    }

    #[Test]
    public function defaultsToSevenDays(): void
    {
        self::assertSame(7, (new ModuleUserSettings())->getDays('chartDays'));
    }

    #[Test]
    public function storesAndReadsAnAllowedValue(): void
    {
        $subject = new ModuleUserSettings();

        self::assertTrue($subject->setDays('chartDays', 30));
        self::assertSame(30, $subject->getDays('chartDays'));
        self::assertSame(1, $this->backendUser->writes);
    }

    #[Test]
    public function rejectsUnsupportedValuesAndSettings(): void
    {
        $subject = new ModuleUserSettings();

        self::assertFalse($subject->setDays('chartDays', 5));
        self::assertFalse($subject->setDays('somethingElse', 7));
        self::assertSame([], $this->backendUser->uc);
        self::assertSame(0, $this->backendUser->writes);
    }

    #[Test]
    public function corruptStoredValueFallsBackToDefault(): void
    {
        $this->backendUser->uc = ['ignitercf' => ['chartDays' => 999]];

        self::assertSame(7, (new ModuleUserSettings())->getDays('chartDays'));
    }
}
