<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application\Command;

use App\IngestionFeature\Application\OutboxPurge;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Outbox retention: deletes published rows older than the window. Run on a
 * schedule (cron); --dry-run reports without deleting.
 */
#[AsCommand(
    name: 'ingestion:outbox-purge',
    description: 'Delete published outbox rows older than the retention window.',
)]
final class OutboxPurgeCommand extends Command
{
    public function __construct(
        private readonly OutboxPurge $purge,
        private readonly LoggerInterface $integrationLogger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('older-than-days', null, InputOption::VALUE_REQUIRED, 'Retention window in days (default: 7)', 7)
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Rows deleted per auto-committed batch (default: 5000)', 5000)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report the count without deleting');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $daysRaw = $input->getOption('older-than-days');
        if (!is_int($daysRaw) && !(is_string($daysRaw) && preg_match('/^\d+$/', $daysRaw) === 1)) {
            throw new \InvalidArgumentException('older-than-days must be a positive integer');
        }
        $days = (int) $daysRaw;
        if ($days < 1) {
            throw new \InvalidArgumentException('older-than-days must be >= 1');
        }

        $batchRaw = $input->getOption('batch-size');
        if (!is_int($batchRaw) && !(is_string($batchRaw) && preg_match('/^\d+$/', $batchRaw) === 1)) {
            throw new \InvalidArgumentException('batch-size must be a positive integer');
        }
        $batchSize = (int) $batchRaw;
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('batch-size must be >= 1');
        }

        $dryRun = (bool) $input->getOption('dry-run');

        $count = $this->purge->purge($days, $dryRun, $batchSize);

        $this->integrationLogger->info('Outbox retention sweep', [
            'outcome' => $dryRun ? 'outbox_purge_dry_run' : 'outbox_purged',
            'older_than_days' => $days,
            'rows' => $count,
        ]);

        $output->writeln(sprintf(
            '<info>%s %d published row(s) older than %d day(s)</info>',
            $dryRun ? 'would delete' : 'deleted',
            $count,
            $days,
        ));

        return self::SUCCESS;
    }
}
