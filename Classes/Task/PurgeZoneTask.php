<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Task;

use Pahy\Ignitercf\Service\CloudflareApiService;
use Pahy\Ignitercf\Service\ConfigurationService;
use Pahy\Ignitercf\Service\EmailNotificationService;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Scheduler\Task\AbstractTask;

/**
 * Scheduler task to purge a specific Cloudflare zone
 */
class PurgeZoneTask extends AbstractTask implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * Site identifier to purge
     */
    public string $siteIdentifier = '';

    public function execute(): bool
    {
        if (empty($this->siteIdentifier)) {
            $this->logger?->error('IgniterCF: Scheduler task failed - no site identifier configured');
            return false;
        }

        try {
            $container = GeneralUtility::getContainer();
            $configurationService = $container->get(ConfigurationService::class);

            if (($disabledReason = $configurationService->getDisabledReason()) !== null) {
                $this->logger?->warning('IgniterCF: Scheduler task skipped - ' . $disabledReason);
                return true;
            }

            $siteFinder = $container->get(SiteFinder::class);

            try {
                $site = $siteFinder->getSiteByIdentifier($this->siteIdentifier);
            } catch (\Exception $e) {
                $this->logger?->error('IgniterCF: Scheduler task failed - site not found', [
                    'siteIdentifier' => $this->siteIdentifier,
                ]);
                $this->sendErrorNotification($e, ['reason' => 'Site not found']);
                return false;
            }

            if (!$configurationService->isSiteConfigured($site)) {
                $this->logger?->error('IgniterCF: Scheduler task failed - site not configured', [
                    'siteIdentifier' => $this->siteIdentifier,
                ]);
                return false;
            }

            $cloudflareApiService = $container->get(CloudflareApiService::class);
            $cloudflareApiService->purgeEverything($site);

            $this->logger?->info('IgniterCF: Scheduler task - zone purged', [
                'siteIdentifier' => $this->siteIdentifier,
                'zoneId' => $configurationService->getZoneIdForSite($site),
            ]);

            return true;
        } catch (\Exception $e) {
            $this->logger?->error('IgniterCF: Scheduler task failed', [
                'siteIdentifier' => $this->siteIdentifier,
                'error' => $e->getMessage(),
            ]);
            $this->sendErrorNotification($e);
            return false;
        }
    }

    public function getAdditionalInformation(): string
    {
        return sprintf('Site: %s', $this->siteIdentifier ?: '(not configured)');
    }

    /**
     * Send error notification email
     */
    private function sendErrorNotification(\Throwable $exception, array $additionalContext = []): void
    {
        try {
            $emailService = GeneralUtility::getContainer()->get(EmailNotificationService::class);
            $emailService->notifyTaskError(
                'PurgeZoneTask',
                $exception,
                $this->siteIdentifier,
                $additionalContext
            );
        } catch (\Exception $e) {
            $this->logger?->warning('IgniterCF: Could not send error notification', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
