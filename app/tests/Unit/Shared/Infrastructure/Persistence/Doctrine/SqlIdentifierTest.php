<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Persistence\Doctrine;

use App\Shared\Infrastructure\Persistence\Doctrine\SqlIdentifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SqlIdentifierTest extends TestCase
{
    /**
     * @param list<string> $columns
     */
    #[DataProvider('validIdentifiers')]
    public function testAcceptsPlainSnakeCaseIdentifiers(array $columns): void
    {
        SqlIdentifier::assertList($columns);

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function validIdentifiers(): iterable
    {
        yield 'single' => [['name']];
        yield 'several' => [['name', 'city', 'star_rating']];
        yield 'leading underscore' => [['_internal']];
        yield 'digits inside' => [['created_at2']];
        yield 'empty list' => [[]];
    }

    #[DataProvider('invalidIdentifiers')]
    public function testRejectsAnythingThatIsNotAPlainIdentifier(string $offender): void
    {
        $this->expectException(\LogicException::class);

        SqlIdentifier::assertList(['name', $offender]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIdentifiers(): iterable
    {
        yield 'sql injection' => ["name; DROP TABLE canonical_hotels; --"];
        yield 'statement break' => ["id) VALUES (1) --"];
        yield 'quoted' => ['"name"'];
        yield 'leading digit' => ['1col'];
        yield 'percent' => ['name%'];
        yield 'whitespace' => ["name city"];
        yield 'uppercase' => ['Name'];
        yield 'dash' => ['check-in'];
        yield 'empty string' => [''];
    }

    public function testColumnListRendersOnlyAfterValidation(): void
    {
        self::assertSame('name, city, star_rating', SqlIdentifier::columnList(['name', 'city', 'star_rating']));

        $this->expectException(\LogicException::class);
        SqlIdentifier::columnList(['name', 'city) VALUES (1) --']);
    }
}
