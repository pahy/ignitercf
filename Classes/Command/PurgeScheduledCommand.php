<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Command;

use Pahy\Ignitercf\Service\CacheClearService;
use Pahy\Ignitercf\Service\ConfigurationService;
use Pahy\Ignitercf\Service\PurgeQueue;
use Pahy\Ignitercf\Service\ScheduledVisibilityService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Registry;

/**
 * Purges pages whose start or end time was reached since the last run
 *
 * Run it from the Scheduler (e.g. every 5 minutes). Scheduled publishing and unpublishing is not a
 * save in the backend, so no hook can react to it.
 */
#[AsCommand(
    name: 'ignitercf:purge:scheduled',
    description: 'Purge Cloudflare cache for pages whose start/end time was reached since the last run'
)]
final class PurgeScheduledCommand extends Command
{
    private const REGISTRY_NAMESPACE = 'tx_ignitercf';
    private const REGISTRY_KEY = 'lastScheduledPurge';

    public function __construct(
        private readonly ScheduledVisibilityService $scheduledVisibilityService,
        private readonly CacheClearService $cacheClearService,
        private readonly ConfigurationService $configurationService,
        private readonly Registry $registry
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp(
                'Finds pages and content elements whose start or end time lies between the end of the previous run '
                . 'and now, and purges their pages. Run it regularly from the Scheduler.'
            )
            ->addOption(
                'since',
                null,
                InputOption::VALUE_REQUIRED,
                'Start of the window instead of the previous run (anything strtotime understands, e.g. "-1 day")'
            )
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list the pages, do not purge');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->configurationService->isEnabled()) {
            $io->warning(
                $this->configurationService->isBlockedByDevelopmentContext()
                    ? 'Purging is disabled in the Development context (allowInDevelopment).'
                    : 'IgniterCF is globally disabled.'
            );
            return Command::SUCCESS;
        }

        $now = time();
        $lastRun = $this->registry->get(self::REGISTRY_NAMESPACE, self::REGISTRY_KEY);

        try {
            $since = ScheduledVisibilityService::resolveWindowStart(
                is_numeric($lastRun) ? (int)$lastRun : null,
                $input->getOption('since'),
                $now
            );
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $pageIds = $this->scheduledVisibilityService->findPageIds($since, $now);
        $io->text(sprintf(
            'Window: %s to %s, %d page(s) affected.',
            date('Y-m-d H:i:s', $since),
            date('Y-m-d H:i:s', $now),
            count($pageIds)
        ));

        if ($pageIds === []) {
            $this->rememberRun($input, $now);
            return Command::SUCCESS;
        }

        if ($input->getOption('dry-run')) {
            $io->listing(array_map(static fn(int $id): string => 'Page ' . $id, $pageIds));
            return Command::SUCCESS;
        }

        $queue = new PurgeQueue();
        foreach ($pageIds as $pageId) {
            $queue->addPage($pageId);
        }

        $result = $this->cacheClearService->purgeQueue($queue);

        if ($result->hasErrors()) {
            // The window is not advanced, so the next run retries these pages
            $io->error('Purge failed: ' . implode('; ', $result->errors));
            return Command::FAILURE;
        }

        $this->rememberRun($input, $now);
        $io->success(sprintf('%d URL(s) purged.', $result->urlCount));

        return Command::SUCCESS;
    }

    /**
     * Advance the window, unless an explicit --since was used for a one-off run
     */
    private function rememberRun(InputInterface $input, int $now): void
    {
        if ($input->getOption('since') === null) {
            $this->registry->set(self::REGISTRY_NAMESPACE, self::REGISTRY_KEY, $now);
        }
    }
}
