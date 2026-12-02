<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Service;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Service for logging Cloudflare API calls to a dedicated log file
 *
 * Log file: var/log/typo3_ignitercf_cloudflare.log
 * Format: JSON per line (JSONL) for easy parsing
 */
class CloudflareLogService implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private const LOG_FILE_NAME = 'typo3_ignitercf_cloudflare.log';

    public function __construct(
        private readonly ConfigurationService $configurationService
    ) {}

    /**
     * Log a successful purge request
     *
     * @param string $type Type of purge (purge_urls, purge_everything)
     * @param string $zoneId Cloudflare zone ID
     * @param string $siteIdentifier TYPO3 site identifier
     * @param array<string> $urls Purged URLs (empty for purge_everything)
     * @param float $responseTimeMs Response time in milliseconds
     * @param array<int> $pageIds Page UIDs that were purged (empty for purge_everything)
     */
    public function logSuccess(
        string $type,
        string $zoneId,
        string $siteIdentifier,
        array $urls,
        float $responseTimeMs,
        array $pageIds = []
    ): void {
        if (!$this->configurationService->shouldLogAllCalls()) {
            return;
        }

        $this->writeLogEntry([
            'timestamp' => $this->getTimestamp(),
            'type' => $type,
            'zone_id' => $zoneId,
            'site' => $siteIdentifier,
            'urls' => $urls,
            'urls_count' => count($urls),
            'page_ids' => array_values(array_unique($pageIds)),
            'success' => true,
            'response_time_ms' => round($responseTimeMs, 2),
        ]);
    }

    /**
     * Log a failed purge request
     *
     * @param string $type Type of purge (purge_urls, purge_everything)
     * @param string $zoneId Cloudflare zone ID
     * @param string $siteIdentifier TYPO3 site identifier
     * @param array<string> $urls Attempted URLs (empty for purge_everything)
     * @param string $errorMessage Error message
     * @param float $responseTimeMs Response time in milliseconds
     * @param array<int> $pageIds Page UIDs that were attempted (empty for purge_everything)
     */
    public function logError(
        string $type,
        string $zoneId,
        string $siteIdentifier,
        array $urls,
        string $errorMessage,
        float $responseTimeMs,
        array $pageIds = []
    ): void {
        if (!$this->configurationService->shouldLogErrors()) {
            return;
        }

        $this->writeLogEntry([
            'timestamp' => $this->getTimestamp(),
            'type' => $type,
            'zone_id' => $zoneId,
            'site' => $siteIdentifier,
            'urls' => $urls,
            'urls_count' => count($urls),
            'page_ids' => array_values(array_unique($pageIds)),
            'success' => false,
            'error' => $errorMessage,
            'response_time_ms' => round($responseTimeMs, 2),
        ]);
    }

    /**
     * Get recent log entries
     *
     * Streams the file and keeps only the last $limit valid entries in memory.
     *
     * @param int $limit Maximum number of entries to return
     * @return array<int, array<string, mixed>> Log entries (newest first)
     */
    public function getRecentEntries(int $limit = 20): array
    {
        if ($limit <= 0) {
            return [];
        }

        $recent = [];
        foreach ($this->readEntries() as $entry) {
            $recent[] = $entry;
            if (count($recent) > $limit) {
                array_shift($recent);
            }
        }

        return array_reverse($recent);
    }

    /**
     * Delete log entries older than the specified number of days
     *
     * Rewrites the file while holding an exclusive lock, so concurrent appends (which also lock)
     * are neither lost nor interleaved. Malformed lines are kept.
     *
     * @param int $retentionDays Days to keep (0 = keep all)
     * @return int Number of entries deleted
     */
    public function purgeOldEntries(int $retentionDays): int
    {
        if ($retentionDays <= 0) {
            return 0;
        }

        $logFile = $this->getLogFilePath();
        if (!file_exists($logFile)) {
            return 0;
        }

        $cutoff = (new \DateTimeImmutable("-{$retentionDays} days"))->getTimestamp();

        $handle = fopen($logFile, 'c+');
        if ($handle === false) {
            $this->logger?->error('IgniterCF: Could not open log file for cleanup', ['path' => $logFile]);
            return 0;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                $this->logger?->error('IgniterCF: Could not lock log file for cleanup', ['path' => $logFile]);
                return 0;
            }

            $kept = fopen('php://temp', 'w+');
            if ($kept === false) {
                return 0;
            }

            $deleted = 0;
            while (($line = fgets($handle)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    continue;
                }

                $entry = json_decode($line, true);
                $time = is_array($entry) && isset($entry['timestamp']) ? strtotime((string)$entry['timestamp']) : false;

                if ($time !== false && $time < $cutoff) {
                    $deleted++;
                    continue;
                }
                fwrite($kept, $line . "\n");
            }

            if ($deleted > 0) {
                rewind($kept);
                ftruncate($handle, 0);
                rewind($handle);
                stream_copy_to_stream($kept, $handle);
                fflush($handle);
            }
            fclose($kept);
            flock($handle, LOCK_UN);

            return $deleted;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Get statistics for a time period
     *
     * @param int $days Number of days to look back
     * @return array{total: int, success: int, errors: int}
     */
    public function getStatistics(int $days = 7): array
    {
        $cutoff = (new \DateTimeImmutable("-{$days} days"))->getTimestamp();
        $stats = ['total' => 0, 'success' => 0, 'errors' => 0];

        foreach ($this->readEntries() as $entry) {
            $time = isset($entry['timestamp']) ? strtotime((string)$entry['timestamp']) : false;
            if ($time === false || $time < $cutoff) {
                continue;
            }

            $stats['total']++;
            if ($entry['success'] ?? false) {
                $stats['success']++;
            } else {
                $stats['errors']++;
            }
        }

        return $stats;
    }

    /**
     * Stream all valid JSON entries of the log file (oldest first) without loading it into memory
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function readEntries(): \Generator
    {
        $logFile = $this->getLogFilePath();
        if (!is_file($logFile)) {
            return;
        }

        $handle = fopen($logFile, 'r');
        if ($handle === false) {
            $this->logger?->error('IgniterCF: Could not open log file', ['path' => $logFile]);
            return;
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $entry = json_decode(trim($line), true);
                if (is_array($entry)) {
                    yield $entry;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Get the log file path
     */
    public function getLogFilePath(): string
    {
        return Environment::getVarPath() . '/log/' . self::LOG_FILE_NAME;
    }

    /**
     * Write a log entry to the file
     *
     * @param array<string, mixed> $entry Log entry data
     */
    private function writeLogEntry(array $entry): void
    {
        $logFile = $this->getLogFilePath();
        $logDir = dirname($logFile);

        // Ensure log directory exists
        if (!is_dir($logDir)) {
            try {
                mkdir($logDir, 0775, true);
            } catch (\Exception $e) {
                $this->logger?->error('IgniterCF: Failed to create log directory', [
                    'path' => $logDir,
                    'error' => $e->getMessage(),
                ]);
                return;
            }
        }

        $json = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            return;
        }

        try {
            file_put_contents($logFile, $json . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Exception $e) {
            $this->logger?->error('IgniterCF: Failed to write log file', [
                'path' => $logFile,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Get current timestamp in ISO 8601 format
     */
    private function getTimestamp(): string
    {
        return (new \DateTimeImmutable())->format('c');
    }
}
