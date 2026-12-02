<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Unit\Service;

use Pahy\Ignitercf\Service\CloudflareLogService;
use Pahy\Ignitercf\Service\ConfigurationService;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\ApplicationContext;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class CloudflareLogServiceTest extends UnitTestCase
{
    private string $varPath;
    private CloudflareLogService $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->varPath = sys_get_temp_dir() . '/ignitercf-test-' . bin2hex(random_bytes(4));
        mkdir($this->varPath . '/log', 0775, true);
        Environment::initialize(
            new ApplicationContext('Testing'),
            true,
            false,
            $this->varPath,
            $this->varPath,
            $this->varPath,
            $this->varPath,
            $this->varPath . '/index.php',
            'UNIX'
        );
        $this->subject = new CloudflareLogService($this->createMock(ConfigurationService::class));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->varPath . '/log/*') ?: []);
        @rmdir($this->varPath . '/log');
        @rmdir($this->varPath);
        parent::tearDown();
    }

    private function writeLines(array $entries, array $rawLines = []): void
    {
        $lines = array_map(static fn(array $e): string => json_encode($e), $entries);
        file_put_contents($this->subject->getLogFilePath(), implode("\n", [...$lines, ...$rawLines]) . "\n");
    }

    private static function entry(string $when, bool $success = true): array
    {
        return [
            'timestamp' => (new \DateTimeImmutable($when))->format('c'),
            'type' => 'purge_urls',
            'success' => $success,
        ];
    }

    #[Test]
    public function recentEntriesAreNewestFirstAndLimited(): void
    {
        $entries = [];
        for ($i = 1; $i <= 50; $i++) {
            $entries[] = self::entry('-' . (60 - $i) . ' minutes') + ['n' => $i];
        }
        $this->writeLines($entries);

        $recent = $this->subject->getRecentEntries(3);

        self::assertSame([50, 49, 48], array_column($recent, 'n'));
    }

    #[Test]
    public function recentEntriesSkipMalformedLinesAndHandleMissingFile(): void
    {
        self::assertSame([], $this->subject->getRecentEntries(5));

        $this->writeLines([self::entry('-1 hour') + ['n' => 1]], ['not json']);

        self::assertCount(1, $this->subject->getRecentEntries(5));
    }

    #[Test]
    public function purgeOldEntriesRemovesOnlyExpiredAndKeepsMalformedLines(): void
    {
        $this->writeLines(
            [self::entry('-40 days'), self::entry('-31 days'), self::entry('-2 days'), self::entry('-1 hour')],
            ['not json']
        );

        $deleted = $this->subject->purgeOldEntries(30);

        self::assertSame(2, $deleted);
        $lines = file($this->subject->getLogFilePath(), FILE_IGNORE_NEW_LINES);
        self::assertCount(3, $lines);
        self::assertSame('not json', $lines[2]);
    }

    #[Test]
    public function purgeOldEntriesDoesNothingWhenRetentionDisabled(): void
    {
        $this->writeLines([self::entry('-400 days')]);

        self::assertSame(0, $this->subject->purgeOldEntries(0));
        self::assertCount(1, file($this->subject->getLogFilePath()));
    }

    #[Test]
    public function statisticsCountSuccessAndErrorsWithinPeriod(): void
    {
        $this->writeLines([
            self::entry('-1 day', true),
            self::entry('-2 days', false),
            self::entry('-3 days', true),
            self::entry('-20 days', true),
        ]);

        self::assertSame(['total' => 3, 'success' => 2, 'errors' => 1], $this->subject->getStatistics(7));
    }
}
