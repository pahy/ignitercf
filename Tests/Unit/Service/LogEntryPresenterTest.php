<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Unit\Service;

use Pahy\Ignitercf\Service\LogEntryPresenter;
use Pahy\Ignitercf\Service\TranslationService;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class LogEntryPresenterTest extends UnitTestCase
{
    private function presenter(): LogEntryPresenter
    {
        $translation = $this->createMock(TranslationService::class);
        $translation->method('translate')->willReturn('All pages');

        return new class ($translation) extends LogEntryPresenter {
            protected function getPageRecord(int $pageId): ?array
            {
                return $pageId === 5 ? ['uid' => 5, 'title' => 'Das Haus'] : null;
            }
        };
    }

    #[Test]
    public function showsAllPagesForPurgeEverything(): void
    {
        $logs = $this->presenter()->enrich([['type' => 'purge_everything']]);

        self::assertSame('All pages', $logs[0]['pages_display']);
    }

    #[Test]
    public function combinesPageTitlesAndUrlPaths(): void
    {
        $logs = $this->presenter()->enrich([[
            'type' => 'purge_urls',
            'page_ids' => [5, 99],
            'urls' => ['https://example.com/de/haus.html', 'https://example.com/en/house.html'],
        ]]);

        self::assertSame('Das Haus [5], [99] /de/haus.html, /en/house.html', $logs[0]['pages_display']);
    }

    #[Test]
    public function showsADashWithoutPagesAndUrls(): void
    {
        $logs = $this->presenter()->enrich([['type' => 'purge_urls']]);

        self::assertSame('–', $logs[0]['pages_display']);
    }
}
