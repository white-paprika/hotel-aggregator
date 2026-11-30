<?php

declare(strict_types=1);

namespace Supplier2Sim\Support;

final class FrozenClock implements Clock
{
    public function __construct(private int $now)
    {
    }

    public function now(): int
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }

    public function set(int $now): void
    {
        $this->now = $now;
    }
}
