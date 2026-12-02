<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\Repository;

/**
 * Pointer to a tiered raw snapshot: the blob in the object store plus its
 * integrity metadata. `sha256` hashes the UNCOMPRESSED content; `object_key`
 * already encodes the compression (`{sha256}.zst` when compressed), so the
 * pointer is unambiguous without re-deriving it.
 */
final class RawPayloadRef
{
    public function __construct(
        public readonly string $objectKey,
        public readonly int $sizeBytes,
        public readonly string $sha256,
        public readonly bool $compressed,
    ) {
    }

    /**
     * @param array<mixed, mixed> $json
     */
    public static function fromArray(array $json): self
    {
        $objectKey = $json['object_key'] ?? null;
        $sizeBytes = $json['size_bytes'] ?? null;
        $sha256 = $json['sha256'] ?? null;
        $compressed = $json['compressed'] ?? null;

        if (!is_string($objectKey) || !is_int($sizeBytes) || !is_string($sha256) || !is_bool($compressed)) {
            throw new \InvalidArgumentException('Malformed raw_payload_ref');
        }

        return new self($objectKey, $sizeBytes, $sha256, $compressed);
    }

    /**
     * @return array{object_key: string, size_bytes: int, sha256: string, compressed: bool}
     */
    public function toArray(): array
    {
        return [
            'object_key' => $this->objectKey,
            'size_bytes' => $this->sizeBytes,
            'sha256' => $this->sha256,
            'compressed' => $this->compressed,
        ];
    }
}
