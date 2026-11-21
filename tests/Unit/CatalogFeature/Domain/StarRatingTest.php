<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Domain;

use App\CatalogFeature\Domain\ValueObject\StarRating;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class StarRatingTest extends TestCase
{
    public function testRejectsRatingAboveFive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new StarRating(6);
    }

    public function testRejectsRatingBelowOne(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new StarRating(0);
    }
}
