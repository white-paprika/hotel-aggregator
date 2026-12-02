<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Infrastructure;

use App\IngestionFeature\Infrastructure\Compression\ZstdCompressor;
use PHPUnit\Framework\TestCase;

final class ZstdCompressorTest extends TestCase
{
    public function test_round_trips_small_and_large_bodies(): void
    {
        $compressor = new ZstdCompressor();

        foreach ([
            'hello',
            str_repeat('x', 1_000_000), // 1 MiB of near-incompressible data
        ] as $body) {
            $blob = $compressor->compress($body);
            self::assertNotSame($body, $blob);
            self::assertSame($body, $compressor->decompress($blob));
        }
    }

    public function test_compresses_repetitive_content_well(): void
    {
        $compressor = new ZstdCompressor();

        $body = str_repeat('deterministic media block ', 50_000); // ~1.2 MiB, highly repetitive
        $blob = $compressor->compress($body);

        self::assertLessThan(strlen($body) / 100, strlen($blob), 'repetitive content must compress dramatically');
        self::assertSame($body, $compressor->decompress($blob));
    }
}
