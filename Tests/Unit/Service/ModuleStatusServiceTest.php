<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Tests\Unit\Service;

use Pahy\Ignitercf\Service\CloudflareLogService;
use Pahy\Ignitercf\Service\ConfigurationService;
use Pahy\Ignitercf\Service\ModuleStatusService;
use Pahy\Ignitercf\Service\TestStatusService;
use Pahy\Ignitercf\Service\TranslationService;
use Pahy\Ignitercf\Utility\SiteConfigurationUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ModuleStatusServiceTest extends UnitTestCase
{
    private ConfigurationService&MockObject $config;
    private CloudflareLogService&MockObject $logService;
    private SiteConfigurationUtility&MockObject $siteUtility;
    private TestStatusService&MockObject $testStatus;
    private ModuleStatusService $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = $this->createMock(ConfigurationService::class);
        $this->logService = $this->createMock(CloudflareLogService::class);
        $this->siteUtility = $this->createMock(SiteConfigurationUtility::class);
        $this->testStatus = $this->createMock(TestStatusService::class);
        $this->testStatus->method('getLastTestInfo')->willReturn(null);
        $this->testStatus->method('getTestStatusBadge')->willReturn([]);
        $translation = $this->createMock(TranslationService::class);
        $translation->method('translate')->willReturnCallback(
            static fn(string $key, array $args = []): string => $key . ($args ? ':' . implode(',', $args) : '')
        );

        $this->subject = new ModuleStatusService(
            $this->config,
            $this->logService,
            $this->siteUtility,
            $this->testStatus,
            $translation
        );
    }

    private static function site(string $identifier): Site
    {
        return new Site($identifier, 1, ['base' => 'https://example.com/', 'languages' => []]);
    }

    #[Test]
    public function configurationStatusIsRedWhenDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);

        self::assertSame('red', $this->subject->getConfigurationStatus()['level']);
    }

    #[Test]
    public function configurationStatusIsRedWithoutSites(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->siteUtility->method('getAllSites')->willReturn([]);

        self::assertSame('module.status.noSitesConfigured', $this->subject->getConfigurationStatus()['tooltip']);
    }

    #[Test]
    #[DataProvider('configuredCounts')]
    public function configurationStatusReflectsHowManySitesAreConfigured(int $configured, string $level): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $sites = [['site' => self::site('a')], ['site' => self::site('b')]];
        $this->siteUtility->method('getAllSites')->willReturn($sites);
        $remaining = $configured;
        $this->config->method('isSiteConfigured')->willReturnCallback(
            static function () use (&$remaining): bool {
                return $remaining-- > 0;
            }
        );

        self::assertSame($level, $this->subject->getConfigurationStatus()['level']);
    }

    public static function configuredCounts(): array
    {
        return ['none' => [0, 'red'], 'some' => [1, 'yellow'], 'all' => [2, 'green']];
    }

    #[Test]
    #[DataProvider('operationStatistics')]
    public function operationStatusFollowsTheErrorRate(array $stats, string $level): void
    {
        $this->logService->method('getStatistics')->willReturn($stats);

        self::assertSame($level, $this->subject->getOperationStatus(3)['level']);
    }

    public static function operationStatistics(): array
    {
        return [
            'no activity' => [['total' => 0, 'success' => 0, 'errors' => 0], 'gray'],
            'all fine' => [['total' => 20, 'success' => 20, 'errors' => 0], 'green'],
            'exactly at the 10 percent limit' => [['total' => 10, 'success' => 9, 'errors' => 1], 'yellow'],
            'above the limit' => [['total' => 9, 'success' => 7, 'errors' => 2], 'red'],
        ];
    }

    #[Test]
    public function siteStatusExplainsWhatIsMissingAndNeverShowsTokenCharacters(): void
    {
        $this->siteUtility->method('getAllSites')->willReturn([
            ['site' => self::site('my-site')],
            ['site' => self::site('ready')],
        ]);
        $this->config->method('getZoneIdForSite')->willReturnCallback(
            static fn(Site $site): string => $site->getIdentifier() === 'ready' ? 'zone' : ''
        );
        $this->config->method('getApiTokenForSite')->willReturnCallback(
            static fn(Site $site): string => $site->getIdentifier() === 'ready' ? 'abcdefghijklmnop' : ''
        );
        $this->config->method('isSiteEnabled')->willReturn(true);

        $status = $this->subject->getSitesStatus();

        self::assertSame(['zone_id_missing', 'api_token_missing'], $status['my-site']['issues']);
        self::assertStringContainsString('IGNITERCF_ZONE_MY_SITE', $status['my-site']['hints'][0]['solution']);
        self::assertStringContainsString('IGNITERCF_TOKEN_MY_SITE', $status['my-site']['hints'][1]['solution']);
        self::assertTrue($status['ready']['isConfigured']);
        self::assertSame('***', $status['ready']['apiTokenMasked']);
        self::assertFalse($this->subject->areAllSitesConfigured($status));
    }

    #[Test]
    public function noSitesMeansNotAllConfigured(): void
    {
        self::assertFalse($this->subject->areAllSitesConfigured([]));
    }
}
