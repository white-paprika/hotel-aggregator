<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Domain;

use App\CatalogFeature\Domain\Interactor\CatalogHealthInteractor;
use PHPUnit\Framework\TestCase;

final class CatalogHealthInteractorTest extends TestCase
{
    public function testReturnsTrueWhenStoreIsReachable(): void
    {
        $interactor = new CatalogHealthInteractor(new InMemoryHotelRepository(pingResult: true));

        self::assertTrue($interactor->check());
    }

    public function testReturnsFalseWhenStoreIsUnreachable(): void
    {
        $interactor = new CatalogHealthInteractor(new InMemoryHotelRepository(pingResult: false));

        self::assertFalse($interactor->check());
    }
}
