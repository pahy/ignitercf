<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Service;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;

/**
 * Finds pages whose output changes by itself because a start or end time was reached
 *
 * Scheduled publishing/unpublishing is not a save, so the DataHandler hooks never see it and
 * Cloudflare would keep serving the old version until its TTL expires.
 */
class ScheduledVisibilityService
{
    /** If no earlier run is known, look back this far */
    public const DEFAULT_LOOKBACK = '-1 hour';

    public function __construct(
        private readonly ConnectionPool $connectionPool
    ) {}

    /**
     * Pages with a start or end time in the window (since, until]
     *
     * @return list<int> Page UIDs (default language; translations are mapped to their original)
     */
    public function findPageIds(int $since, int $until): array
    {
        $pageIds = [];

        $queryBuilder = $this->createQueryBuilder('pages');
        $rows = $queryBuilder
            ->select('uid', 'l10n_parent', 'sys_language_uid')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->eq('hidden', 0),
                $this->windowExpression($queryBuilder, $since, $until)
            )
            ->executeQuery()
            ->fetchAllAssociative();

        foreach ($rows as $row) {
            $isTranslation = (int)$row['sys_language_uid'] > 0 && (int)$row['l10n_parent'] > 0;
            $pageIds[] = $isTranslation ? (int)$row['l10n_parent'] : (int)$row['uid'];
        }

        $queryBuilder = $this->createQueryBuilder('tt_content');
        $rows = $queryBuilder
            ->select('pid')
            ->from('tt_content')
            ->where(
                $queryBuilder->expr()->eq('hidden', 0),
                $this->windowExpression($queryBuilder, $since, $until)
            )
            ->executeQuery()
            ->fetchAllAssociative();

        foreach ($rows as $row) {
            $pageIds[] = (int)$row['pid'];
        }

        return array_values(array_unique(array_filter($pageIds)));
    }

    /**
     * Start of the window: explicit option, else the end of the previous run, else a default lookback
     *
     * @param int|null $lastRun End of the previous run (timestamp), if known
     * @param string|null $option Value of --since (anything strtotime understands)
     * @throws \InvalidArgumentException If the option cannot be parsed
     */
    public static function resolveWindowStart(?int $lastRun, ?string $option, int $now): int
    {
        if ($option !== null && $option !== '') {
            $timestamp = strtotime($option, $now);
            if ($timestamp === false) {
                throw new \InvalidArgumentException(sprintf('Cannot parse --since value "%s"', $option));
            }

            return $timestamp;
        }

        if ($lastRun !== null && $lastRun > 0 && $lastRun <= $now) {
            return $lastRun;
        }

        return strtotime(self::DEFAULT_LOOKBACK, $now) ?: $now - 3600;
    }

    private function createQueryBuilder(string $table): QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll()->add(new DeletedRestriction());

        return $queryBuilder;
    }

    private function windowExpression(QueryBuilder $queryBuilder, int $since, int $until): string
    {
        $expr = $queryBuilder->expr();
        $between = static fn(string $field) => $expr->and(
            $expr->gt($field, $queryBuilder->createNamedParameter($since, Connection::PARAM_INT)),
            $expr->lte($field, $queryBuilder->createNamedParameter($until, Connection::PARAM_INT))
        );

        return (string)$expr->or($between('starttime'), $between('endtime'));
    }
}
