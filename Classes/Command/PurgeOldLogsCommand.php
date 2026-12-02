<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Command;

use Pahy\Ignitercf\Service\CloudflareLogService;
use Pahy\Ignitercf\Service\ConfigurationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes Cloudflare log entries older than the configured retention period (setting logRetentionDays).
 */
#[AsCommand(
    name: 'ignitercf:logs:purge',
    description: 'Delete Cloudflare log entries older than the retention period'
)]
final class PurgeOldLogsCommand extends Command
{
    public function __construct(
        private readonly ConfigurationService $configurationService,
        private readonly CloudflareLogService $logService
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp('Removes log entries older than the "logRetentionDays" extension setting. 0 keeps all entries.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $retentionDays = $this->configurationService->getLogRetentionDays();

        if ($retentionDays <= 0) {
            $io->note('Log retention is set to indefinite (0 days) - nothing to delete.');
            return Command::SUCCESS;
        }

        $deleted = $this->logService->purgeOldEntries($retentionDays);
        $io->success(sprintf('Deleted %d log entries older than %d days.', $deleted, $retentionDays));

        return Command::SUCCESS;
    }
}
