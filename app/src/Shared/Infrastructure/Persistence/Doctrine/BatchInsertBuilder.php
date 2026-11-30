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
     * @param array<string, string>  $types   column => DBAL type name, only for columns that need one
     *
     * @throws \LogicException when a column name is not a plain SQL identifier
     */
    public function __construct(
        private readonly array $columns,
        private readonly array $types = [],
    ) {
        SqlIdentifier::assertList($this->columns);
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
     * Renders the multi-VALUES part of the statement for all rows added so
     * far. Every artifact derives from the column list declared in the
     * constructor: the placeholders are `:column_N` (N = row index), the
     * params are keyed the same way, and only columns declared in $types
     * appear in the type map.
     *
     * For columns ['a', 'b'] with two rows the result is:
     *
     *   sql:    "(:a_0, :b_0), (:a_1, :b_1)"
     *   params: ['a_0' => ..., 'b_0' => ..., 'a_1' => ..., 'b_1' => ...]
     *   types:  only the keys whose column has a declared DBAL type
     *
     * @throws \LogicException when a row is missing one of the declared columns
     */
    public function values(): BatchInsertValues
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

        return new BatchInsertValues(implode(', ', $tuples), $params, $types);
    }
}
