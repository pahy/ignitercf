<?php

declare(strict_types=1);

namespace Pahy\Ignitercf\Command;

use Pahy\Ignitercf\Service\CacheClearService;
use Pahy\Ignitercf\Service\ConfigurationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * CLI command to purge all Cloudflare zones
 *
 * Registered via:
 * - PHP Attribute #[AsCommand] for Symfony 6.1+ / TYPO3 v13+
 * - Services.yaml for TYPO3 v12
 */
#[AsCommand(
    name: 'ignitercf:purge:all',
    description: 'Purge Cloudflare cache for all configured zones'
)]
final class PurgeAllCommand extends Command
{
    public function __construct(
        private readonly CacheClearService $cacheClearService,
        private readonly ConfigurationService $configurationService
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Purge Cloudflare cache for all configured zones')
            ->setHelp('Purges the entire Cloudflare cache for all sites with valid configuration.')
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Show what would be purged without actually purging'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool)$input->getOption('dry-run');

        if (($disabledReason = $this->configurationService->getDisabledReason()) !== null) {
            $io->error($disabledReason);
            return Command::FAILURE;
        }

        $io->title('IgniterCF - Purge All Zones');

        if ($dryRun) {
            $io->note('Dry-run mode - no actual purging');
        }

        try {
            if ($dryRun) {
                $io->success('Would purge all configured Cloudflare zones.');
            } else {
                $result = $this->cacheClearService->clearAllZones();

                if ($result->hasErrors()) {
                    $io->error('Purge failed: ' . implode('; ', $result->errors));
                    return Command::FAILURE;
                }

                if ($result->isEmpty()) {
                    $io->warning('Nothing purged: no site has a complete Cloudflare configuration.');
                    return Command::FAILURE;
                }

                $io->success('All Cloudflare zones purged.');
            }

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error('Purge failed: ' . $e->getMessage());
            return Command::FAILURE;
        }
    }
}
