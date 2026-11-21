<?php

declare(strict_types=1);

namespace App\CatalogFeature\Domain\ValueObject;

use InvalidArgumentException;

/**
 * Immutable star rating, 1..5.
 */
final class StarRating
{
    public function __construct(private readonly int $value)
    {
        if ($value < 1 || $value > 5) {
            throw new InvalidArgumentException(sprintf('Star rating must be between 1 and 5, got %d.', $value));
        }
    }

    public function getValue(): int
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return (string) $this->value;
    }
}
