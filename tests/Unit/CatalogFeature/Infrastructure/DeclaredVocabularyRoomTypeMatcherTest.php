<?php

declare(strict_types=1);

namespace App\Tests\Unit\CatalogFeature\Infrastructure;

use App\CatalogFeature\Domain\Exception\UnknownRoomTypeException;
use App\CatalogFeature\Domain\Repository\SupplierRoomTypeLinkRepositoryInterface;
use App\CatalogFeature\Infrastructure\Matcher\DeclaredVocabularyRoomTypeMatcher;
use PHPUnit\Framework\TestCase;

final class DeclaredVocabularyRoomTypeMatcherTest extends TestCase
{
    public function testResolvesDeclaredVocabulary(): void
    {
        $links = new class implements SupplierRoomTypeLinkRepositoryInterface {
            private const VOCAB = [
                's1' => ['Standard Double' => 1, 'Superior Twin' => 2],
                's2' => ['Standard Twin' => 1],
            ];

            public function find(string $supplierCode, string $roomTypeName): ?int
            {
                return self::VOCAB[$supplierCode][$roomTypeName] ?? null;
            }
        };

        $matcher = new DeclaredVocabularyRoomTypeMatcher($links);

        self::assertSame(1, $matcher->match('s1', 'Standard Double'));
        self::assertSame(2, $matcher->match('s1', 'Superior Twin'));
    }

    public function testThrowsForUndeclaredRoomType(): void
    {
        $links = new class implements SupplierRoomTypeLinkRepositoryInterface {
            public function find(string $supplierCode, string $roomTypeName): ?int
            {
                return null;
            }
        };

        $matcher = new DeclaredVocabularyRoomTypeMatcher($links);

        $this->expectException(UnknownRoomTypeException::class);

        $matcher->match('s1', 'Presidential Penthouse');
    }
}
