<?php

declare(strict_types=1);

namespace App\Tests\Unit\IngestionFeature\Domain;

use App\CatalogFeature\Domain\Repository\RawPayloadRef;
use App\IngestionFeature\Domain\SnapshotTierPolicy;
use App\IngestionFeature\Domain\SupplierContract;
use PHPUnit\Framework\TestCase;

final class TierPolicyAndContractTest extends TestCase
{
    public function test_tier_policy_boundary_is_the_inline_threshold(): void
    {
        $policy = new SnapshotTierPolicy(262_144);

        self::assertFalse($policy->isTiered(262_144), 'exactly at the threshold stays inline');
        self::assertTrue($policy->isTiered(262_145), 'one byte over goes to the blob tier');
    }

    public function test_s4_contract_allows_records_impossible_for_other_suppliers(): void
    {
        self::assertSame(16 * 1024 * 1024, SupplierContract::for('s4')->maxRecordBytes);
        self::assertSame(262_144, SupplierContract::for('s1')->maxRecordBytes);
        self::assertSame(262_144, SupplierContract::for('s2')->maxRecordBytes);
        self::assertSame(262_144, SupplierContract::for('s3')->maxRecordBytes);
    }

    public function test_raw_payload_ref_round_trips(): void
    {
        $ref = new RawPayloadRef('abc.zst', 12345, str_repeat('a', 64), true);

        self::assertSame($ref->toArray(), RawPayloadRef::fromArray($ref->toArray())->toArray());
    }

    public function test_raw_payload_ref_rejects_malformed_json(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RawPayloadRef::fromArray(['object_key' => 'x']);
    }
}
