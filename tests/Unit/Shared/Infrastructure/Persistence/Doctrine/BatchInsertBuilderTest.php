<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Persistence\Doctrine;

use App\Shared\Infrastructure\Persistence\Doctrine\BatchInsertBuilder;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\TestCase;

final class BatchInsertBuilderTest extends TestCase
{
    public function testRendersValuesParamsAndTypesFromTheColumnList(): void
    {
        $batch = new BatchInsertBuilder(['a', 'b'], ['a' => Types::GUID]);

        $batch->addRow(['a' => 'v1', 'b' => 'v2']);
        $batch->addRow(['a' => 'v3', 'b' => 'v4']);

        self::assertSame(['a', 'b'], $batch->columns());
        self::assertFalse($batch->isEmpty());

        [$valuesSql, $params, $types] = $batch->values();

        self::assertSame('(:a_0, :b_0), (:a_1, :b_1)', $valuesSql);
        self::assertSame('v1', $params['a_0']);
        self::assertSame('v4', $params['b_1']);
        self::assertSame(Types::GUID, $types['a_1']);
        self::assertArrayNotHasKey('b_0', $types); // no type declared for b
    }

    public function testEmptyBatchIsEmpty(): void
    {
        $batch = new BatchInsertBuilder(['a']);

        self::assertTrue($batch->isEmpty());
        self::assertSame('', $batch->values()[0]);
    }

    public function testMissingColumnFailsLoudly(): void
    {
        $batch = new BatchInsertBuilder(['a', 'b']);

        $batch->addRow(['a' => 'only-a']);

        $this->expectException(\LogicException::class); // a missing column must fail loudly, not silently bind nothing
        $batch->values();
    }
}
