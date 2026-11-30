<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\ValueObject;

/**
 * Immutable city name as typed by the supplier, before canonicalization.
 * Bounded by the canonical_hotels.city column (VARCHAR 255).
 */
final class City
{
    public function __construct(private readonly string $value)
    {
        if (trim($value) === '') {
            throw new \InvalidArgumentException('City must not be empty.');
        }

        if (mb_strlen($value) > 255) {
            throw new \InvalidArgumentException(sprintf('City "%s" exceeds 255 characters.', $value));
        }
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
