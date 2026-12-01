<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Persistence\Doctrine;

use App\Shared\Infrastructure\Persistence\Doctrine\DbRow;
use PHPUnit\Framework\TestCase;

final class DbRowTest extends TestCase
{
    public function testStringReturnsTheNarrowedValue(): void
    {
        self::assertSame('auto', DbRow::string(['match_method' => 'auto'], 'match_method', 't'));
    }

    public function testStringThrowsWithTableColumnAndActualType(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('t.match_method is not a string (int).');

        DbRow::string(['match_method' => 7], 'match_method', 't');
    }

    public function testBoolReturnsTheNarrowedValue(): void
    {
        self::assertTrue(DbRow::bool(['is_locked' => true], 'is_locked', 't'));
        self::assertFalse(DbRow::bool(['is_locked' => false], 'is_locked', 't'));
    }

    public function testBoolThrowsOnAnIntFlag(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('t.is_locked is not a boolean (int).');

        DbRow::bool(['is_locked' => 0], 'is_locked', 't');
    }

    public function testIntAcceptsIntAndNumericString(): void
    {
        self::assertSame(42, DbRow::int(['id' => 42], 'id', 't'));
        self::assertSame(42, DbRow::int(['id' => '42'], 'id', 't'));
        self::assertSame(-7, DbRow::int(['id' => '-7'], 'id', 't'));
    }

    public function testIntThrowsOnNull(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('t.id is not an integer (null).');

        DbRow::int(['id' => null], 'id', 't');
    }

    public function testIntThrowsOnNonNumeric(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('t.id is not an integer (string).');

        DbRow::int(['id' => '12a'], 'id', 't');
    }

    public function testIntOrNullPassesNullThrough(): void
    {
        self::assertNull(DbRow::intOrNull(['canonical_hotel_id' => null], 'canonical_hotel_id', 't'));
        self::assertSame(9, DbRow::intOrNull(['canonical_hotel_id' => 9], 'canonical_hotel_id', 't'));
        self::assertSame(9, DbRow::intOrNull(['canonical_hotel_id' => '9'], 'canonical_hotel_id', 't'));
    }

    public function testIntOrNullThrowsOnNonNumeric(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('t.canonical_hotel_id is not an integer (float).');

        DbRow::intOrNull(['canonical_hotel_id' => 1.5], 'canonical_hotel_id', 't');
    }

    public function testScalarToIntHandlesFetchOneResults(): void
    {
        self::assertSame(123, DbRow::scalarToInt(123, 'RETURNING id'));
        self::assertSame(123, DbRow::scalarToInt('123', 'RETURNING id'));
    }

    public function testScalarToIntThrowsOnNull(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('RETURNING id is not an integer (null).');

        DbRow::scalarToInt(null, 'RETURNING id');
    }
}
