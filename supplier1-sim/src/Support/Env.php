<?php

declare(strict_types=1);

namespace Supplier1Sim\Support;

final class Env
{
    public static function string(string $name, ?string $default = null): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        if ($value === false || $value === null || $value === '') {
            return $default;
        }

        return (string) $value;
    }
}
