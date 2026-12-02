<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Service;

use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\SingletonInterface;

/**
 * Collects what has to be purged during one DataHandler run
 *
 * The DataHandler hooks only fill this queue; the actual purge happens once at the end of the
 * run, after TYPO3 flushed its own page cache. Purging earlier would let Cloudflare re-fetch the
 * still cached old page from the origin.
 */
class PurgeQueue implements SingletonInterface
{
    /** Language ID meaning "all enabled languages of the site" */
    public const ALL_LANGUAGES = -1;

    /** @var array<int, array<int, int>> page UID => language IDs */
    private array $pages = [];

    /** @var array<string, array{site: Site, url: string, pageId: int}> keyed by site + URL */
    private array $urls = [];

    /**
     * Queue a page; its URLs are generated when the queue is processed (after the change)
     *
     * @param array<int> $languageIds Language IDs, or [self::ALL_LANGUAGES]
     */
    public function addPage(int $pageId, array $languageIds = [self::ALL_LANGUAGES]): void
    {
        if ($pageId <= 0) {
            return;
        }

        foreach ($languageIds as $languageId) {
            $this->pages[$pageId][$languageId] = $languageId;
        }
    }

    /**
     * Queue a concrete URL, e.g. one captured before a change (old slug, deleted or moved page)
     */
    public function addUrl(Site $site, string $url, int $pageId = 0): void
    {
        $this->urls[$site->getIdentifier() . '|' . $url] = ['site' => $site, 'url' => $url, 'pageId' => $pageId];
    }

    /**
     * @return array<int, array<int>> page UID => language IDs
     */
    public function getPages(): array
    {
        return array_map('array_values', $this->pages);
    }

    /**
     * @return list<array{site: Site, url: string, pageId: int}>
     */
    public function getUrls(): array
    {
        return array_values($this->urls);
    }

    /**
     * @return list<int>
     */
    public function getPageIds(): array
    {
        $pageIds = array_keys($this->pages);
        foreach ($this->urls as $entry) {
            if ($entry['pageId'] > 0) {
                $pageIds[] = $entry['pageId'];
            }
        }

        return array_values(array_unique($pageIds));
    }

    public function isEmpty(): bool
    {
        return $this->pages === [] && $this->urls === [];
    }

    public function reset(): void
    {
        $this->pages = [];
        $this->urls = [];
    }
}
