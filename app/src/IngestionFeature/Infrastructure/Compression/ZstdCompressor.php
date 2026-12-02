<?php

declare(strict_types=1);

namespace App\IngestionFeature\Infrastructure\Compression;

use App\IngestionFeature\Domain\Repository\CompressorInterface;

/**
 * zstd via ext-zstd (installed in the image: jsonb/TOAST compresses poorly
 * and multi-MiB values belong out of Postgres entirely, so blobs get real
 * compression). Default level 3 — the media fixtures are near-incompressible
 * (deterministic pseudo-random text), so higher levels cost CPU for nothing.
 */
final class ZstdCompressor implements CompressorInterface
{
    public function compress(string $body): string
    {
        $blob = zstd_compress($body, 3);

        if ($blob === false) {
            throw new \RuntimeException('zstd_compress failed');
        }

        return $blob;
    }

    public function decompress(string $blob): string
    {
        $body = zstd_uncompress($blob);

        if ($body === false) {
            throw new \RuntimeException('zstd_uncompress failed');
        }

        return $body;
    }
}
