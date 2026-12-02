<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application\Command;

use App\IngestionFeature\Application\RawSnapshotReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Audit/troubleshooting access to one raw snapshot: prints the blob body
 * (tiered rows are fetched from minio and decompressed, with the sha256
 * verified against the pointer) or just the pointer metadata (--info).
 */
#[AsCommand(
    name: 'ingestion:raw-snapshot',
    description: 'Print the raw supplier snapshot for one hotel (fetching the tiered blob if any).',
)]
final class RawSnapshotCommand extends Command
{
    public function __construct(private readonly RawSnapshotReader $reader)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('supplier', InputArgument::REQUIRED, 'Supplier code: s1 | s2 | s3 | s4')
            ->addArgument('supplier_hotel_id', InputArgument::REQUIRED, 'The supplier-side hotel id')
            ->addOption('info', null, InputOption::VALUE_NONE, 'Print only the tier pointer (for tiered rows)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $supplier = $input->getArgument('supplier');
        $supplierHotelId = $input->getArgument('supplier_hotel_id');

        if (!is_string($supplier) || !is_string($supplierHotelId) || $supplierHotelId === '') {
            throw new \InvalidArgumentException('supplier and supplier_hotel_id are required');
        }

        $snapshot = $this->reader->read($supplier, $supplierHotelId);

        if ($input->getOption('info')) {
            if ($snapshot['ref'] === null) {
                $output->writeln('<info>Inline snapshot (raw_payload jsonb) — no blob pointer.</info>');

                return self::SUCCESS;
            }

            $output->writeln(json_encode($snapshot['ref']->toArray(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $output->write($snapshot['body']);
        if (!str_ends_with($snapshot['body'], "\n")) {
            $output->writeln('');
        }

        return self::SUCCESS;
    }
}
