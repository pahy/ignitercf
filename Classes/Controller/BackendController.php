<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Controller;

use Pahy\Ignitercf\Service\ChartDataService;
use Pahy\Ignitercf\Service\CloudflareLogService;
use Pahy\Ignitercf\Service\ConfigurationService;
use Pahy\Ignitercf\Service\TestStatusService;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Imaging\Icon;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Backend\Utility\BackendUtility;

/**
 * Backend module controller for IgniterCF administration
 */
#[AsController]
final class BackendController extends ActionController implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private const UC_KEY = 'ignitercf';
    private const DEFAULT_DAYS = 7;
    private const AVAILABLE_DAYS = [7, 14, 30, 90];

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly SiteFinder $siteFinder,
        private readonly ConfigurationService $configurationService,
        private readonly CloudflareLogService $cloudflareLogService,
        private readonly ChartDataService $chartDataService,
        private readonly IconFactory $iconFactory,
        private readonly PackageManager $packageManager,
        private readonly LanguageServiceFactory $languageServiceFactory,
        private readonly TestStatusService $testStatusService,
    ) {}

    /**
     * Dashboard view - Statistics & Purge Activity
     */
    public function indexAction(): ResponseInterface
    {
        $moduleTemplate = $this->moduleTemplateFactory->create($this->request);
        $moduleTemplate->setTitle('IgniterCF', 'IgniterCF - Cloudflare Cache Management');
        $this->addDocHeaderMenu($moduleTemplate, 'index');

        // Get user's days preferences
        $statisticsDays = $this->getUserSetting('statisticsDays');
        $chartDays = $this->getUserSetting('chartDays');

        // Get recent log entries and enrich with page titles
        $recentLogs = $this->cloudflareLogService->getRecentEntries(20);
        $recentLogs = $this->enrichLogsWithPageTitles($recentLogs);

        // Get statistics for selected period
        $statistics = $this->cloudflareLogService->getStatistics($statisticsDays);

        // Get chart data (from cache or generate if stale)
        $chartData = $this->chartDataService->getDataOrGenerate(60);
        $chartDataAge = $this->chartDataService->getCacheAgeMinutes();

        // Filter chart data to selected days
        $dailyData = $chartData['daily'] ?? [];
        if (count($dailyData) > $chartDays) {
            $dailyData = array_slice($dailyData, -$chartDays);
        }

        // Get global settings for header status
        $globalSettings = $this->getGlobalSettings();

        $moduleTemplate->assignMultiple([
            'recentLogs' => $recentLogs,
            'statistics' => $statistics,
            'globalSettings' => $globalSettings,
            'chartDataAge' => $chartDataAge,
            'chartDataJson' => json_encode($dailyData),
            'statisticsDays' => $statisticsDays,
            'chartDays' => $chartDays,
            'availableDays' => $this->getDaysOptions(),
            'version' => $this->getExtensionVersion(),
        ]);

        return $moduleTemplate->renderResponse('Backend/Index');
    }

    /**
     * Configuration view - Site Configuration Status & Settings
     */
    public function configurationAction(): ResponseInterface
    {
        $moduleTemplate = $this->moduleTemplateFactory->create($this->request);
        $moduleTemplate->setTitle('IgniterCF', 'IgniterCF - Cloudflare Cache Management');
        $this->addDocHeaderMenu($moduleTemplate, 'configuration');

        // Get all sites with their configuration status
        $sitesStatus = $this->getSitesStatus();

        // Get global settings
        $globalSettings = $this->getGlobalSettings();

        $moduleTemplate->assignMultiple([
            'sitesStatus' => $sitesStatus,
            'globalSettings' => $globalSettings,
            'allConfigured' => $this->areAllSitesConfigured($sitesStatus),
            'version' => $this->getExtensionVersion(),
        ]);

        return $moduleTemplate->renderResponse('Backend/Configuration');
    }

    /**
     * Save days preference for a specific setting
     */
    public function saveDaysAction(string $setting = 'chartDays', int $days = 7): ResponseInterface
    {
        $allowedSettings = ['statisticsDays', 'chartDays'];
        if (in_array($setting, $allowedSettings, true) && in_array($days, self::AVAILABLE_DAYS, true)) {
            $this->setUserSetting($setting, $days);
        }

        return $this->redirect('index');
    }

    /**
     * Add docheader elements (two rows: title on top, menu + status below)
     */
    private function addDocHeaderMenu(ModuleTemplate $moduleTemplate, string $currentAction): void
    {
        $buttonBar = $moduleTemplate->getDocHeaderComponent()->getButtonBar();
        $uriBuilder = $this->uriBuilder;
        $uriBuilder->setRequest($this->request);

        // Row 1 (buttons bar - will be moved to top via CSS): Title left, Status right
        $titleButton = $buttonBar->makeLinkButton()
            ->setHref('#')
            ->setTitle('IgniterCF - Cloudflare Cache Management')
            ->setShowLabelText(true)
            ->setIcon($this->iconFactory->getIcon('module-ignitercf', Icon::SIZE_SMALL))
            ->setClasses('ignitercf-status-indicator ignitercf-docheader-title');
        $buttonBar->addButton($titleButton, ButtonBar::BUTTON_POSITION_LEFT, 1);

        $this->addStatusIndicators($buttonBar);

        // Row 2 (navigation bar - will be moved to bottom via CSS): Dropdown menu
        $menu = $moduleTemplate->getDocHeaderComponent()->getMenuRegistry()->makeMenu();
        $menu->setIdentifier('ignitercf_menu');

        $languageService = $this->getLanguageService();
        $menuItems = [
            'index' => $languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.menu.dashboard'),
            'configuration' => $languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.menu.configuration'),
        ];

        foreach ($menuItems as $action => $label) {
            $menuItem = $menu->makeMenuItem()
                ->setTitle($label)
                ->setHref($uriBuilder->reset()->uriFor($action, [], 'Backend'))
                ->setActive($currentAction === $action);
            $menu->addMenuItem($menuItem);
        }

        $moduleTemplate->getDocHeaderComponent()->getMenuRegistry()->addMenu($menu);
    }

    /**
     * Add status indicators to the docheader button bar
     */
    private function addStatusIndicators(ButtonBar $buttonBar): void
    {
        // Get status data
        $configStatus = $this->getConfigurationStatus();
        $operationStatus = $this->getOperationStatus(3);

        // Configuration status indicator
        $this->addStatusButton($buttonBar, $configStatus, 90);

        // Operation status indicator (last 3 days)
        $this->addStatusButton($buttonBar, $operationStatus, 91);
    }

    /**
     * Add a single status button to the button bar
     */
    private function addStatusButton(ButtonBar $buttonBar, array $status, int $position): void
    {
        $button = $buttonBar->makeLinkButton()
            ->setHref('#')
            ->setTitle($status['tooltip'])
            ->setShowLabelText(true)
            ->setIcon($this->iconFactory->getIcon($status['icon'], Icon::SIZE_SMALL))
            ->setClasses('ignitercf-status-indicator ignitercf-status-' . $status['level']);
        $buttonBar->addButton($button, ButtonBar::BUTTON_POSITION_RIGHT, $position);
    }

    /**
     * Get configuration status (green/yellow/red)
     *
     * @return array{level: string, icon: string, tooltip: string}
     */
    private function getConfigurationStatus(): array
    {
        $languageService = $this->getLanguageService();

        if (!$this->configurationService->isEnabled()) {
            return [
                'level' => 'red',
                'icon' => 'actions-circle',
                'tooltip' => $languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.status.extensionDisabled'),
            ];
        }

        $sites = $this->siteFinder->getAllSites();
        $configuredCount = 0;
        $totalCount = count($sites);

        foreach ($sites as $site) {
            if ($this->configurationService->isSiteConfigured($site)) {
                $configuredCount++;
            }
        }

        if ($totalCount === 0) {
            return [
                'level' => 'red',
                'icon' => 'actions-circle',
                'tooltip' => $languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.status.noSitesConfigured'),
            ];
        }

        if ($configuredCount === $totalCount) {
            return [
                'level' => 'green',
                'icon' => 'actions-circle',
                'tooltip' => sprintf($languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.status.configReady'), $configuredCount, $totalCount),
            ];
        }

        if ($configuredCount > 0) {
            return [
                'level' => 'yellow',
                'icon' => 'actions-circle',
                'tooltip' => sprintf($languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.status.configReady'), $configuredCount, $totalCount),
            ];
        }

        return [
            'level' => 'red',
            'icon' => 'actions-circle',
            'tooltip' => $languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.status.configNone'),
        ];
    }

    /**
     * Get operation status for the last N days (green/yellow/red)
     *
     * @return array{level: string, icon: string, tooltip: string}
     */
    private function getOperationStatus(int $days): array
    {
        $languageService = $this->getLanguageService();
        $statistics = $this->cloudflareLogService->getStatistics($days);

        $total = (int)($statistics['total'] ?? 0);
        $errors = (int)($statistics['errors'] ?? 0);
        $success = (int)($statistics['success'] ?? 0);

        if ($total === 0) {
            return [
                'level' => 'gray',
                'icon' => 'actions-circle',
                'tooltip' => sprintf($languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.status.noActivity'), $days),
            ];
        }

        $errorRate = $total > 0 ? ($errors / $total) * 100 : 0;

        if ($errors === 0) {
            return [
                'level' => 'green',
                'icon' => 'actions-circle',
                'tooltip' => sprintf($languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.status.statusOk'), $success, $days),
            ];
        }

        if ($errorRate <= 10) {
            return [
                'level' => 'yellow',
                'icon' => 'actions-circle',
                'tooltip' => sprintf($languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.status.statusMixed'), $success, $errors, $days),
            ];
        }

        return [
            'level' => 'red',
            'icon' => 'actions-circle',
            'tooltip' => sprintf($languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.status.statusErrors'), $errors, $days),
        ];
    }

    /**
     * Get global settings array
     *
     * @return array<string, mixed>
     */
    private function getGlobalSettings(): array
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
     * Get user setting from BE_USER->uc
     */
    private function getUserSetting(string $key): int
    {
        $uc = $GLOBALS['BE_USER']->uc[self::UC_KEY] ?? [];
        $value = (int)($uc[$key] ?? self::DEFAULT_DAYS);

        // Validate against available options
        if (!in_array($value, self::AVAILABLE_DAYS, true)) {
            $value = self::DEFAULT_DAYS;
        }

        return $value;
    }

    /**
     * Save user setting to BE_USER->uc
     */
    private function setUserSetting(string $key, int $value): void
    {
        if (!isset($GLOBALS['BE_USER']->uc[self::UC_KEY])) {
            $GLOBALS['BE_USER']->uc[self::UC_KEY] = [];
        }
        $GLOBALS['BE_USER']->uc[self::UC_KEY][$key] = $value;
        $GLOBALS['BE_USER']->writeUC();
    }

    /**
     * Get days options for dropdown
     *
     * @return array<int, string>
     */
    private function getExtensionVersion(): string
    {
        try {
            $package = $this->packageManager->getPackage('ignitercf');
            return $package->getPackageMetaData()->getVersion() ?: 'unknown';
        } catch (\Exception $e) {
            $this->logger?->warning('IgniterCF: Could not determine extension version', ['error' => $e->getMessage()]);
            return 'unknown';
        }
    }

    private function getDaysOptions(): array
    {
        $languageService = $this->getLanguageService();
        $daysLabel = $languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.config.logRetentionValue');
        $options = [];
        foreach (self::AVAILABLE_DAYS as $days) {
            $options[$days] = sprintf($daysLabel, $days);
        }
        return $options;
    }

    private function getLanguageService(): LanguageService
    {
        return $this->languageServiceFactory->create('default');
    }

    /**
     * Get configuration status for all sites
     *
     * @return array<string, array<string, mixed>>
     */
    private function getSitesStatus(): array
    {
        $sites = $this->siteFinder->getAllSites();
        $sitesStatus = [];

        foreach ($sites as $site) {
            $identifier = $site->getIdentifier();
            $zoneId = $this->configurationService->getZoneIdForSite($site);
            $apiToken = $this->configurationService->getApiTokenForSite($site);
            $siteEnabled = $this->configurationService->isSiteEnabled($site);

            $issues = [];
            $hints = [];

            // Check Zone ID
            if (empty($zoneId)) {
                $issues[] = 'zone_id_missing';
                $envVarNameZone = 'IGNITERCF_ZONE_' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '_', $identifier));
                $hints[] = [
                    'type' => 'zone_id',
                    'message' => 'Zone ID is not configured',
                    'solution' => sprintf(
                        'Set environment variable: %s=your-zone-id%sOr global: IGNITERCF_ZONE_ID=your-zone-id',
                        $envVarNameZone,
                        "\n"
                    ),
                    'link' => 'https://dash.cloudflare.com/ → Select domain → Overview → Zone ID',
                ];
            }

            // Check API Token
            if (empty($apiToken)) {
                $issues[] = 'api_token_missing';
                $envVarName = 'IGNITERCF_TOKEN_' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '_', $identifier));
                $hints[] = [
                    'type' => 'api_token',
                    'message' => 'API Token is not configured',
                    'solution' => sprintf(
                        'Set environment variable: %s=your-api-token%sOr global: IGNITERCF_API_TOKEN=your-api-token',
                        $envVarName,
                        "\n"
                    ),
                    'link' => 'https://dash.cloudflare.com/profile/api-tokens → Create Token',
                ];
            }

            // Check if site is disabled
            if (!$siteEnabled) {
                $issues[] = 'site_disabled';
                $hints[] = [
                    'type' => 'site_disabled',
                    'message' => 'Cloudflare is disabled for this site',
                    'solution' => sprintf(
                        'In config/sites/%s/config.yaml, set:%scloudflare:%s  enabled: true',
                        $identifier,
                        "\n",
                        "\n"
                    ),
                ];
            }

            $isConfigured = empty($issues) && $siteEnabled;

            // Get last test information
            $testInfo = $this->testStatusService->getLastTestInfo($identifier);
            $testBadge = $this->testStatusService->getTestStatusBadge($identifier);

            $sitesStatus[$identifier] = [
                'site' => $site,
                'identifier' => $identifier,
                'baseUrl' => (string)$site->getBase(),
                'zoneId' => $zoneId,
                'hasApiToken' => !empty($apiToken),
                'apiTokenMasked' => !empty($apiToken) ? substr($apiToken, 0, 8) . '***' : '',
                'siteEnabled' => $siteEnabled,
                'isConfigured' => $isConfigured,
                'issues' => $issues,
                'hints' => $hints,
                'lastTestTime' => $testInfo['formattedTime'] ?? null,
                'lastTestStatus' => $testInfo['status'] ?? null,
                'testTooltipTime' => $testInfo['tooltipTime'] ?? null,
                'testBadge' => $testBadge,
            ];
        }

        return $sitesStatus;
    }

    /**
     * Check if all sites are properly configured
     *
     * @param array<string, array<string, mixed>> $sitesStatus
     */
    private function areAllSitesConfigured(array $sitesStatus): bool
    {
        foreach ($sitesStatus as $status) {
            if (!$status['isConfigured']) {
                return false;
            }
        }

        return !empty($sitesStatus);
    }

    /**
     * Enrich log entries with page info (title, ID, paths)
     *
     * @param array<int, array<string, mixed>> $logs Log entries
     * @return array<int, array<string, mixed>> Enriched log entries
     */
    private function enrichLogsWithPageTitles(array $logs): array
    {
        $languageService = $this->getLanguageService();

        foreach ($logs as &$log) {
            // For purge_everything, show "All pages"
            if (($log['type'] ?? '') === 'purge_everything') {
                $log['pages_display'] = $languageService->sL('LLL:EXT:ignitercf/Resources/Private/Language/locallang.xlf:module.log.allPages');
                continue;
            }

            // For purge_urls, get page info from page_ids and urls
            $pageIds = $log['page_ids'] ?? [];
            $urls = $log['urls'] ?? [];

            if (empty($pageIds) && empty($urls)) {
                $log['pages_display'] = '–';
                continue;
            }

            // Build page info display
            $pageInfoParts = [];

            // Get page title for each page ID
            foreach ($pageIds as $pageId) {
                $pageRecord = BackendUtility::getRecord('pages', (int)$pageId, 'uid,title');
                if ($pageRecord) {
                    $pageInfoParts[] = $pageRecord['title'] . ' [' . $pageRecord['uid'] . ']';
                } else {
                    $pageInfoParts[] = '[' . $pageId . ']';
                }
            }

            // Extract paths from URLs
            $paths = [];
            foreach ($urls as $url) {
                $parsedUrl = parse_url($url);
                if (isset($parsedUrl['path'])) {
                    $paths[] = $parsedUrl['path'];
                }
            }

            // Combine: "Title [ID] /path1, /path2, ..."
            $display = implode(', ', $pageInfoParts);
            if (!empty($paths)) {
                $display .= ' ' . implode(', ', $paths);
            }

            $log['pages_display'] = $display;
        }

        return $logs;
    }
}
