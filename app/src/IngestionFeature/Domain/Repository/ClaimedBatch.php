<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Repository;

/**
 * The claim outcome: the rows taken, and how many of them were RECLAIMED
 * (their previous lease expired — a crash or a slow batch) rather than
 * claimed for the first time. The relay metrics use the distinction.
 */
final class ClaimedBatch
{
    /**
     * @param list<OutboxItem> $items
     */
    public function __construct(
        public readonly array $items,
        public readonly int $reclaimed,
    ) {
    }
}
