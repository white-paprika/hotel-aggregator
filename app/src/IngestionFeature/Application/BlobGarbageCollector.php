<?php

declare(strict_types=1);

namespace App\IngestionFeature\Application;

use App\IngestionFeature\Domain\Repository\BlobObject;
use App\IngestionFeature\Domain\Repository\BlobStoreInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Sweeps orphaned tiered blobs: objects no link row references, older than
 * the grace period (orphans come from crashed writes — the write-ahead design
 * converts dangling references into orphans; GC removes the orphans).
 */
final class BlobGarbageCollector
{
    public function __construct(
        private readonly BlobStoreInterface $blobStore,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return GcReport
     */
    public function collect(int $graceDays, bool $dryRun): GcReport
    {
        $cutoff = $this->clock->now()->getTimestamp() - $graceDays * 86_400;
        $referenced = $this->referencedKeys();

        $report = new GcReport();

        foreach ($this->blobStore->list() as $object) {
            $report->scanned++;

            if (isset($referenced[$object->objectKey])) {
                $report->kept++;
                continue;
            }

            $age = $object->lastModified?->getTimestamp() ?? 0;
            if ($age > $cutoff) {
                $report->kept++;
                $report->withinGrace[] = $object;
                continue;
            }

            if (!$dryRun) {
                $this->blobStore->delete($object->objectKey);
            }

            $report->deleted++;
            $report->deletions[] = $object;
        }

        return $report;
    }

    /**
     * All object keys referenced by tiered link rows, as a set.
     *
     * @return array<string, true>
     */
    private function referencedKeys(): array
    {
        $rows = $this->entityManager->getConnection()->executeQuery(
            "SELECT DISTINCT raw_payload_ref->>'object_key' AS object_key
             FROM supplier_hotel_links
             WHERE raw_payload_ref IS NOT NULL",
        )->fetchFirstColumn();

        $keys = [];
        foreach ($rows as $key) {
            if (is_string($key) && $key !== '') {
                $keys[$key] = true;
            }
        }

        return $keys;
    }
}
