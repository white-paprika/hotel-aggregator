<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Adapter\Support;

use App\IngestionFeature\Infrastructure\Adapter\Support\JsonArraySlicer;
use PHPUnit\Framework\TestCase;

final class JsonArraySlicerTest extends TestCase
{
    public function testSlicesTopLevelElementsVerbatim(): void
    {
        $json = <<<'JSON'
{"hotels": [
  { "supplier_hotel_id" : "S3-H-00001", "name": "Grand Moscow" },
  {"supplier_hotel_id":"S3-H-00002","name":"Tiny"}
], "next_cursor": "c2"}
JSON;

        $slices = JsonArraySlicer::elements($json, 'hotels');

        self::assertSame([
            '{ "supplier_hotel_id" : "S3-H-00001", "name": "Grand Moscow" }',
            '{"supplier_hotel_id":"S3-H-00002","name":"Tiny"}',
        ], $slices);
    }

    public function testBracketsAndEscapedQuotesInsideStringsDoNotBreakSlicing(): void
    {
        $json = '{"hotels": [{"name": "a } ] [ { \\"b\\" hotel"}, {"name": "second"}]}';

        $slices = JsonArraySlicer::elements($json, 'hotels');

        self::assertSame([
            '{"name": "a } ] [ { \\"b\\" hotel"}',
            '{"name": "second"}',
        ], $slices);
    }

    public function testNestedObjectsInsideElements(): void
    {
        $json = '{"hotels": [{"a": {"b": [1, {"c": "}"}]}}, {"x": 1}]}';

        $slices = JsonArraySlicer::elements($json, 'hotels');

        self::assertCount(2, $slices);
        self::assertSame('{"a": {"b": [1, {"c": "}"}]}}', $slices[0]);
        self::assertSame('{"x": 1}', $slices[1]);
    }

    public function testKeyNameCollisionIsIgnored(): void
    {
        $json = '{"hotels_count": 3, "hotels": [{"id": "a"}]}';

        self::assertSame(['{"id": "a"}'], JsonArraySlicer::elements($json, 'hotels'));
    }

    public function testMissingKeyReturnsEmptyList(): void
    {
        self::assertSame([], JsonArraySlicer::elements('{"hotel": [1]}', 'hotels'));
    }

    public function testNonArrayValueReturnsEmptyList(): void
    {
        self::assertSame([], JsonArraySlicer::elements('{"hotels": "nope"}', 'hotels'));
        self::assertSame([], JsonArraySlicer::elements('{"hotels": null}', 'hotels'));
    }

    public function testEmptyArrayReturnsEmptyList(): void
    {
        self::assertSame([], JsonArraySlicer::elements('{"hotels": []}', 'hotels'));
    }

    public function testTruncatedDocumentYieldsOnlyCompleteElements(): void
    {
        $json = '{"hotels": [{"id": "a"}, {"id": "b';

        self::assertSame(['{"id": "a"}'], JsonArraySlicer::elements($json, 'hotels'));
    }
}
