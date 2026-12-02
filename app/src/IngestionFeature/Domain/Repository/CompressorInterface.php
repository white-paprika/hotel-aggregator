<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Repository;

/**
 * Compression port for tiered snapshots. Round-trip stable: decompress(
 * compress($body)) === $body. Kept behind a port so the algorithm (zstd
 * today) can be swapped or faked in tests.
 */
interface CompressorInterface
{
    public function compress(string $body): string;

    public function decompress(string $blob): string;
}
