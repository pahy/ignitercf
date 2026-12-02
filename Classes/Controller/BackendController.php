<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Controller;

use Pahy\Ignitercf\Service\ChartDataService;
use Pahy\Ignitercf\Service\CloudflareLogService;
use Pahy\Ignitercf\Service\LogEntryPresenter;
use Pahy\Ignitercf\Service\ModuleStatusService;
use Pahy\Ignitercf\Service\ModuleUserSettings;
use Pahy\Ignitercf\Service\TranslationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Imaging\Icon;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;

/**
 * Backend module controller for IgniterCF administration
 */
#[AsController]
final class BackendController extends ActionController implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function __construct(
        private readonly ModuleTemplateFactory $moduleTemplateFactory,
        private readonly CloudflareLogService $cloudflareLogService,
        private readonly ChartDataService $chartDataService,
        private readonly IconFactory $iconFactory,
        private readonly PackageManager $packageManager,
        private readonly ModuleStatusService $moduleStatusService,
        private readonly ModuleUserSettings $userSettings,
        private readonly LogEntryPresenter $logEntryPresenter,
        private readonly TranslationService $translationService,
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
        $statisticsDays = $this->userSettings->getDays('statisticsDays');
        $chartDays = $this->userSettings->getDays('chartDays');

        // Get recent log entries and enrich with page titles
        $recentLogs = $this->cloudflareLogService->getRecentEntries(20);
        $recentLogs = $this->logEntryPresenter->enrich($recentLogs);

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
        $globalSettings = $this->moduleStatusService->getGlobalSettings();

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
        $sitesStatus = $this->moduleStatusService->getSitesStatus();

        // Get global settings
        $globalSettings = $this->moduleStatusService->getGlobalSettings();

        $moduleTemplate->assignMultiple([
            'sitesStatus' => $sitesStatus,
            'globalSettings' => $globalSettings,
            'allConfigured' => $this->moduleStatusService->areAllSitesConfigured($sitesStatus),
            'version' => $this->getExtensionVersion(),
        ]);

        return $moduleTemplate->renderResponse('Backend/Configuration');
    }

    /**
     * Save days preference for a specific setting
     */
    public function saveDaysAction(string $setting = 'chartDays', int $days = 7): ResponseInterface
    {
        $this->userSettings->setDays($setting, $days);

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

        $menuItems = [
            'index' => $this->translationService->translate('module.menu.dashboard'),
            'configuration' => $this->translationService->translate('module.menu.configuration'),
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
        $configStatus = $this->moduleStatusService->getConfigurationStatus();
        $operationStatus = $this->moduleStatusService->getOperationStatus(3);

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

    /**
     * @return array<int, string>
     */
    private function getDaysOptions(): array
    {
        $options = [];
        foreach (ModuleUserSettings::AVAILABLE_DAYS as $days) {
            $options[$days] = $this->translationService->translate('module.config.logRetentionValue', [$days]);
        }

        return $options;
    }
}
