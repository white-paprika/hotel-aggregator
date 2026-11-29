<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine;

/**
 * The rendered multi-VALUES part of a batch insert: the VALUES clause plus
 * the bound parameters and DBAL types derived from the column list.
 */
final class BatchInsertValues
{
    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $types
     */
    public function __construct(
        public readonly string $sql,
        public readonly array $params,
        public readonly array $types,
    ) {
    }
}
