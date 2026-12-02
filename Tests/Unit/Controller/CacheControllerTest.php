<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Unit\Controller;

use Pahy\Ignitercf\Controller\CacheController;
use Pahy\Ignitercf\Dto\PurgeResult;
use Pahy\Ignitercf\Service\CacheClearService;
use Pahy\Ignitercf\Service\CloudflareApiService;
use Pahy\Ignitercf\Service\ConfigurationService;
use Pahy\Ignitercf\Service\TestStatusService;
use Pahy\Ignitercf\Service\TranslationService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class CacheControllerTest extends UnitTestCase
{
    private CacheClearService&MockObject $cacheClearService;
    private ConfigurationService&MockObject $configurationService;
    private CacheController $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cacheClearService = $this->createMock(CacheClearService::class);
        $this->configurationService = $this->createMock(ConfigurationService::class);
        $this->configurationService->method('isBlockedByDevelopmentContext')->willReturn(false);

        $translation = $this->createMock(TranslationService::class);
        $translation->method('translate')->willReturnCallback(
            static fn(string $key, array $args = []): string => $key . ($args ? ':' . implode(',', $args) : '')
        );

        $this->subject = new CacheController(
            $this->cacheClearService,
            $this->createMock(CloudflareApiService::class),
            $this->configurationService,
            $this->createSiteFinder(),
            $this->createMock(TestStatusService::class),
            $translation,
        );
    }

    /** SiteFinder is a readonly class and cannot be mocked; these tests never touch it. */
    private function createSiteFinder(): SiteFinder
    {
        return (new \ReflectionClass(SiteFinder::class))->newInstanceWithoutConstructor();
    }

    /** @return array{success: bool, message: string} */
    private function decode(\Psr\Http\Message\ResponseInterface $response): array
    {
        return json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function clearPageReportsSuccessOnlyWhenUrlsWerePurged(): void
    {
        $this->cacheClearService->method('clearCacheForPage')
            ->willReturn(PurgeResult::success(2, ['https://a', 'https://b'], 'main'));

        $response = $this->subject->clearPageAction((new ServerRequest())->withQueryParams(['pageId' => '7']));

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->decode($response)['success']);
    }

    #[Test]
    public function clearPageReportsFailureWhenCloudflareRejected(): void
    {
        $this->cacheClearService->method('clearCacheForPage')
            ->willReturn(PurgeResult::failure('Zone not found', 'main'));

        $response = $this->subject->clearPageAction((new ServerRequest())->withQueryParams(['pageId' => '7']));
        $data = $this->decode($response);

        self::assertSame(502, $response->getStatusCode());
        self::assertFalse($data['success']);
        self::assertStringContainsString('Zone not found', $data['message']);
    }

    #[Test]
    public function clearPageReportsNothingPurgedInsteadOfFakeSuccess(): void
    {
        $this->cacheClearService->method('clearCacheForPage')->willReturn(PurgeResult::empty());

        $data = $this->decode(
            $this->subject->clearPageAction((new ServerRequest())->withQueryParams(['pageId' => '7']))
        );

        self::assertFalse($data['success']);
        self::assertStringStartsWith('ajax.nothingPurged', $data['message']);
    }

    #[Test]
    public function clearPageRejectsInvalidPageId(): void
    {
        $response = $this->subject->clearPageAction(new ServerRequest());

        self::assertSame(400, $response->getStatusCode());
        self::assertFalse($this->decode($response)['success']);
    }

    #[Test]
    public function clearPageExplainsDevelopmentGuard(): void
    {
        $configurationService = $this->createMock(ConfigurationService::class);
        $configurationService->method('isBlockedByDevelopmentContext')->willReturn(true);
        $this->cacheClearService->expects(self::never())->method('clearCacheForPage');

        $subject = new CacheController(
            $this->cacheClearService,
            $this->createMock(CloudflareApiService::class),
            $configurationService,
            $this->createSiteFinder(),
            $this->createMock(TestStatusService::class),
            $this->createMock(TranslationService::class),
        );

        $response = $subject->clearPageAction((new ServerRequest())->withQueryParams(['pageId' => '7']));

        self::assertFalse($this->decode($response)['success']);
    }

    #[Test]
    public function clearAllReportsPartialFailureAsFailure(): void
    {
        $this->cacheClearService->method('clearAllZones')->willReturn(
            PurgeResult::merge([
                PurgeResult::success(1, [], 'a'),
                PurgeResult::failure('Invalid token', 'b'),
            ])
        );

        $response = $this->subject->clearAllAction(new ServerRequest());

        self::assertSame(502, $response->getStatusCode());
        self::assertFalse($this->decode($response)['success']);
    }

    #[Test]
    public function clearAllReportsSuccess(): void
    {
        $this->cacheClearService->method('clearAllZones')->willReturn(PurgeResult::success(1, [], 'a'));

        self::assertTrue($this->decode($this->subject->clearAllAction(new ServerRequest()))['success']);
    }

    #[Test]
    public function clearAllReportsNothingPurgedWhenNoZoneConfigured(): void
    {
        $this->cacheClearService->method('clearAllZones')->willReturn(PurgeResult::empty());

        self::assertFalse($this->decode($this->subject->clearAllAction(new ServerRequest()))['success']);
    }
}
