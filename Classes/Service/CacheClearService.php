<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Service;

use Pahy\Ignitercf\Dto\PurgeResult;
use Pahy\Ignitercf\Exception\CloudflareException;
use Pahy\Ignitercf\Utility\SiteConfigurationUtility;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Central orchestration service for Cloudflare cache clearing
 */
class CacheClearService implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function __construct(
        private readonly SiteConfigurationUtility $siteConfigurationUtility,
        private readonly UrlBuilderService $urlBuilderService,
        private readonly CloudflareApiService $cloudflareApiService,
        private readonly ConfigurationService $configurationService
    ) {}

    /**
     * Purge cache for specific pages and languages
     *
     * @param array<int> $pageIds Page UIDs to purge
     * @param array<int> $languageIds Language UIDs to purge
     * @return PurgeResult Result of the purge operation
     */
    public function clearCacheForPages(array $pageIds, array $languageIds): PurgeResult
    {
        if (!$this->configurationService->isEnabled()) {
            return PurgeResult::empty();
        }

        $urlsByZone = [];
        $this->collectPages($urlsByZone, array_fill_keys($pageIds, $languageIds), false);

        return $this->purgeUrlsByZone($urlsByZone);
    }

    /**
     * Purge everything collected in a queue (pages resolved to URLs now, plus explicit URLs)
     *
     * Hidden and deleted pages are included: the change that queued them may be exactly the
     * hiding or deletion whose old version Cloudflare still holds. The queue is emptied.
     */
    public function purgeQueue(PurgeQueue $queue): PurgeResult
    {
        if ($queue->isEmpty()) {
            return PurgeResult::empty();
        }

        $pages = $queue->getPages();
        $explicitUrls = $queue->getUrls();
        $queue->reset();

        if (!$this->configurationService->isEnabled()) {
            return PurgeResult::empty();
        }

        $urlsByZone = [];
        $this->collectPages($urlsByZone, $pages, true);

        foreach ($explicitUrls as $entry) {
            $this->addUrlToZone($urlsByZone, $entry['site'], $entry['url'], $entry['pageId']);
        }

        return $this->purgeUrlsByZone($urlsByZone);
    }

    /**
     * @param array<string, array{urls: array<string>, page_ids: array<int>, site: Site}> $urlsByZone
     * @param array<int, array<int>> $languageIdsByPage
     */
    private function collectPages(array &$urlsByZone, array $languageIdsByPage, bool $includeInvisible): void
    {
        foreach ($languageIdsByPage as $pageId => $languageIds) {
            foreach ($this->siteConfigurationUtility->getSitesForPage($pageId) as $siteConfig) {
                $site = $siteConfig['site'];

                if (!$this->configurationService->isSiteConfigured($site)) {
                    continue;
                }

                foreach ($this->expandLanguageIds($languageIds, $site) as $languageId) {
                    $url = $this->urlBuilderService->buildUrl($pageId, $languageId, $site, $includeInvisible);

                    if ($url !== null) {
                        $this->addUrlToZone($urlsByZone, $site, $url, $pageId);
                    }
                }
            }
        }
    }

    /**
     * @param array<string, array{urls: array<string>, page_ids: array<int>, site: Site}> $urlsByZone
     */
    private function addUrlToZone(array &$urlsByZone, Site $site, string $url, int $pageId): void
    {
        if (!$this->configurationService->isSiteConfigured($site)) {
            return;
        }

        $zoneId = $this->configurationService->getZoneIdForSite($site);
        $urlsByZone[$zoneId] ??= ['urls' => [], 'page_ids' => [], 'site' => $site];

        if (!in_array($url, $urlsByZone[$zoneId]['urls'], true)) {
            $urlsByZone[$zoneId]['urls'][] = $url;
        }
        if ($pageId > 0 && !in_array($pageId, $urlsByZone[$zoneId]['page_ids'], true)) {
            $urlsByZone[$zoneId]['page_ids'][] = $pageId;
        }
    }

    /**
     * @param array<int> $languageIds
     * @return array<int>
     */
    private function expandLanguageIds(array $languageIds, Site $site): array
    {
        if (!in_array(PurgeQueue::ALL_LANGUAGES, $languageIds, true)) {
            return $languageIds;
        }

        $expanded = [];
        foreach ($site->getAllLanguages() as $language) {
            if ($language->isEnabled()) {
                $expanded[] = $language->getLanguageId();
            }
        }

        return array_values(array_unique([...array_diff($languageIds, [PurgeQueue::ALL_LANGUAGES]), ...$expanded]));
    }

    /**
     * Purge cache for a single page (all languages)
     *
     * @param int $pageId Page UID
     * @return PurgeResult Result of the purge operation
     */
    public function clearCacheForPage(int $pageId): PurgeResult
    {
        // Check global enabled flag
        if (!$this->configurationService->isEnabled()) {
            return PurgeResult::empty();
        }

        $siteConfigs = $this->siteConfigurationUtility->getSitesForPage($pageId);

        if (empty($siteConfigs)) {
            return PurgeResult::empty();
        }

        $site = $siteConfigs[0]['site'];
        $languageIds = [];

        foreach ($site->getAllLanguages() as $language) {
            if ($language->isEnabled()) {
                $languageIds[] = $language->getLanguageId();
            }
        }

        return $this->clearCacheForPages([$pageId], $languageIds);
    }

    /**
     * Purge entire cache for all configured zones
     *
     * @return PurgeResult Result of the purge operation
     */
    public function clearAllZones(): PurgeResult
    {
        // Check global enabled flag
        if (!$this->configurationService->isEnabled()) {
            return PurgeResult::empty();
        }

        $allSites = $this->siteConfigurationUtility->getAllSites();
        $results = [];

        foreach ($allSites as $siteData) {
            $site = $siteData['site'];

            // Check if site has valid Cloudflare configuration
            if (!$this->configurationService->isSiteConfigured($site)) {
                continue;
            }

            $zoneId = $this->configurationService->getZoneIdForSite($site);

            try {
                $this->cloudflareApiService->purgeEverything($site);

                $this->logger?->info('Cloudflare zone purged (everything)', [
                    'zone_id' => $zoneId,
                    'site' => $site->getIdentifier(),
                ]);

                $results[] = PurgeResult::success(1, [], $site->getIdentifier());
            } catch (CloudflareException $e) {
                $this->logger?->error('Cloudflare purge everything failed', [
                    'zone_id' => $zoneId,
                    'site' => $site->getIdentifier(),
                    'error' => $e->getMessage(),
                ]);

                $results[] = PurgeResult::failure($e->getMessage(), $site->getIdentifier());
            }
        }

        return empty($results) ? PurgeResult::empty() : PurgeResult::merge($results);
    }

    /**
     * Internal: Purge URLs grouped by zone
     *
     * @param array<string, array{urls: array<string>, page_ids: array<int>, site: \TYPO3\CMS\Core\Site\Entity\Site}> $urlsByZone
     * @return PurgeResult Result of the purge operation
     */
    private function purgeUrlsByZone(array $urlsByZone): PurgeResult
    {
        if (empty($urlsByZone)) {
            return PurgeResult::empty();
        }

        $results = [];

        foreach ($urlsByZone as $zoneId => $data) {
            $urls = $data['urls'];
            $pageIds = $data['page_ids'] ?? [];
            $site = $data['site'];

            // Split into batches of 30 URLs
            $batches = array_chunk($urls, 30);

            foreach ($batches as $batch) {
                try {
                    $success = $this->cloudflareApiService->purgeUrls($batch, $site, $pageIds);

                    if ($success) {
                        $this->logger?->info('Cloudflare cache purged', [
                            'zone_id' => $zoneId,
                            'urls_count' => count($batch),
                            'urls' => $batch,
                            'page_ids' => $pageIds,
                        ]);

                        $results[] = PurgeResult::success(count($batch), $batch, $site->getIdentifier());
                    }
                } catch (CloudflareException $e) {
                    $this->logger?->error('Cloudflare purge failed', [
                        'zone_id' => $zoneId,
                        'urls' => $batch,
                        'page_ids' => $pageIds,
                        'error' => $e->getMessage(),
                    ]);

                    $results[] = PurgeResult::failure($e->getMessage(), $site->getIdentifier());
                    // Don't rethrow - save operation should succeed
                }
            }
        }

        return empty($results) ? PurgeResult::empty() : PurgeResult::merge($results);
    }
}
