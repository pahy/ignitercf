<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Service;

use Pahy\Ignitercf\Utility\SiteConfigurationUtility;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Status information shown in the backend module (header indicators and configuration view)
 */
class ModuleStatusService
{
    /** Share of failed purges (in percent) up to which the operation status is only "yellow" */
    private const WARNING_ERROR_RATE_PERCENT = 10;

    private const STATUS_ICON = 'actions-circle';

    public function __construct(
        private readonly ConfigurationService $configurationService,
        private readonly CloudflareLogService $cloudflareLogService,
        private readonly SiteConfigurationUtility $siteConfigurationUtility,
        private readonly TestStatusService $testStatusService,
        private readonly TranslationService $translationService
    ) {}

    /**
     * Configuration status of the whole extension (red/yellow/green)
     *
     * @return array{level: string, icon: string, tooltip: string}
     */
    public function getConfigurationStatus(): array
    {
        if (!$this->configurationService->isEnabled()) {
            return $this->status('red', 'module.status.extensionDisabled');
        }

        $sites = $this->siteConfigurationUtility->getAllSites();
        $totalCount = count($sites);

        if ($totalCount === 0) {
            return $this->status('red', 'module.status.noSitesConfigured');
        }

        $configuredCount = 0;
        foreach ($sites as $entry) {
            if ($this->configurationService->isSiteConfigured($entry['site'])) {
                $configuredCount++;
            }
        }

        if ($configuredCount === 0) {
            return $this->status('red', 'module.status.configNone');
        }

        return $this->status(
            $configuredCount === $totalCount ? 'green' : 'yellow',
            'module.status.configReady',
            [$configuredCount, $totalCount]
        );
    }

    /**
     * Operation status for the last N days (gray/green/yellow/red)
     *
     * @return array{level: string, icon: string, tooltip: string}
     */
    public function getOperationStatus(int $days): array
    {
        $statistics = $this->cloudflareLogService->getStatistics($days);
        $total = (int)($statistics['total'] ?? 0);
        $errors = (int)($statistics['errors'] ?? 0);
        $success = (int)($statistics['success'] ?? 0);

        if ($total === 0) {
            return $this->status('gray', 'module.status.noActivity', [$days]);
        }

        if ($errors === 0) {
            return $this->status('green', 'module.status.statusOk', [$success, $days]);
        }

        if (($errors / $total) * 100 <= self::WARNING_ERROR_RATE_PERCENT) {
            return $this->status('yellow', 'module.status.statusMixed', [$success, $errors, $days]);
        }

        return $this->status('red', 'module.status.statusErrors', [$errors, $days]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getGlobalSettings(): array
    {
        return [
            'enabled' => $this->configurationService->isEnabled(),
            'logLevel' => $this->configurationService->getLogLevel(),
            'logRetentionDays' => $this->configurationService->getLogRetentionDays(),
            'autoPurgeOnSave' => $this->configurationService->isAutoPurgeOnSaveEnabled(),
            'purgeOnClearAll' => $this->configurationService->isPurgeOnClearAllEnabled(),
            'middlewareEnabled' => $this->configurationService->isMiddlewareEnabled(),
        ];
    }

    /**
     * Configuration status of every site, including hints how to fix what is missing
     *
     * @return array<string, array<string, mixed>>
     */
    public function getSitesStatus(): array
    {
        $sitesStatus = [];

        foreach ($this->siteConfigurationUtility->getAllSites() as $entry) {
            $site = $entry['site'];
            $identifier = $site->getIdentifier();
            $sitesStatus[$identifier] = $this->describeSite($site);
        }

        return $sitesStatus;
    }

    /**
     * @param array<string, array<string, mixed>> $sitesStatus
     */
    public function areAllSitesConfigured(array $sitesStatus): bool
    {
        foreach ($sitesStatus as $status) {
            if (!$status['isConfigured']) {
                return false;
            }
        }

        return $sitesStatus !== [];
    }

    /**
     * @return array<string, mixed>
     */
    private function describeSite(Site $site): array
    {
        $identifier = $site->getIdentifier();
        $zoneId = $this->configurationService->getZoneIdForSite($site);
        $apiToken = $this->configurationService->getApiTokenForSite($site);
        $siteEnabled = $this->configurationService->isSiteEnabled($site);
        $envSuffix = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '_', $identifier));

        $issues = [];
        $hints = [];

        if ($zoneId === '') {
            $issues[] = 'zone_id_missing';
            $hints[] = [
                'type' => 'zone_id',
                'message' => 'Zone ID is not configured',
                'solution' => sprintf(
                    "Set environment variable: IGNITERCF_ZONE_%s=your-zone-id\nOr global: IGNITERCF_ZONE_ID=your-zone-id",
                    $envSuffix
                ),
                'link' => 'https://dash.cloudflare.com/ → Select domain → Overview → Zone ID',
            ];
        }

        if ($apiToken === '') {
            $issues[] = 'api_token_missing';
            $hints[] = [
                'type' => 'api_token',
                'message' => 'API Token is not configured',
                'solution' => sprintf(
                    "Set environment variable: IGNITERCF_TOKEN_%s=your-api-token\nOr global: IGNITERCF_API_TOKEN=your-api-token",
                    $envSuffix
                ),
                'link' => 'https://dash.cloudflare.com/profile/api-tokens → Create Token',
            ];
        }

        if (!$siteEnabled) {
            $issues[] = 'site_disabled';
            $hints[] = [
                'type' => 'site_disabled',
                'message' => 'Cloudflare is disabled for this site',
                'solution' => sprintf(
                    "In config/sites/%s/config.yaml, set:\ncloudflare:\n  enabled: true",
                    $identifier
                ),
            ];
        }

        $testInfo = $this->testStatusService->getLastTestInfo($identifier);

        return [
            'site' => $site,
            'identifier' => $identifier,
            'baseUrl' => (string)$site->getBase(),
            'zoneId' => $zoneId,
            'hasApiToken' => $apiToken !== '',
            'apiTokenMasked' => ConfigurationService::maskToken($apiToken),
            'siteEnabled' => $siteEnabled,
            'isConfigured' => $issues === [],
            'issues' => $issues,
            'hints' => $hints,
            'lastTestTime' => $testInfo['formattedTime'] ?? null,
            'lastTestStatus' => $testInfo['status'] ?? null,
            'testTooltipTime' => $testInfo['tooltipTime'] ?? null,
            'testBadge' => $this->testStatusService->getTestStatusBadge($identifier),
        ];
    }

    /**
     * @param array<int, string|int> $arguments
     * @return array{level: string, icon: string, tooltip: string}
     */
    private function status(string $level, string $labelKey, array $arguments = []): array
    {
        return [
            'level' => $level,
            'icon' => self::STATUS_ICON,
            'tooltip' => $this->translationService->translate($labelKey, $arguments),
        ];
    }
}
