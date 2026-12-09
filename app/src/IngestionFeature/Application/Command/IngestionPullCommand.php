<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application\Command;

use App\IngestionFeature\Application\IngestSupplier;
use App\IngestionFeature\Application\SupplierCatalogSources;
use App\IngestionFeature\Domain\Repository\SupplierPullCursorStoreInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Pull trigger: pull one supplier's catalog and enqueue normalized events.
 * One-shot by design; "every N minutes" is a scheduler around this command.
 */
#[AsCommand(
    name: 'ingestion:pull',
    description: 'Pull a supplier catalog and enqueue normalized hotel events.',
)]
final class IngestionPullCommand extends Command
{
    private const PULL_LOCK_TTL_SECONDS = 3600;

    public function __construct(
        private readonly SupplierCatalogSources $sources,
        private readonly IngestSupplier $ingestSupplier,
        private readonly LockFactory $lockFactory,
        private readonly SupplierPullCursorStoreInterface $cursorStore,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('supplier', InputArgument::REQUIRED, 'Supplier code: s1 | s2 | s3 | s4');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $supplierCode = $input->getArgument('supplier');

        if (!is_string($supplierCode) || $supplierCode === '') {
            throw new \InvalidArgumentException('Supplier code must be a non-empty string.');
        }

        $lock = $this->lockFactory->createLock('pull:' . $supplierCode, self::PULL_LOCK_TTL_SECONDS);
        if (!$lock->acquire()) {
            $output->writeln(sprintf('<error>A pull for %s is already running.</error>', $supplierCode));

            return self::FAILURE;
        }

        try {
            $source = $this->sources->get($supplierCode);
            $cursor = $this->cursorStore->get($supplierCode);
            $ingested = $this->ingestSupplier->ingest($supplierCode, $source, $cursor);

            $output->writeln(sprintf(
                '<info>Ingested %d hotels from %s.</info>',
                $ingested,
                $supplierCode,
            ));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln(sprintf('<error>Ingestion failure: %s</error>', $e->getMessage()));

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
