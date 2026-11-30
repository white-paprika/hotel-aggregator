<?php

declare(strict_types=1);

namespace Supplier3Sim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supplier3Sim\Support\Penalty;

final class PenaltyTest extends TestCase
{
    private Penalty $penalty;

    protected function setUp(): void
    {
        $this->penalty = new Penalty();
    }

    public function test_grace_at_four_fifty_nine_is_free(): void
    {
        $created = 1_000_000;
        $result = $this->penalty->assess($created + 299, $created, $created + 10_000, '10000.00');

        self::assertSame('cancelled', $result['status']);
        self::assertSame('0.00', $result['penalty']);
    }

    public function test_grace_at_exactly_five_minutes_is_free(): void
    {
        $created = 1_000_000;
        $result = $this->penalty->assess($created + 300, $created, $created + 10_000, '10000.00');

        self::assertSame('cancelled', $result['status']);
        self::assertSame('0.00', $result['penalty']);
    }

    public function test_after_grace_but_before_free_until_is_free(): void
    {
        $created = 1_000_000;
        $freeUntil = $created + 10_000;
        $result = $this->penalty->assess($created + 301, $created, $freeUntil, '10000.00');

        self::assertSame('cancelled', $result['status']);
        self::assertSame('0.00', $result['penalty']);
    }

    public function test_exactly_free_until_is_free(): void
    {
        $created = 1_000_000;
        $freeUntil = $created + 10_000;
        $result = $this->penalty->assess($freeUntil, $created, $freeUntil, '10000.00');

        self::assertSame('cancelled', $result['status']);
        self::assertSame('0.00', $result['penalty']);
    }

    public function test_after_free_until_is_thirty_percent(): void
    {
        $created = 1_000_000;
        $freeUntil = $created + 10_000;
        $result = $this->penalty->assess($freeUntil + 1, $created, $freeUntil, '10000.00');

        self::assertSame('cancelled_with_penalty', $result['status']);
        self::assertSame('3000.00', $result['penalty']);
    }

    public function test_grace_wins_when_free_until_has_already_passed(): void
    {
        $created = 1_000_000;
        $result = $this->penalty->assess($created + 100, $created, $created - 10, '10000.00');

        self::assertSame('cancelled', $result['status']);
        self::assertSame('0.00', $result['penalty']);
    }

    public function test_percent_rounds_half_up_to_cents(): void
    {
        $created = 1_000_000;
        $result = $this->penalty->assess($created + 10_000, $created, $created + 1, '10.01');

        self::assertSame('3.00', $result['penalty']);
    }
}
