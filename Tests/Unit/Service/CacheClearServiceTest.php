<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Unit\Service;

use Pahy\Ignitercf\Exception\CloudflareException;
use Pahy\Ignitercf\Service\CacheClearService;
use Pahy\Ignitercf\Service\CloudflareApiService;
use Pahy\Ignitercf\Service\ConfigurationService;
use Pahy\Ignitercf\Service\PurgeQueue;
use Pahy\Ignitercf\Service\UrlBuilderService;
use Pahy\Ignitercf\Utility\SiteConfigurationUtility;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class CacheClearServiceTest extends UnitTestCase
{
    private SiteConfigurationUtility&MockObject $siteUtility;
    private UrlBuilderService&MockObject $urlBuilder;
    private CloudflareApiService&MockObject $api;
    private ConfigurationService&MockObject $config;
    private CacheClearService $subject;
    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->site = new Site('main', 1, [
            'base' => 'https://example.com/',
            'languages' => [
                ['languageId' => 0, 'title' => 'DE', 'locale' => 'de_DE.UTF-8', 'base' => '/'],
                ['languageId' => 1, 'title' => 'EN', 'locale' => 'en_US.UTF-8', 'base' => '/en/'],
                ['languageId' => 2, 'title' => 'FR', 'locale' => 'fr_FR.UTF-8', 'base' => '/fr/', 'enabled' => false],
            ],
        ]);

        $this->siteUtility = $this->createMock(SiteConfigurationUtility::class);
        $this->siteUtility->method('getSitesForPage')->willReturn([['site' => $this->site, 'pageId' => 0]]);
        $this->urlBuilder = $this->createMock(UrlBuilderService::class);
        $this->api = $this->createMock(CloudflareApiService::class);
        $this->config = $this->createMock(ConfigurationService::class);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSiteConfigured')->willReturn(true);
        $this->config->method('getZoneIdForSite')->willReturn('zoneA');

        $this->subject = new CacheClearService($this->siteUtility, $this->urlBuilder, $this->api, $this->config);
    }

    #[Test]
    public function queueResolvesPagesIncludingInvisibleOnesAndExpandsAllLanguages(): void
    {
        $this->urlBuilder->expects(self::exactly(2))->method('buildUrl')
            ->with(5, self::anything(), $this->site, true)
            ->willReturnCallback(static fn(int $page, int $lang): string => 'https://example.com/p5-l' . $lang);
        $this->api->expects(self::once())->method('purgeUrls')
            ->with(['https://example.com/p5-l0', 'https://example.com/p5-l1'], $this->site, [5])
            ->willReturn(true);

        $queue = new PurgeQueue();
        $queue->addPage(5);

        $result = $this->subject->purgeQueue($queue);

        self::assertTrue($result->success);
        self::assertSame(2, $result->urlCount);
        self::assertTrue($queue->isEmpty(), 'queue must be emptied so nothing is purged twice');
    }

    #[Test]
    public function queueMergesExplicitUrlsAndDeduplicates(): void
    {
        $this->urlBuilder->method('buildUrl')->willReturn('https://example.com/new');
        $this->api->expects(self::once())->method('purgeUrls')
            ->with(['https://example.com/new', 'https://example.com/old-slug'], $this->site, self::anything())
            ->willReturn(true);

        $queue = new PurgeQueue();
        $queue->addPage(5, [0]);
        $queue->addUrl($this->site, 'https://example.com/old-slug', 5);
        $queue->addUrl($this->site, 'https://example.com/old-slug', 5);
        $queue->addUrl($this->site, 'https://example.com/new', 5);

        $result = $this->subject->purgeQueue($queue);

        self::assertSame(2, $result->urlCount);
    }

    #[Test]
    public function queueSplitsIntoBatchesOfThirty(): void
    {
        $this->urlBuilder->method('buildUrl')->willReturnCallback(
            static fn(int $page): string => 'https://example.com/p' . $page
        );
        $batchSizes = [];
        $this->api->method('purgeUrls')->willReturnCallback(
            function (array $urls) use (&$batchSizes): bool {
                $batchSizes[] = count($urls);
                return true;
            }
        );

        $queue = new PurgeQueue();
        for ($page = 1; $page <= 65; $page++) {
            $queue->addPage($page, [0]);
        }

        $this->subject->purgeQueue($queue);

        self::assertSame([30, 30, 5], $batchSizes);
    }

    #[Test]
    public function apiFailureBecomesErrorResultInsteadOfBreakingTheSave(): void
    {
        $this->urlBuilder->method('buildUrl')->willReturn('https://example.com/a');
        $this->api->method('purgeUrls')->willThrowException(new CloudflareException('Zone not found'));

        $queue = new PurgeQueue();
        $queue->addPage(5, [0]);

        $result = $this->subject->purgeQueue($queue);

        self::assertTrue($result->hasErrors());
        self::assertSame(['Zone not found'], $result->errors);
    }

    #[Test]
    public function disabledIntegrationPurgesNothingButStillEmptiesTheQueue(): void
    {
        $config = $this->createMock(ConfigurationService::class);
        $config->method('isEnabled')->willReturn(false);
        $subject = new CacheClearService($this->siteUtility, $this->urlBuilder, $this->api, $config);
        $this->api->expects(self::never())->method('purgeUrls');

        $queue = new PurgeQueue();
        $queue->addPage(5, [0]);

        self::assertTrue($subject->purgeQueue($queue)->isEmpty());
        self::assertTrue($queue->isEmpty());
    }

    #[Test]
    public function emptyQueueIsANoOp(): void
    {
        $this->api->expects(self::never())->method('purgeUrls');

        self::assertTrue($this->subject->purgeQueue(new PurgeQueue())->isEmpty());
    }

    #[Test]
    public function queueRejectsInvalidPageIds(): void
    {
        $queue = new PurgeQueue();
        $queue->addPage(0);
        $queue->addPage(-1);

        self::assertTrue($queue->isEmpty());
    }

    #[Test]
    public function queueCollectsPageIdsFromPagesAndExplicitUrls(): void
    {
        $queue = new PurgeQueue();
        $queue->addPage(3);
        $queue->addUrl($this->site, 'https://example.com/x', 9);
        $queue->addUrl($this->site, 'https://example.com/y', 3);

        self::assertEqualsCanonicalizing([3, 9], $queue->getPageIds());
    }
}
