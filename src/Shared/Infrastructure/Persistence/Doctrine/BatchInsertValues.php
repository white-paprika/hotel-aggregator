<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine;

/**
 * The rendered multi-VALUES part of a batch insert: the VALUES clause plus
 * the bound parameters and DBAL types derived from the column list.
 *
 * For two rows over columns ['a', 'b'] the record looks like:
 *
 *   sql    = "(:a_0, :b_0), (:a_1, :b_1)"
 *   params = ['a_0' => 'v1', 'b_0' => 'v2', 'a_1' => 'v3', 'b_1' => 'v4']
 *   types  = ['a_0' => Types::GUID, 'a_1' => Types::GUID]  // only declared columns
 *
 * Usage: sprintf('INSERT INTO t (%s) VALUES %s', implode(', ', $builder->columns()), $values->sql),
 * then pass $values->params / $values->types to executeStatement().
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
