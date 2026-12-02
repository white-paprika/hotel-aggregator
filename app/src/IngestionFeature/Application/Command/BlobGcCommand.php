<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application\Command;

use App\IngestionFeature\Application\BlobGarbageCollector;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Blob GC: deletes objects in the blob bucket that no link row references
 * and that are older than the grace period (orphans from crashed writes —
 * the write-ahead design converts dangling references into orphans; this
 * command sweeps them). --dry-run lists without deleting.
 */
#[AsCommand(
    name: 'ingestion:blob-gc',
    description: 'Delete unreferenced tiered blobs older than the grace period.',
)]
final class BlobGcCommand extends Command
{
    public function __construct(
        private readonly BlobGarbageCollector $collector,
        private readonly LoggerInterface $integrationLogger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('grace-days', null, InputOption::VALUE_REQUIRED, 'Objects younger than this are kept (default: 7)', 7)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what would be deleted without deleting');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $graceRaw = $input->getOption('grace-days');
        if (!is_int($graceRaw) && !(is_string($graceRaw) && preg_match('/^\d+$/', $graceRaw) === 1)) {
            throw new \InvalidArgumentException('grace-days must be a non-negative integer');
        }
        $graceDays = (int) $graceRaw;
        if ($graceDays < 0) {
            throw new \InvalidArgumentException('grace-days must be >= 0');
        }

        $dryRun = (bool) $input->getOption('dry-run');

        $report = $this->collector->collect($graceDays, $dryRun);

        foreach ($report->withinGrace as $object) {
            $output->writeln(sprintf('<comment>orphan %s is within the %d-day grace — kept</comment>', $object->objectKey, $graceDays), OutputInterface::VERBOSITY_VERBOSE);
        }

        foreach ($report->deletions as $object) {
            $this->integrationLogger->info('Unreferenced blob removed by GC', [
                'object_key' => $object->objectKey,
                'outcome' => $dryRun ? 'blob_gc_dry_run' : 'blob_gc_deleted',
                'size_bytes' => $object->sizeBytes,
            ]);
            $output->writeln(sprintf('%s %s (%d bytes)', $dryRun ? '[dry-run] would delete' : 'deleted', $object->objectKey, $object->sizeBytes));
        }

        $output->writeln(sprintf(
            '<info>scanned %d, kept %d (referenced or in grace), %s %d</info>',
            $report->scanned,
            $report->kept,
            $dryRun ? 'would delete' : 'deleted',
            $report->deleted,
        ));

        return self::SUCCESS;
    }
}
