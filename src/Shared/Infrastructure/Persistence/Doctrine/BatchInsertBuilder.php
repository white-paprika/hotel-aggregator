<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine;

/**
 * Multi-VALUES insert builder in the upsertLww spirit: the column list is the
 * single source of truth, and the VALUES tuples, the bound parameters and the
 * DBAL types all derive from it — column order can never drift between the
 * INSERT header and the placeholders. Row values are supplied per column, so
 * a missing column is a loud undefined-key error at build time.
 */
final class BatchInsertBuilder
{
    /** @var list<array<string, mixed>> */
    private array $rows = [];

    /**
     * @param list<string>           $columns column order — the single source of truth
     * @param array<string, mixed>   $types   column => DBAL type, only for columns that need one
     */
    public function __construct(
        private readonly array $columns,
        private readonly array $types = [],
    ) {
    }

    /**
     * @param array<string, mixed> $valuesByColumn must cover every column
     */
    public function addRow(array $valuesByColumn): void
    {
        $this->rows[] = $valuesByColumn;
    }

    public function isEmpty(): bool
    {
        return $this->rows === [];
    }

    /**
     * @return list<string>
     */
    public function columns(): array
    {
        return $this->columns;
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}
     *         [VALUES clause, bound params, DBAL types]
     */
    public function values(): array
    {
        $tuples = [];
        $params = [];
        $types = [];

        foreach ($this->rows as $i => $values) {
            $bindings = [];

            foreach ($this->columns as $column) {
                if (!array_key_exists($column, $values)) {
                    throw new \LogicException(sprintf('Batch row %d is missing column "%s".', $i, $column));
                }

                $key = $column . '_' . $i;
                $bindings[] = ':' . $key;
                $params[$key] = $values[$column];

                if (array_key_exists($column, $this->types)) {
                    $types[$key] = $this->types[$column];
                }
            }

            $tuples[] = '(' . implode(', ', $bindings) . ')';
        }

        return [implode(', ', $tuples), $params, $types];
    }
}
