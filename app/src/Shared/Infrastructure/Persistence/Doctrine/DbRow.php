<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine;

/**
 * Narrowed readers for DBAL result rows.
 *
 * Raw SQL results arrive as `array<string, mixed>` and every value must be
 * narrowed before use. The same five-line guards were sprouting in every
 * repository, so the narrowing lives here once: each reader returns the
 * narrowed value or throws with the table, column and actual type — a shape
 * mismatch is an actionable error, not a generic one.
 *
 * Integer columns accept int or numeric string: pdo_pgsql returns int8 as an
 * int on 64-bit builds and as a numeric string otherwise.
 */
final class DbRow
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function string(array $row, string $column, string $table): string
    {
        $value = $row[$column] ?? null;

        if (!is_string($value)) {
            throw new \LogicException(sprintf('%s.%s is not a string (%s).', $table, $column, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function bool(array $row, string $column, string $table): bool
    {
        $value = $row[$column] ?? null;

        if (!is_bool($value)) {
            throw new \LogicException(sprintf('%s.%s is not a boolean (%s).', $table, $column, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function int(array $row, string $column, string $table): int
    {
        return self::toInt($row[$column] ?? null, $table . '.' . $column)
            ?? throw new \LogicException(sprintf('%s.%s is not an integer (null).', $table, $column));
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function intOrNull(array $row, string $column, string $table): ?int
    {
        return self::toInt($row[$column] ?? null, $table . '.' . $column);
    }

    /**
     * jsonb column as a JSON object, or null. pdo_pgsql returns jsonb as a
     * string; a non-object value (JSON array or scalar) or a raw value of an
     * unexpected type is a shape bug — loud, with table, column and type.
     * An empty JSON object `{}` decodes to an empty array and passes.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    public static function jsonObjectOrNull(array $row, string $column, string $table): ?array
    {
        $value = $row[$column] ?? null;

        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            try {
                $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new \LogicException(sprintf('%s.%s is not a JSON object (%s).', $table, $column, get_debug_type($value)));
            }

            if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
                throw new \LogicException(sprintf('%s.%s is not a JSON object (%s).', $table, $column, get_debug_type($value)));
            }

            return $decoded;
        }

        if (is_array($value)) {
            if (array_is_list($value) && $value !== []) {
                throw new \LogicException(sprintf('%s.%s is not a JSON object (%s).', $table, $column, get_debug_type($value)));
            }

            foreach ($value as $key => $_) {
                if (!is_string($key)) {
                    throw new \LogicException(sprintf('%s.%s has a non-string key (%s).', $table, $column, get_debug_type($key)));
                }
            }

            return $value;
        }

        throw new \LogicException(sprintf('%s.%s is not a JSON object (%s).', $table, $column, get_debug_type($value)));
    }

    /**
     * The scalar sibling for `fetchOne()` results (RETURNING values).
     */
    public static function scalarToInt(mixed $value, string $what): int
    {
        return self::toInt($value, $what)
            ?? throw new \LogicException(sprintf('%s is not an integer (null).', $what));
    }

    private static function toInt(mixed $value, string $what): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new \LogicException(sprintf('%s is not an integer (%s).', $what, get_debug_type($value)));
    }
}
