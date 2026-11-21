<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\ValueObject;

/**
 * Immutable city name as typed by the supplier, before canonicalization.
 */
final class City
{
    public function __construct(private readonly string $value)
    {
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
