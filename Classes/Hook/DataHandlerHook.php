<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Hook;

use Pahy\Ignitercf\Service\CacheClearService;
use Pahy\Ignitercf\Service\ChangeRelevance;
use Pahy\Ignitercf\Service\ConfigurationService;
use Pahy\Ignitercf\Service\NotificationService;
use Pahy\Ignitercf\Service\PurgeQueue;
use Pahy\Ignitercf\Service\UrlBuilderService;
use Pahy\Ignitercf\Utility\SiteConfigurationUtility;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * DataHandler hook for automatic cache purging on content changes
 *
 * The hook methods only collect what is affected (into the PurgeQueue). The purge itself runs
 * once at the end of a DataHandler run, after TYPO3's own page cache for the affected pages has
 * been flushed, so Cloudflare cannot re-fetch a stale page from the origin.
 */
final class DataHandlerHook implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private const RELEVANT_TABLES = ['tt_content', 'pages'];

    /**
     * Upper limit of pages whose URLs are captured when a page tree is deleted or moved
     */
    private const MAX_SUBTREE_PAGES = 200;

    // =========================================================================
    // Datamap (create / edit)
    // =========================================================================

    /**
     * Before a page is changed: remember its current URLs when the change invalidates them
     * (new slug, hidden, deleted, ...). After the change they can no longer be generated.
     *
     * @param string $status 'new' or 'update'
     * @param string|int $id
     * @param array<string, mixed> $fieldArray
     */
    public function processDatamap_postProcessFieldArray(
        string $status,
        string $table,
        $id,
        array &$fieldArray,
        DataHandler $dataHandler
    ): void {
        if ($table !== 'pages' || $status !== 'update' || !is_numeric($id)) {
            return;
        }
        if (!ChangeRelevance::changesUrlOrVisibility($fieldArray) || !$this->isActive()) {
            return;
        }

        $this->capturePageUrls($this->getPageUidForRecord('pages', (int)$id), false);
    }

    /**
     * After each record was saved: queue the affected page (and, for page changes, its parent)
     *
     * @param string $status 'new' or 'update'
     * @param string|int $id Record UID (for 'new': temporary ID like 'NEW123')
     * @param array<string, mixed> $fieldArray Changed fields
     */
    public function processDatamap_afterDatabaseOperations(
        string $status,
        string $table,
        string|int $id,
        array $fieldArray,
        DataHandler $dataHandler
    ): void {
        if (!in_array($table, self::RELEVANT_TABLES, true) || !$this->isActive()) {
            return;
        }

        if ($status === 'new' && isset($dataHandler->substNEWwithIDs[$id])) {
            $id = $dataHandler->substNEWwithIDs[$id];
        }

        $recordUid = (int)$id;
        if ($recordUid === 0) {
            return;
        }

        // Deleted and hidden records are loaded as well: hiding or deleting changes the page output
        $record = BackendUtility::getRecord($table, $recordUid, '*', '', false);
        if ($record === null) {
            return;
        }

        $this->queueRecord($table, $record, $status === 'new' ? 'new' : 'update', $fieldArray);
    }

    /**
     * After all records of this run were saved: flush the page cache and purge once
     */
    public function processDatamap_afterAllOperations(DataHandler $dataHandler): void
    {
        $this->flushQueue($dataHandler);
    }

    // =========================================================================
    // Cmdmap (delete / move / copy / undelete / localize)
    // =========================================================================

    /**
     * Before a record is deleted or moved: remember what disappears from where
     *
     * @param string|int $id
     * @param mixed $value
     */
    public function processCmdmap_preProcess(
        string $command,
        string $table,
        $id,
        $value,
        DataHandler $dataHandler,
        $pasteUpdate = null
    ): void {
        if (!in_array($command, ['delete', 'move'], true) || !$this->isRelevantRecord($table, $id) || !$this->isActive()) {
            return;
        }

        $record = BackendUtility::getRecord($table, (int)$id, '*', '', false);
        if ($record === null) {
            return;
        }

        if ($table === 'pages') {
            // The page and its subtree lose their URLs; the old parent's menu changes
            $this->capturePageUrls($this->getPageUidForRecord('pages', (int)$id), true);
            $this->queue()->addPage((int)$record['pid']);
        } else {
            $this->queue()->addPage((int)$record['pid'], $this->languageIdsOf($record));
        }
    }

    /**
     * After a record was moved, copied, restored or localized: queue its (new) location
     *
     * @param string|int $id
     * @param mixed $value
     */
    public function processCmdmap_postProcess(
        string $command,
        string $table,
        $id,
        $value,
        DataHandler $dataHandler,
        $pasteUpdate = null,
        $pasteDatamap = null
    ): void {
        if (!in_array($command, ChangeRelevance::RELEVANT_COMMANDS, true) || !$this->isRelevantRecord($table, $id) || !$this->isActive()) {
            return;
        }

        $uids = [(int)$id];
        if ($command === 'copy' && isset($dataHandler->copyMappingArray_merged[$table][(int)$id])) {
            $uids[] = (int)$dataHandler->copyMappingArray_merged[$table][(int)$id];
        }

        foreach ($uids as $uid) {
            $record = BackendUtility::getRecord($table, $uid, '*', '', false);
            if ($record !== null) {
                $this->queueRecord($table, $record, 'new', []);
            }
        }
    }

    public function processCmdmap_afterFinish(DataHandler $dataHandler): void
    {
        $this->flushQueue($dataHandler);
    }

    // =========================================================================
    // Internals
    // =========================================================================

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $fieldArray
     */
    private function queueRecord(string $table, array $record, string $status, array $fieldArray): void
    {
        $languageIds = $this->languageIdsOf($record);

        if ($table === 'tt_content') {
            $this->queue()->addPage((int)$record['pid'], $languageIds);
            return;
        }

        // pages: a translation overlay row belongs to its default-language page
        $pageUid = $this->getPageUidForRecord('pages', (int)$record['uid'], $record);
        $this->queue()->addPage($pageUid, $languageIds);

        // Menus, page lists and breadcrumbs of the parent show this page
        if ($status === 'new' || ChangeRelevance::affectsParentListing($status, $fieldArray)) {
            $parentUid = (int)($record['pid'] ?? 0);
            if ($parentUid > 0) {
                $this->queue()->addPage($parentUid);
            }
        }
    }

    /**
     * Capture the current URLs of a page, optionally with its whole subtree, as explicit queue entries
     */
    private function capturePageUrls(int $pageUid, bool $withSubtree): void
    {
        if ($pageUid <= 0) {
            return;
        }

        $pageUids = [$pageUid];
        if ($withSubtree) {
            $pageUids = $this->getSubtreeUids($pageUid);
        }

        $siteUtility = GeneralUtility::makeInstance(SiteConfigurationUtility::class);
        $configurationService = GeneralUtility::makeInstance(ConfigurationService::class);
        $urlBuilder = GeneralUtility::makeInstance(UrlBuilderService::class);

        foreach ($pageUids as $uid) {
            foreach ($siteUtility->getSitesForPage($uid) as $siteConfig) {
                $site = $siteConfig['site'];
                if (!$configurationService->isSiteConfigured($site)) {
                    continue;
                }
                foreach ($site->getAllLanguages() as $language) {
                    if (!$language->isEnabled()) {
                        continue;
                    }
                    $url = $urlBuilder->buildUrl($uid, $language->getLanguageId(), $site, true);
                    if ($url !== null) {
                        $this->queue()->addUrl($site, $url, $uid);
                    }
                }
            }
        }
    }

    /**
     * @return list<int> The page and its descendants, limited to MAX_SUBTREE_PAGES
     */
    private function getSubtreeUids(int $pageUid): array
    {
        $pageRepository = GeneralUtility::makeInstance(PageRepository::class);
        $descendants = $pageRepository->getDescendantPageIdsRecursive($pageUid, 99, 0, [], true);
        $uids = array_merge([$pageUid], array_map('intval', $descendants));

        if (count($uids) > self::MAX_SUBTREE_PAGES) {
            $this->logger?->warning('IgniterCF: page tree too large, only the first pages are purged', [
                'page' => $pageUid,
                'pages' => count($uids),
                'limit' => self::MAX_SUBTREE_PAGES,
            ]);
            $uids = array_slice($uids, 0, self::MAX_SUBTREE_PAGES);
        }

        return $uids;
    }

    /**
     * Flush TYPO3's page cache for the queued pages, then purge Cloudflare once
     */
    private function flushQueue(DataHandler $dataHandler): void
    {
        if (!$dataHandler->isOuterMostInstance()) {
            return;
        }

        $queue = $this->queue();
        if ($queue->isEmpty()) {
            return;
        }

        $pageIds = $queue->getPageIds();

        try {
            if ($pageIds !== []) {
                GeneralUtility::makeInstance(CacheManager::class)->flushCachesInGroupByTags(
                    'pages',
                    array_map(static fn(int $id): string => 'pageId_' . $id, $pageIds)
                );
            }

            $result = GeneralUtility::makeInstance(CacheClearService::class)->purgeQueue($queue);

            $notificationService = GeneralUtility::makeInstance(NotificationService::class);
            if ($result->hasPurgedUrls()) {
                $notificationService->notifyPurgeSuccess($result->successCount, $result->siteIdentifier);
            }
            if ($result->hasErrors()) {
                $notificationService->notifyPurgeError($result->errors[0], $result->siteIdentifier);
            }
        } catch (\Throwable $e) {
            // A purge problem must never break saving; it is logged and the queue is dropped.
            $this->logger?->error('Cache purge failed', ['error' => $e->getMessage()]);
            $queue->reset();
        }
    }

    /**
     * @param string|int $id
     */
    private function isRelevantRecord(string $table, $id): bool
    {
        return in_array($table, self::RELEVANT_TABLES, true) && is_numeric($id) && (int)$id > 0;
    }

    /**
     * @param array<string, mixed>|null $record
     */
    private function getPageUidForRecord(string $table, int $uid, ?array $record = null): int
    {
        $record ??= BackendUtility::getRecord($table, $uid, 'uid,l10n_parent,sys_language_uid', '', false);
        if ($record === null) {
            return 0;
        }

        $parent = (int)($record['l10n_parent'] ?? 0);

        return ((int)($record['sys_language_uid'] ?? 0) > 0 && $parent > 0) ? $parent : (int)$record['uid'];
    }

    /**
     * @param array<string, mixed> $record
     * @return array<int>
     */
    private function languageIdsOf(array $record): array
    {
        $languageId = (int)($record['sys_language_uid'] ?? 0);

        return [$languageId === -1 ? PurgeQueue::ALL_LANGUAGES : $languageId];
    }

    private function isActive(): bool
    {
        $configurationService = GeneralUtility::makeInstance(ConfigurationService::class);

        return $configurationService->isEnabled() && $configurationService->isAutoPurgeOnSaveEnabled();
    }

    private function queue(): PurgeQueue
    {
        return GeneralUtility::makeInstance(PurgeQueue::class);
    }
}
