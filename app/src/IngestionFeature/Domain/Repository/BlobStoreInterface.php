<?php

declare(strict_types=1);

namespace App\IngestionFeature\Domain\Repository;

use App\IngestionFeature\Domain\Exception\BlobNotFoundException;

/**
 * Object-store port for tiered raw snapshots. The store is dumb: opaque bytes
 * in, opaque bytes out — compression and hashing are the caller's concern
 * (the pointer's `compressed` flag and `sha256` describe what is stored).
 *
 * Failure semantics match quarantine: a PUT/GET failure propagates. A missing
 * object surfaces as BlobNotFoundException so the read path can distinguish
 * "not there" from "store down".
 */
interface BlobStoreInterface
{
    public function put(string $objectKey, string $body): void;

    /**
     * @throws BlobNotFoundException
     */
    public function get(string $objectKey): string;

    /**
     * Lists every object in the bucket (all pages — used by GC, not hot).
     *
     * @return iterable<BlobObject>
     */
    public function list(): iterable;

    public function delete(string $objectKey): void;
}
