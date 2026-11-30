<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine;

/**
 * Guards the one place raw SQL cannot be parameterized: identifiers.
 *
 * Values must always be bound as parameters (never interpolated), but
 * table/column names have no binding mechanism — they are interpolated into
 * the statement text and therefore must provably come from a closed internal
 * set. This class makes that invariant executable instead of a matter of
 * discipline: every identifier render path must pass through it, and any
 * name that is not a plain snake_case identifier fails loudly at build time.
 */
final class SqlIdentifier
{
    private const PATTERN = '/^[a-z_][a-z0-9_]*$/';

    private function __construct()
    {
    }

    /**
     * @param array<mixed> $columns — declared mixed deliberately: the guard exists
     *                              precisely because a caller might pass anything
     *
     * @throws \LogicException when any column is not a plain SQL identifier
     */
    public static function assertList(array $columns): void
    {
        foreach ($columns as $column) {
            if (!is_string($column) || preg_match(self::PATTERN, $column) !== 1) {
                $offender = is_scalar($column) ? (string) $column : get_debug_type($column);

                throw new \LogicException(sprintf(
                    'Refusing to interpolate "%s" into SQL: identifiers must match %s.',
                    $offender,
                    self::PATTERN,
                ));
            }
        }
    }

    /**
     * Renders `name, city, ...` — validates first so the check and the render
     * can never diverge.
     *
     * @param list<string> $columns
     */
    public static function columnList(array $columns): string
    {
        self::assertList($columns);

        return implode(', ', $columns);
    }
}
