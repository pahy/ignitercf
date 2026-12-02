<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Service;

use TYPO3\CMS\Backend\Utility\BackendUtility;

/**
 * Prepares log entries for the backend module (page titles and paths)
 */
class LogEntryPresenter
{
    public function __construct(
        private readonly TranslationService $translationService
    ) {}

    /**
     * Add a human-readable "pages_display" to each log entry
     *
     * @param array<int, array<string, mixed>> $logs
     * @return array<int, array<string, mixed>>
     */
    public function enrich(array $logs): array
    {
        foreach ($logs as &$log) {
            $log['pages_display'] = $this->describe($log);
        }

        return $logs;
    }

    /**
     * @param array<string, mixed> $log
     */
    private function describe(array $log): string
    {
        if (($log['type'] ?? '') === 'purge_everything') {
            return $this->translationService->translate('module.log.allPages');
        }

        $pageIds = $log['page_ids'] ?? [];
        $urls = $log['urls'] ?? [];

        if ($pageIds === [] && $urls === []) {
            return '–';
        }

        $parts = [];
        foreach ($pageIds as $pageId) {
            $page = $this->getPageRecord((int)$pageId);
            $parts[] = $page !== null ? $page['title'] . ' [' . $page['uid'] . ']' : '[' . $pageId . ']';
        }

        $paths = [];
        foreach ($urls as $url) {
            $path = parse_url((string)$url, PHP_URL_PATH);
            if (is_string($path)) {
                $paths[] = $path;
            }
        }

        $display = implode(', ', $parts);
        if ($paths !== []) {
            $display .= ' ' . implode(', ', $paths);
        }

        return $display;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function getPageRecord(int $pageId): ?array
    {
        return BackendUtility::getRecord('pages', $pageId, 'uid,title') ?: null;
    }
}
