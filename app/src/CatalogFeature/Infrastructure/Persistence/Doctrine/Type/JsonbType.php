<?php

declare(strict_types=1);

namespace App\CatalogFeature\Infrastructure\Persistence\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\JsonType;

/**
 * JSONB column type (Doctrine ships only `json`; the canonical schema wants
 * JSONB for the raw snapshots and photo lists).
 */
final class JsonbType extends JsonType
{
    public const NAME = 'jsonb';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'JSONB';
    }

    public function requiresSQLCommentHint(AbstractPlatform $platform): bool
    {
        return true;
    }
}
