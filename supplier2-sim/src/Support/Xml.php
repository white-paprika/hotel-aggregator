<?php

declare(strict_types=1);

namespace Supplier2Sim\Support;

final class Xml
{
    public static function escape(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    public static function declaration(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    }
}
