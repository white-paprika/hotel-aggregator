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

    public function testJsonObjectOrNullPassesNullThrough(): void
    {
        self::assertNull(DbRow::jsonObjectOrNull(['raw_payload' => null], 'raw_payload', 't'));
    }

    public function testJsonObjectOrNullDecodesAJsonObjectString(): void
    {
        self::assertSame(
            ['object_key' => 'abc.zst', 'size_bytes' => 5, 'nested' => ['a' => 1]],
            DbRow::jsonObjectOrNull(['raw_payload_ref' => '{"object_key":"abc.zst","size_bytes":5,"nested":{"a":1}}'], 'raw_payload_ref', 't'),
        );
    }

    public function testJsonObjectOrNullAcceptsAnEmptyObject(): void
    {
        self::assertSame([], DbRow::jsonObjectOrNull(['raw_payload' => '{}'], 'raw_payload', 't'));
    }

    public function testJsonObjectOrNullPassesAnAlreadyDecodedObjectThrough(): void
    {
        self::assertSame(['a' => 'b'], DbRow::jsonObjectOrNull(['raw_payload' => ['a' => 'b']], 'raw_payload', 't'));
    }

    public function testJsonObjectOrNullThrowsOnAJsonArray(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('t.raw_payload is not a JSON object (string).');

        DbRow::jsonObjectOrNull(['raw_payload' => '[1,2]'], 'raw_payload', 't');
    }

    public function testJsonObjectOrNullThrowsOnAJsonScalar(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('t.raw_payload is not a JSON object (string).');

        DbRow::jsonObjectOrNull(['raw_payload' => '"hello"'], 'raw_payload', 't');
    }

    public function testJsonObjectOrNullThrowsOnANonStringNonArrayValue(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('t.raw_payload is not a JSON object (int).');

        DbRow::jsonObjectOrNull(['raw_payload' => 7], 'raw_payload', 't');
    }

    public function testJsonObjectOrNullThrowsOnAnAlreadyDecodedList(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('t.raw_payload is not a JSON object (array).');

        DbRow::jsonObjectOrNull(['raw_payload' => [1, 2]], 'raw_payload', 't');
    }

    public function testJsonObjectOrNullThrowsOnANonStringKey(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('t.raw_payload has a non-string key (int).');

        DbRow::jsonObjectOrNull(['raw_payload' => [0 => 'a', 'b' => 'c']], 'raw_payload', 't');
    }
}
